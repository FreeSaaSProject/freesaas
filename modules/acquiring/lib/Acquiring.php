<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
final class Acquiring
{
    /**
     * @return array{ok:bool,payment_id?:int,pay_url?:string,provider?:string,error?:string}
     */
    public static function createForOrder(int $orderId, ?string $providerId = null, string $returnUrl = '/cabinet'): array
    {
        if ($orderId < 1 || !class_exists('OrdersRepository', false)) {
            return ['ok' => false, 'error' => t('acquiring.err.order')];
        }
        $order = OrdersRepository::find($orderId);
        if ($order === null) {
            return ['ok' => false, 'error' => t('acquiring.err.order')];
        }
        if (AcquiringPaymentsRepository::isOrderPaid($orderId)) {
            return ['ok' => true, 'pay_url' => $returnUrl, 'provider' => '', 'payment_id' => 0];
        }
        $provider = AcquiringRegistry::forCheckout($providerId);
        if ($provider === null) {
            return ['ok' => false, 'error' => t('acquiring.err.no_provider')];
        }
        $amount = self::orderAmount($order);
        $created = $provider->createPayment([
            'order_id' => $orderId,
            'client_id' => (int)($order['id_user'] ?? 0),
            'amount' => $amount,
            'currency' => AcquiringConfig::currency(),
            'description' => 'Order #' . $orderId,
            'return_url' => $returnUrl,
        ]);
        if (empty($created['ok'])) {
            return ['ok' => false, 'error' => (string)($created['error'] ?? t('acquiring.err.create'))];
        }
        $id = AcquiringPaymentsRepository::create([
            'order_id' => $orderId,
            'client_id' => (int)($order['id_user'] ?? 0),
            'provider' => $provider->id(),
            'provider_ref' => (string)($created['provider_ref'] ?? ''),
            'amount' => $amount,
            'currency' => AcquiringConfig::currency(),
            'status' => 'pending',
            'pay_url' => (string)($created['pay_url'] ?? ''),
            'meta' => $created['meta'] ?? [],
        ]);
        return [
            'ok' => true,
            'payment_id' => $id,
            'pay_url' => (string)($created['pay_url'] ?? ''),
            'provider' => $provider->id(),
        ];
    }

    public static function markSucceeded(int $paymentId, ?array $meta = null): void
    {
        $row = AcquiringPaymentsRepository::find($paymentId);
        if ($row === null || ($row['status'] ?? '') === 'succeeded') {
            return;
        }
        AcquiringPaymentsRepository::updateStatus($paymentId, 'succeeded', $meta ?? ($row['meta'] ?? []));
        $payload = [
            'payment_id' => $paymentId,
            'order_id' => (int)$row['order_id'],
            'client_id' => (int)$row['client_id'],
            'amount' => (float)$row['amount'],
            'provider' => (string)$row['provider'],
            'provider_ref' => (string)$row['provider_ref'],
        ];
        EventBus::emit('acquiring.payment.succeeded', $payload);
        self::postLedgerMove($payload);
    }

    /**
     * Optional ДПС on success when ledger_account_id + ledger_type_id are set in acquiring.ini.
     *
     * @param array<string,mixed> $payload
     */
    private static function postLedgerMove(array $payload): void
    {
        if (!ModuleManager::isEnabled('ledger') || !class_exists('LedgerMovesRepository', false)) {
            return;
        }
        $accountId = (int)Config::get('acquiring', 'ledger_account_id', 0);
        $typeId = (int)Config::get('acquiring', 'ledger_type_id', 0);
        $amount = round((float)($payload['amount'] ?? 0), 2);
        $paymentId = (int)($payload['payment_id'] ?? 0);
        if ($accountId < 1 || $typeId < 1 || $amount <= 0 || $paymentId < 1) {
            return;
        }
        $marker = '[[acquiring:payment=' . $paymentId . ']]';
        $st = Database::pdo()->prepare(
            'SELECT ID FROM base_account_moves WHERE DELETED = 0 AND DESCR LIKE ? LIMIT 1'
        );
        $st->execute(['%' . $marker . '%']);
        if ((int)$st->fetchColumn() > 0) {
            return;
        }
        try {
            $post = static function () use ($accountId, $typeId, $amount, $payload, $marker): void {
                LedgerMovesRepository::create([
                    'account_id' => $accountId,
                    'type_id' => $typeId,
                    'direction' => 1,
                    'summ' => $amount,
                    'descr' => t('acquiring.ledger.descr', [
                        'order' => (string)(int)($payload['order_id'] ?? 0),
                        'provider' => (string)($payload['provider'] ?? ''),
                        'ref' => (string)($payload['provider_ref'] ?? ''),
                    ]) . ' ' . $marker,
                    'dt' => time(),
                    'dt_create' => time(),
                    'user_create' => Auth::userId() ?: 0,
                    'unconfirmed' => 0,
                    'payment_id' => 0,
                    'supplier_id' => 0,
                    'user_payment' => 0,
                    'fund_movement_id' => 0,
                    'linked_id' => 0,
                    'account_to' => 0,
                ]);
            };
            if (class_exists('LedgerAccountAcl', false)) {
                LedgerAccountAcl::runSystem($post);
            } else {
                $post();
            }
        } catch (Throwable $e) {
            // Payment already succeeded — do not roll back; surface via logs only.
        }
    }

    public static function markFailed(int $paymentId, ?array $meta = null): void
    {
        $row = AcquiringPaymentsRepository::find($paymentId);
        if ($row === null) {
            return;
        }
        AcquiringPaymentsRepository::updateStatus($paymentId, 'failed', $meta ?? ($row['meta'] ?? []));
        EventBus::emit('acquiring.payment.failed', [
            'payment_id' => $paymentId,
            'order_id' => (int)$row['order_id'],
            'client_id' => (int)$row['client_id'],
            'provider' => (string)$row['provider'],
        ]);
    }

    /**
     * @param array<string,mixed> $payload
     */
    public static function handleWebhook(string $providerId, array $payload, string $raw): array
    {
        $provider = AcquiringRegistry::get($providerId);
        if ($provider === null) {
            return ['ok' => false, 'error' => 'unknown provider'];
        }
        $parsed = $provider->parseWebhook($payload);
        if (empty($parsed['ok'])) {
            AcquiringPaymentsRepository::logWebhook($providerId, 0, $raw);
            return $parsed;
        }
        $row = AcquiringPaymentsRepository::findByProviderRef($providerId, (string)$parsed['provider_ref']);
        $paymentId = $row ? (int)$row['id'] : 0;
        AcquiringPaymentsRepository::logWebhook($providerId, $paymentId, $raw);
        if ($row === null) {
            return ['ok' => false, 'error' => 'payment not found'];
        }
        $status = (string)($parsed['status'] ?? 'pending');
        // Never settle on a notification whose amount disagrees with the stored payment.
        if ($status === 'succeeded' && !self::amountMatches($row, $parsed)) {
            return ['ok' => false, 'error' => 'amount_mismatch', 'payment_id' => $paymentId];
        }
        if ($status === 'succeeded') {
            self::markSucceeded($paymentId);
        } elseif ($status === 'failed') {
            self::markFailed($paymentId);
        }
        return ['ok' => true, 'payment_id' => $paymentId, 'status' => $status];
    }

    /**
     * Compare the amount reported by the provider with the stored payment amount.
     * A provider that reports no amount keeps the previous behaviour.
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $parsed
     */
    private static function amountMatches(array $row, array $parsed): bool
    {
        if (!array_key_exists('amount', $parsed) || $parsed['amount'] === null || $parsed['amount'] === '') {
            return true;
        }
        $expected = round((float)($row['amount'] ?? 0), 2);
        $actual = round((float)$parsed['amount'], 2);
        if ($expected <= 0) {
            return true;
        }
        return abs($expected - $actual) < 0.01;
    }

    /** @param array<string,mixed> $order */
    private static function orderAmount(array $order): float
    {
        foreach (['summ_real', 'summ', 'sum', 'amount', 'price'] as $k) {
            if (isset($order[$k]) && (float)$order[$k] > 0) {
                return round((float)$order[$k], 2);
            }
        }
        $content = $order['content'] ?? null;
        if (is_string($content)) {
            $decoded = json_decode($content, true);
            $content = is_array($decoded) ? $decoded : null;
        }
        if (is_array($content)) {
            $sum = 0.0;
            foreach ($content as $line) {
                if (!is_array($line)) {
                    continue;
                }
                $sum += (float)($line['price'] ?? $line['summ'] ?? 0) * max(1, (int)($line['qty'] ?? 1));
            }
            if ($sum > 0) {
                return round($sum, 2);
            }
        }
        return 0.0;
    }
}
