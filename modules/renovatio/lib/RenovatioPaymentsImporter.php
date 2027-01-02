<?php
declare(strict_types=1);

/** getInvoices → cash_moves when ledger account and type are set. */
final class RenovatioPaymentsImporter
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
        if (!RenovatioConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            RenovatioSyncStateRepository::mark('import_payments', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!RenovatioImportHub::boot()) {
            $stats['error'] = 'import module / id map required';
            RenovatioSyncStateRepository::mark('import_payments', false, (string)$stats['error'], $stats);
            return $stats;
        }

        $params = [
            'date_from' => RenovatioFields::toDmy(date('Y-m-d', strtotime('-89 days'))),
            'date_to' => RenovatioFields::toDmy(date('Y-m-d')),
        ];
        $res = RenovatioApiClient::rows('getInvoices', $params, true);
        if (!$res['ok']) {
            $res = RenovatioApiClient::rows('getInvoices', $params);
        }
        if (!$res['ok']) {
            $stats['error'] = (string)($res['error'] ?? 'payments failed');
            RenovatioSyncStateRepository::mark('import_payments', false, (string)$stats['error'], $stats);
            return $stats;
        }

        $cash = [];
        $accountId = RenovatioConfig::int('ledger_account_id', 0);
        $typeId = RenovatioConfig::int('ledger_type_id', 0);
        $refundType = RenovatioConfig::int('ledger_refund_type_id', 0);
        $ledgerOn = RenovatioConfig::ledgerReady();

        foreach ($res['rows'] as $row) {
            $stats['fetched']++;
            if (!empty($row['is_deleted']) || !empty($row['deleted_at'])) {
                $stats['skipped']++;
                continue;
            }
            $amount = (float)($row['value'] ?? $row['sum'] ?? $row['amount'] ?? 0);
            if ($amount == 0.0) {
                $stats['skipped']++;
                continue;
            }
            $dt = RenovatioFields::toYmd((string)($row['date'] ?? ''));
            if ($dt === '') {
                $dt = date('Y-m-d');
            }
            $payId = trim((string)($row['id'] ?? $row['number'] ?? ''));
            $visitId = trim((string)($row['appointment_id'] ?? ''));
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
                'descr' => 'Renovatio invoice ' . ($visitId !== '' ? $visitId : $clientId),
            ];
            if ($clientId !== '') {
                $item['client_external_id'] = $clientId;
            }
            $cash[] = $item;
        }

        if (!$ledgerOn) {
            $stats['ok'] = true;
            $stats['message'] = 'ledger_account_id / ledger_type_id not set — cash moves skipped';
            RenovatioSyncStateRepository::mark('import_payments', true, '', $stats);
            return $stats;
        }

        $apply = RenovatioImportHub::apply([
            'external_batch_id' => 'renovatio-payments-' . date('YmdHis'),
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
        RenovatioSyncStateRepository::mark('import_payments', !empty($stats['ok']), (string)($stats['error'] ?? ''), $stats);
        return $stats;
    }
}
