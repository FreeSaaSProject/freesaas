<?php
declare(strict_types=1);

final class TwogisBookingHandler
{
    public static function handleWebhook(array $payload): array
    {
        $action = strtolower(trim((string)($payload['action'] ?? 'create')));
        $externalId = trim((string)($payload['external_id'] ?? $payload['appointment_id'] ?? ''));
        if ($externalId === '') {
            return ['ok' => false, 'status' => 400, 'error' => 'external_id is required'];
        }

        if ($action === 'cancel') {
            $existing = TwogisRepository::findAppointment($externalId);
            if ($existing === null) {
                return ['ok' => true, 'status' => 200, 'message' => 'already absent'];
            }
            $orderId = (int)$existing['ID_ORDER'];
            if ($orderId > 0 && class_exists('OrdersRepository', false) && method_exists('OrdersRepository', 'cancelForClient')) {
                OrdersRepository::cancelForClient($orderId, 0);
            }
            TwogisRepository::saveAppointment($externalId, $orderId, 'cancelled', $payload);
            TwogisRepository::log('webhook_cancel', true, 'Cancelled order #' . $orderId);
            EventBus::emit('twogis.appointment.cancelled', ['external_id' => $externalId, 'order_id' => $orderId]);
            return ['ok' => true, 'status' => 200, 'order_id' => $orderId];
        }

        $existing = TwogisRepository::findAppointment($externalId);
        if ($existing !== null) {
            return ['ok' => true, 'status' => 200, 'order_id' => (int)$existing['ID_ORDER'], 'idempotent' => true];
        }

        if (!class_exists('BookingBook', false)) {
            return ['ok' => false, 'status' => 500, 'error' => 'booking module unavailable'];
        }

        $phone = trim((string)($payload['phone'] ?? ''));
        $productIds = array_values(array_filter(array_map('intval', (array)($payload['product_ids'] ?? [])), static fn (int $v): bool => $v > 0));
        $operatorId = (int)($payload['operator_id'] ?? 0);
        $dtStart = (int)($payload['dt_start'] ?? 0);

        $res = BookingBook::createOrder([
            'phone' => $phone,
            'product_ids' => $productIds,
            'operator_id' => $operatorId,
            'dt_start' => $dtStart,
            'source' => 'twogis',
            'comment' => trim((string)($payload['comment'] ?? '2GIS')),
        ]);

        if (empty($res['ok'])) {
            $err = (string)($res['error'] ?? 'booking failed');
            TwogisRepository::log('webhook_create', false, $err);
            return ['ok' => false, 'status' => 422, 'error' => $err];
        }

        $orderId = (int)($res['order_id'] ?? 0);
        TwogisRepository::saveAppointment($externalId, $orderId, 'created', $payload);
        TwogisRepository::log('webhook_create', true, 'Created order #' . $orderId);
        EventBus::emit('twogis.appointment.created', ['external_id' => $externalId, 'order_id' => $orderId]);
        return ['ok' => true, 'status' => 200, 'order_id' => $orderId];
    }
}
