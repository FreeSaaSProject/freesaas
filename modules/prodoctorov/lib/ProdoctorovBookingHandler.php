<?php
declare(strict_types=1);

/**
 * Inbound MedFlex / ProDoctorov booking webhook handler.
 */
final class ProdoctorovBookingHandler
{
    public static function verifySecret(?string $provided): bool
    {
        $expected = ProdoctorovConfig::webhookSecret();
        if ($expected === '' || $provided === null || $provided === '') {
            return false;
        }
        return hash_equals($expected, trim($provided));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok:bool,status:int,data:array<string,mixed>,error?:string}
     */
    public static function handle(array $payload): array
    {
        $event = strtolower(trim((string)($payload['event'] ?? $payload['action'] ?? 'create')));
        $extApptId = trim((string)($payload['appointment_id'] ?? $payload['external_id'] ?? ''));
        if ($extApptId === '') {
            return ['ok' => false, 'status' => 400, 'data' => [], 'error' => 'appointment_id required'];
        }

        if ($event === 'cancel' || $event === 'cancelled') {
            return self::handleCancel($extApptId, $payload);
        }
        return self::handleCreate($extApptId, $payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok:bool,status:int,data:array<string,mixed>,error?:string}
     */
    private static function handleCreate(string $extApptId, array $payload): array
    {
        $existing = ProdoctorovRepository::getAppointmentByExternalId($extApptId);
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

        $doctorExtId = trim((string)($payload['doctor_id'] ?? $payload['doctor_external_id'] ?? ''));
        $doc = $doctorExtId !== '' ? ProdoctorovRepository::getDoctorByExternalId($doctorExtId) : null;
        if ($doc === null && !empty($payload['user_id'])) {
            $doc = ProdoctorovRepository::getDoctorByUserId((int)$payload['user_id']);
        }
        if ($doc === null || empty($doc['BOOKING_ENABLED'])) {
            ProdoctorovRepository::addLog('webhook_create', 'error', 'doctor not bound/enabled: ' . $doctorExtId);
            return ['ok' => false, 'status' => 404, 'data' => [], 'error' => 'doctor not found or booking disabled'];
        }

        $operatorId = (int)$doc['USER_ID'];
        $productId = (int)($doc['PRIMARY_PRODUCT_ID'] ?? 0);
        $serviceExtId = trim((string)($payload['service_id'] ?? ''));
        if ($serviceExtId !== '') {
            $svc = ProdoctorovRepository::getServiceByExternalId($serviceExtId);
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
        } elseif (!empty($payload['datetime'])) {
            $parsed = strtotime((string)$payload['datetime']);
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
                'comment' => trim((string)($payload['comment'] ?? 'ProDoctorov #' . $extApptId)),
                'source' => 'prodoctorov',
            ]);
        } catch (Throwable $e) {
            ProdoctorovRepository::addLog('webhook_create', 'error', $e->getMessage());
            return ['ok' => false, 'status' => 409, 'data' => [], 'error' => $e->getMessage()];
        }

        $orderId = (int)($created['order_id'] ?? 0);
        $clientId = (int)($created['client_id'] ?? 0);
        ProdoctorovRepository::saveAppointment($extApptId, $orderId, $operatorId, $clientId, 'created', $payload);
        ProdoctorovRepository::addLog('webhook_create', 'ok', sprintf('ext=%s order=%d', $extApptId, $orderId));

        EventBus::emit('prodoctorov.appointment.created', [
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
    private static function handleCancel(string $extApptId, array $payload): array
    {
        $existing = ProdoctorovRepository::getAppointmentByExternalId($extApptId);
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
                ProdoctorovRepository::addLog('webhook_cancel', 'error', $err);
                return ['ok' => false, 'status' => 400, 'data' => [], 'error' => $err];
            }
        }

        ProdoctorovRepository::saveAppointment($extApptId, $orderId, $userId, $clientId, 'cancelled', $payload);
        ProdoctorovRepository::addLog('webhook_cancel', 'ok', sprintf('ext=%s order=%d', $extApptId, $orderId));

        EventBus::emit('prodoctorov.appointment.cancelled', [
            'external_appointment_id' => $extApptId,
            'order_id' => $orderId,
            'user_id' => $userId,
            'client_id' => $clientId,
        ]);

        return ['ok' => true, 'status' => 200, 'data' => ['cancelled' => true, 'order_id' => $orderId]];
    }
}
