<?php
declare(strict_types=1);

/**
 * SberZdorovye (ex-DocDoc) pull JSON API handler.
 * Serves clinics, doctors, services, slots, appointment_create, appointment_cancel, appointment_status.
 */
final class SberzdorovyeApiHandler
{
    public static function verifyToken(?string $provided): bool
    {
        $expected = SberzdorovyeConfig::apiToken();
        if ($expected === '' || $provided === null || $provided === '') {
            return false;
        }
        return hash_equals($expected, trim($provided));
    }

    /**
     * @param array<string, mixed> $params
     * @return array{ok:bool,status:int,data:array<string,mixed>,error?:string}
     */
    public static function dispatch(string $action, array $params): array
    {
        $action = strtolower(trim($action));
        return match ($action) {
            'clinics' => ['ok' => true, 'status' => 200, 'data' => ['clinics' => self::buildClinics()]],
            'doctors' => ['ok' => true, 'status' => 200, 'data' => ['doctors' => self::buildDoctors()]],
            'services' => ['ok' => true, 'status' => 200, 'data' => ['services' => self::buildServices()]],
            'slots' => ['ok' => true, 'status' => 200, 'data' => self::buildSlots($params)],
            'appointment_create' => self::handleCreate($params),
            'appointment_cancel' => self::handleCancel($params),
            'appointment_status' => self::handleStatus($params),
            default => ['ok' => false, 'status' => 404, 'data' => [], 'error' => 'unknown action'],
        };
    }

    /**
     * Build a summary preview of the feed for UI/agent verification.
     *
     * @return array{ok:bool,mode:string,clinics:int,doctors:int,services:int,slots:int}
     */
    public static function previewFeed(): array
    {
        $clinics = self::buildClinics();
        $doctors = self::buildDoctors();
        $services = self::buildServices();
        $slotsData = self::buildSlots([]);
        $totalSlots = (int)($slotsData['total_slots'] ?? 0);

        $mode = SberzdorovyeConfig::mode();
        SberzdorovyeRepository::addLog(
            'preview_feed',
            'ok',
            sprintf('mode=%s clinics=%d doctors=%d services=%d slots=%d', $mode, count($clinics), count($doctors), count($services), $totalSlots)
        );

        return [
            'ok' => true,
            'mode' => $mode,
            'clinics' => count($clinics),
            'doctors' => count($doctors),
            'services' => count($services),
            'slots' => $totalSlots,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function buildClinics(): array
    {
        $extId = SberzdorovyeConfig::clinicExternalId();
        if ($extId === '') {
            return [];
        }
        $name = SberzdorovyeConfig::clinicName();
        return [[
            'clinic_id' => $extId,
            'name' => $name !== '' ? $name : $extId,
        ]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function buildDoctors(): array
    {
        $clinicId = SberzdorovyeConfig::clinicExternalId();
        $staffNames = [];
        foreach (UsersRepository::listEnabledStaff() as $st) {
            $staffNames[(int)$st['id']] = (string)($st['name'] ?: $st['login']);
        }

        $items = [];
        foreach (SberzdorovyeRepository::listDoctors(true) as $doc) {
            $uid = (int)($doc['USER_ID'] ?? 0);
            if ($uid < 1) {
                continue;
            }
            $items[] = [
                'doctor_id' => (string)($doc['EXTERNAL_ID'] !== '' ? $doc['EXTERNAL_ID'] : $uid),
                'clinic_id' => $clinicId,
                'name' => $staffNames[$uid] ?? ('#' . $uid),
                'specialty' => (string)($doc['SPECIALTY'] ?? ''),
                'profile_url' => (string)($doc['PROFILE_URL'] ?? ''),
            ];
        }
        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function buildServices(): array
    {
        $clinicId = SberzdorovyeConfig::clinicExternalId();
        $items = [];
        foreach (SberzdorovyeRepository::listServices(true) as $row) {
            $pid = (int)($row['PRODUCT_ID'] ?? 0);
            if ($pid < 1) {
                continue;
            }
            $prod = Database::fetchOne(
                'SELECT ID, NAME, PRICE, TIME FROM base_goods WHERE ID = ? LIMIT 1',
                [$pid]
            );
            if (!is_array($prod)) {
                continue;
            }
            $items[] = [
                'service_id' => (string)($row['EXTERNAL_ID'] !== '' ? $row['EXTERNAL_ID'] : $pid),
                'clinic_id' => $clinicId,
                'name' => (string)($prod['NAME'] ?? ''),
                'price' => (float)($prod['PRICE'] ?? 0),
                'duration_min' => max(5, (int)round(((int)($prod['TIME'] ?? 0)) / 60)),
            ];
        }
        return $items;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function buildSlots(array $params): array
    {
        $filterDocExt = trim((string)($params['doctor_id'] ?? ''));
        $days = isset($params['days']) && is_numeric($params['days'])
            ? max(1, min(60, (int)$params['days']))
            : SberzdorovyeConfig::horizonDays();
        $stepMin = SberzdorovyeConfig::slotStepMin();
        $stepSec = $stepMin * 60;
        $clinicId = SberzdorovyeConfig::clinicExternalId();

        $doctorSlots = [];
        $totalSlots = 0;

        foreach (SberzdorovyeRepository::listDoctors(true) as $doc) {
            $userId = (int)($doc['USER_ID'] ?? 0);
            $primaryProductId = (int)($doc['PRIMARY_PRODUCT_ID'] ?? 0);
            $docExtId = (string)($doc['EXTERNAL_ID'] !== '' ? $doc['EXTERNAL_ID'] : $userId);
            if ($userId < 1 || $primaryProductId < 1) {
                continue;
            }
            if ($filterDocExt !== '' && $docExtId !== $filterDocExt && (string)$userId !== $filterDocExt) {
                continue;
            }

            $slots = [];
            for ($i = 0; $i < $days; $i++) {
                $dateYmd = date('Y-m-d', strtotime('+' . $i . ' day'));
                if (!class_exists(BookingAvailability::class, false)) {
                    break;
                }
                $day = BookingAvailability::forDay(
                    $dateYmd,
                    [$primaryProductId],
                    $userId,
                    null,
                    false,
                    null,
                    null,
                    ['interval_sec' => $stepSec]
                );
                foreach ($day['operators'] ?? [] as $op) {
                    if ((int)($op['id'] ?? 0) !== $userId) {
                        continue;
                    }
                    foreach ($op['slots_detail'] ?? [] as $slot) {
                        $dtStart = (int)($slot['dt_start'] ?? 0);
                        if ($dtStart > 0) {
                            $slots[] = [
                                'date' => $dateYmd,
                                'start' => date('c', $dtStart),
                                'end' => date('c', $dtStart + $stepSec),
                                'dt_start' => $dtStart,
                            ];
                            $totalSlots++;
                        }
                    }
                }
            }

            $doctorSlots[] = [
                'clinic_id' => $clinicId,
                'doctor_id' => $docExtId,
                'slots' => $slots,
            ];
        }

        return [
            'generated_at' => gmdate('c'),
            'total_slots' => $totalSlots,
            'doctors' => $doctorSlots,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok:bool,status:int,data:array<string,mixed>,error?:string}
     */
    private static function handleCreate(array $payload): array
    {
        $extApptId = trim((string)($payload['appointment_id'] ?? $payload['ticket_id'] ?? $payload['external_id'] ?? ''));
        if ($extApptId === '') {
            return ['ok' => false, 'status' => 400, 'data' => [], 'error' => 'appointment_id required'];
        }

        $existing = SberzdorovyeRepository::getAppointmentByExternalId($extApptId);
        if ($existing !== null && (string)($existing['STATUS'] ?? '') === 'created' && (int)($existing['ORDER_ID'] ?? 0) > 0) {
            return [
                'ok' => true,
                'status' => 200,
                'data' => [
                    'idempotent' => true,
                    'order_id' => (int)$existing['ORDER_ID'],
                    'appointment_id' => $extApptId,
                ],
            ];
        }

        $doctorExtId = trim((string)($payload['doctor_id'] ?? ''));
        $doc = $doctorExtId !== '' ? SberzdorovyeRepository::getDoctorByExternalId($doctorExtId) : null;
        if ($doc === null && ctype_digit($doctorExtId)) {
            $doc = SberzdorovyeRepository::getDoctorByUserId((int)$doctorExtId);
        }
        if ($doc === null || empty($doc['BOOKING_ENABLED'])) {
            SberzdorovyeRepository::addLog('api_create', 'error', 'doctor not bound/enabled: ' . $doctorExtId);
            return ['ok' => false, 'status' => 404, 'data' => [], 'error' => 'doctor not found or booking disabled'];
        }

        $operatorId = (int)$doc['USER_ID'];
        $productId = (int)($doc['PRIMARY_PRODUCT_ID'] ?? 0);
        $serviceExtId = trim((string)($payload['service_id'] ?? ''));
        if ($serviceExtId !== '') {
            $svc = SberzdorovyeRepository::getServiceByExternalId($serviceExtId);
            if ($svc !== null && !empty($svc['BOOKING_ENABLED'])) {
                $productId = (int)$svc['PRODUCT_ID'];
            }
        }
        if ($productId < 1) {
            return ['ok' => false, 'status' => 400, 'data' => [], 'error' => 'service not mapped'];
        }

        $phone = trim((string)($payload['patient_phone'] ?? $payload['phone'] ?? ''));
        $clientName = trim((string)($payload['patient_name'] ?? $payload['client_name'] ?? ''));
        $dtStart = 0;
        if (isset($payload['dt_start']) && is_numeric($payload['dt_start'])) {
            $dtStart = (int)$payload['dt_start'];
        } elseif (!empty($payload['datetime']) || !empty($payload['start'])) {
            $parsed = strtotime((string)($payload['datetime'] ?? $payload['start']));
            if ($parsed !== false) {
                $dtStart = $parsed;
            }
        }
        if ($phone === '' || $dtStart < 1) {
            return ['ok' => false, 'status' => 400, 'data' => [], 'error' => 'phone and datetime/dt_start required'];
        }

        try {
            $created = BookingBook::createOrder([
                'phone' => $phone,
                'client_name' => $clientName,
                'product_ids' => [$productId],
                'operator_id' => $operatorId,
                'dt_start' => $dtStart,
                'comment' => trim((string)($payload['comment'] ?? 'SberZdorovye #' . $extApptId)),
                'source' => 'sberzdorovye',
            ]);
        } catch (Throwable $e) {
            SberzdorovyeRepository::addLog('api_create', 'error', $e->getMessage());
            return ['ok' => false, 'status' => 409, 'data' => [], 'error' => $e->getMessage()];
        }

        $orderId = (int)($created['order_id'] ?? 0);
        $clientId = (int)($created['client_id'] ?? 0);
        SberzdorovyeRepository::saveAppointment($extApptId, $orderId, $operatorId, $clientId, 'created', $payload);
        SberzdorovyeRepository::addLog('api_create', 'ok', sprintf('ext=%s order=%d', $extApptId, $orderId));

        EventBus::emit('sberzdorovye.appointment.created', [
            'external_appointment_id' => $extApptId,
            'order_id' => $orderId,
            'user_id' => $operatorId,
            'client_id' => $clientId,
        ]);

        return [
            'ok' => true,
            'status' => 200,
            'data' => [
                'order_id' => $orderId,
                'client_id' => $clientId,
                'appointment_id' => $extApptId,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok:bool,status:int,data:array<string,mixed>,error?:string}
     */
    private static function handleCancel(array $payload): array
    {
        $extApptId = trim((string)($payload['appointment_id'] ?? $payload['ticket_id'] ?? $payload['external_id'] ?? ''));
        if ($extApptId === '') {
            return ['ok' => false, 'status' => 400, 'data' => [], 'error' => 'appointment_id required'];
        }

        $existing = SberzdorovyeRepository::getAppointmentByExternalId($extApptId);
        if ($existing === null) {
            return ['ok' => false, 'status' => 404, 'data' => [], 'error' => 'appointment not found'];
        }
        $orderId = (int)($existing['ORDER_ID'] ?? 0);
        $clientId = (int)($existing['CLIENT_ID'] ?? 0);
        $userId = (int)($existing['USER_ID'] ?? 0);

        if ((string)($existing['STATUS'] ?? '') === 'cancelled') {
            return ['ok' => true, 'status' => 200, 'data' => ['idempotent' => true, 'order_id' => $orderId]];
        }

        if ($orderId > 0 && class_exists(OrdersRepository::class, false)) {
            $res = OrdersRepository::cancelForClient($orderId, $clientId);
            if (empty($res['ok'])) {
                $err = (string)($res['error'] ?? 'cancel failed');
                SberzdorovyeRepository::addLog('api_cancel', 'error', $err);
                return ['ok' => false, 'status' => 400, 'data' => [], 'error' => $err];
            }
        }

        SberzdorovyeRepository::saveAppointment($extApptId, $orderId, $userId, $clientId, 'cancelled', $payload);
        SberzdorovyeRepository::addLog('api_cancel', 'ok', sprintf('ext=%s order=%d', $extApptId, $orderId));

        EventBus::emit('sberzdorovye.appointment.cancelled', [
            'external_appointment_id' => $extApptId,
            'order_id' => $orderId,
            'user_id' => $userId,
            'client_id' => $clientId,
        ]);

        return ['ok' => true, 'status' => 200, 'data' => ['cancelled' => true, 'order_id' => $orderId]];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok:bool,status:int,data:array<string,mixed>,error?:string}
     */
    private static function handleStatus(array $payload): array
    {
        $extApptId = trim((string)($payload['appointment_id'] ?? $payload['ticket_id'] ?? $payload['external_id'] ?? ''));
        if ($extApptId === '') {
            return ['ok' => false, 'status' => 400, 'data' => [], 'error' => 'appointment_id required'];
        }
        $existing = SberzdorovyeRepository::getAppointmentByExternalId($extApptId);
        if ($existing === null) {
            return ['ok' => false, 'status' => 404, 'data' => [], 'error' => 'appointment not found'];
        }
        return [
            'ok' => true,
            'status' => 200,
            'data' => [
                'appointment_id' => $extApptId,
                'order_id' => (int)($existing['ORDER_ID'] ?? 0),
                'status' => (string)($existing['STATUS'] ?? 'created'),
                'updated_at' => (int)($existing['UPDATED_AT'] ?? 0),
            ],
        ];
    }
}
