<?php
declare(strict_types=1);

/**
 * Polls unreceived appointments from NaPopravku RTA API and creates/cancels orders in FreeSaaS.
 */
final class NapopravkuAppointmentPoller
{
    /**
     * @return array{ok:bool,mode:string,fetched:int,created:int,cancelled:int,errors:int,error:string}
     */
    public static function poll(): array
    {
        $res = NapopravkuRtaClient::getUnreceivedAppointments();
        if (!$res['ok']) {
            NapopravkuRepository::addLog('poll_appointments', 'error', $res['error']);
            return [
                'ok' => false,
                'mode' => $res['mode'],
                'fetched' => 0,
                'created' => 0,
                'cancelled' => 0,
                'errors' => 1,
                'error' => $res['error'],
            ];
        }

        $created = 0;
        $cancelled = 0;
        $errors = 0;

        foreach ($res['items'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $outcome = self::processItem($item);
            if ($outcome['ok']) {
                if ($outcome['kind'] === 'created') {
                    $created++;
                } elseif ($outcome['kind'] === 'cancelled') {
                    $cancelled++;
                }
                if ($outcome['external_id'] !== '') {
                    NapopravkuRtaClient::receiveAppointment($outcome['external_id']);
                }
            } else {
                $errors++;
            }
        }

        $fetched = count($res['items']);
        NapopravkuRepository::addLog(
            'poll_appointments',
            $errors > 0 ? 'error' : 'ok',
            sprintf('mode=%s fetched=%d created=%d cancelled=%d errors=%d', $res['mode'], $fetched, $created, $cancelled, $errors)
        );

        return [
            'ok' => $errors === 0,
            'mode' => $res['mode'],
            'fetched' => $fetched,
            'created' => $created,
            'cancelled' => $cancelled,
            'errors' => $errors,
            'error' => '',
        ];
    }

    /**
     * @param array<string, mixed> $item
     * @return array{ok:bool,kind:string,external_id:string}
     */
    private static function processItem(array $item): array
    {
        $extId = trim((string)($item['id'] ?? $item['appointment_id'] ?? $item['external_id'] ?? ''));
        if ($extId === '') {
            return ['ok' => false, 'kind' => 'error', 'external_id' => ''];
        }

        $status = strtolower(trim((string)($item['status'] ?? 'created')));
        if ($status === 'cancelled' || $status === 'canceled') {
            $existing = NapopravkuRepository::getAppointmentByExternalId($extId);
            if ($existing === null) {
                return ['ok' => true, 'kind' => 'noop', 'external_id' => $extId];
            }
            $orderId = (int)($existing['ORDER_ID'] ?? 0);
            $clientId = (int)($existing['CLIENT_ID'] ?? 0);
            $userId = (int)($existing['USER_ID'] ?? 0);
            if ((string)($existing['STATUS'] ?? '') !== 'cancelled' && $orderId > 0 && class_exists(OrdersRepository::class, false)) {
                OrdersRepository::cancelForClient($orderId, $clientId);
                NapopravkuRepository::saveAppointment($extId, $orderId, $userId, $clientId, 'cancelled', $item);
                EventBus::emit('napopravku.appointment.cancelled', [
                    'external_appointment_id' => $extId,
                    'order_id' => $orderId,
                    'user_id' => $userId,
                    'client_id' => $clientId,
                ]);
            }
            return ['ok' => true, 'kind' => 'cancelled', 'external_id' => $extId];
        }

        $existing = NapopravkuRepository::getAppointmentByExternalId($extId);
        if ($existing !== null && (string)($existing['STATUS'] ?? '') === 'created' && (int)($existing['ORDER_ID'] ?? 0) > 0) {
            return ['ok' => true, 'kind' => 'noop', 'external_id' => $extId];
        }

        $docExtId = trim((string)($item['mis_doctor_id'] ?? $item['doctor_id'] ?? ''));
        $doc = $docExtId !== '' ? NapopravkuRepository::getDoctorByExternalId($docExtId) : null;
        if ($doc === null && ctype_digit($docExtId)) {
            $doc = NapopravkuRepository::getDoctorByUserId((int)$docExtId);
        }
        if ($doc === null || empty($doc['BOOKING_ENABLED'])) {
            return ['ok' => false, 'kind' => 'error', 'external_id' => $extId];
        }

        $operatorId = (int)$doc['USER_ID'];
        $productId = (int)($doc['PRIMARY_PRODUCT_ID'] ?? 0);
        $svcExtId = trim((string)($item['mis_service_id'] ?? $item['service_id'] ?? ''));
        if ($svcExtId !== '') {
            $svc = NapopravkuRepository::getServiceByExternalId($svcExtId);
            if ($svc !== null && !empty($svc['BOOKING_ENABLED'])) {
                $productId = (int)$svc['PRODUCT_ID'];
            }
        }
        if ($productId < 1) {
            return ['ok' => false, 'kind' => 'error', 'external_id' => $extId];
        }

        $phone = trim((string)($item['patient_phone'] ?? $item['phone'] ?? ''));
        $clientName = trim((string)($item['patient_name'] ?? $item['client_name'] ?? ''));
        $dtStart = 0;
        if (isset($item['dt_start']) && is_numeric($item['dt_start'])) {
            $dtStart = (int)$item['dt_start'];
        } elseif (!empty($item['datetime']) || !empty($item['start_time'])) {
            $parsed = strtotime((string)($item['datetime'] ?? $item['start_time']));
            if ($parsed !== false) {
                $dtStart = $parsed;
            }
        }
        if ($phone === '' || $dtStart < 1) {
            return ['ok' => false, 'kind' => 'error', 'external_id' => $extId];
        }

        try {
            $created = BookingBook::createOrder([
                'phone' => $phone,
                'client_name' => $clientName,
                'product_ids' => [$productId],
                'operator_id' => $operatorId,
                'dt_start' => $dtStart,
                'comment' => trim((string)($item['comment'] ?? 'NaPopravku #' . $extId)),
                'source' => 'napopravku',
            ]);
        } catch (Throwable $e) {
            NapopravkuRepository::addLog('poll_create', 'error', $e->getMessage());
            return ['ok' => false, 'kind' => 'error', 'external_id' => $extId];
        }

        $orderId = (int)($created['order_id'] ?? 0);
        $clientId = (int)($created['client_id'] ?? 0);
        NapopravkuRepository::saveAppointment($extId, $orderId, $operatorId, $clientId, 'created', $item);

        EventBus::emit('napopravku.appointment.created', [
            'external_appointment_id' => $extId,
            'order_id' => $orderId,
            'user_id' => $operatorId,
            'client_id' => $clientId,
        ]);

        return ['ok' => true, 'kind' => 'created', 'external_id' => $extId];
    }
}
