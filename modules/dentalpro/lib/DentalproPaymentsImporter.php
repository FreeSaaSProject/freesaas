<?php
declare(strict_types=1);

/** getPayments (cashbox_paid / reversal) → cash_moves when ledger account and type are set. */
final class DentalproPaymentsImporter
{
    /**
     * @return array<string,mixed>
     */
    public static function run(bool $dryRun = false): array
    {
        $stats = [
            'ok' => false,
            'dry_run' => $dryRun,
            'fetched' => 0,
            'created' => 0,
            'skipped' => 0,
            'errors' => 0,
        ];
        if (!DentalproConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            DentalproSyncStateRepository::mark('import_payments', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!DentalproImportHub::boot()) {
            $stats['error'] = 'import module / id map required';
            DentalproSyncStateRepository::mark('import_payments', false, (string)$stats['error'], $stats);
            return $stats;
        }

        $params = [
            'date_from' => DentalproFields::toDmy(date('Y-m-d', strtotime('-89 days'))),
            'date_to' => DentalproFields::toDmy(date('Y-m-d')),
        ];
        $res = DentalproApiClient::rows('getPayments', $params);
        if (!$res['ok']) {
            $stats['error'] = (string)($res['error'] ?? 'payments failed');
            DentalproSyncStateRepository::mark('import_payments', false, (string)$stats['error'], $stats);
            return $stats;
        }

        $cash = [];
        $accountId = DentalproConfig::int('ledger_account_id', 0);
        $typeId = DentalproConfig::int('ledger_type_id', 0);
        $refundType = DentalproConfig::int('ledger_refund_type_id', 0);
        $ledgerOn = DentalproConfig::ledgerReady();

        foreach ($res['rows'] as $row) {
            $stats['fetched']++;
            if (!empty($row['is_deleted']) || !empty($row['deleted_at'])) {
                $stats['skipped']++;
                continue;
            }
            $amount = (float)($row['value'] ?? $row['sum'] ?? $row['amount'] ?? $row['paid'] ?? 0);
            $object = strtolower(trim((string)($row['object'] ?? $row['event'] ?? '')));
            if ($object === 'cashbox_reversal' && $amount > 0) {
                $amount = -$amount;
            }
            if ($amount == 0.0) {
                $stats['skipped']++;
                continue;
            }
            $dt = DentalproFields::toYmd((string)($row['date'] ?? ''));
            if ($dt === '') {
                $dt = date('Y-m-d');
            }
            $payId = trim((string)($row['id'] ?? $row['number'] ?? ''));
            $visitId = trim((string)($row['record_id'] ?? $row['appointment_id'] ?? ''));
            $clientId = trim((string)($row['patient_id'] ?? ''));
            $ext = 'pay-' . ($payId !== '' ? $payId : ($visitId !== '' ? $visitId : $dt));
            if (!$ledgerOn) {
                $stats['skipped']++;
                continue;
            }
            $moveType = $typeId;
            $summ = $amount;
            if ($amount < 0 && $refundType > 0) {
                $moveType = $refundType;
                $summ = abs($amount);
            }
            $item = [
                'external_id' => $ext,
                'account_id' => $accountId,
                'type_id' => $moveType,
                'summ' => $summ,
                'dt' => $dt,
                'descr' => 'DentalPRO receipt ' . ($visitId !== '' ? $visitId : $clientId),
            ];
            if ($clientId !== '') {
                $item['client_external_id'] = $clientId;
            }
            $cash[] = $item;
        }

        if (!$ledgerOn) {
            $stats['ok'] = true;
            $stats['message'] = 'ledger_account_id / ledger_type_id not set — cash moves skipped';
            DentalproSyncStateRepository::mark('import_payments', true, '', $stats);
            return $stats;
        }

        $apply = DentalproImportHub::apply([
            'external_batch_id' => 'dentalpro-payments-' . date('YmdHis'),
            'dry_run' => $dryRun,
            'cash_moves' => $cash,
        ]);
        $stats['created'] = (int)($apply['created'] ?? 0);
        $stats['skipped'] += (int)($apply['skipped'] ?? 0);
        $stats['errors'] = (int)($apply['errors'] ?? 0);
        $stats['ok'] = empty($apply['error']) || $stats['created'] > 0 || $dryRun;
        if (!empty($apply['error'])) {
            $stats['error'] = (string)$apply['error'];
        }
        DentalproSyncStateRepository::mark('import_payments', !empty($stats['ok']), (string)($stats['error'] ?? ''), $stats);
        return $stats;
    }
}
