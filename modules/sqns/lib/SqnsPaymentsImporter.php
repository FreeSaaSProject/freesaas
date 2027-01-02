<?php
declare(strict_types=1);

/** GET /payments (window up to 90 days) → cash_moves when ledger account and type are set. */
final class SqnsPaymentsImporter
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
        if (!SqnsConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            SqnsSyncStateRepository::mark('import_payments', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!SqnsImportHub::boot()) {
            $stats['error'] = 'import module / id map required';
            SqnsSyncStateRepository::mark('import_payments', false, (string)$stats['error'], $stats);
            return $stats;
        }

        $from = date('Y-m-d', strtotime('-89 days'));
        $to = date('Y-m-d');
        $res = SqnsApiClient::listAll('api/v2/payments', [
            'dateFrom' => $from,
            'dateTo' => $to,
        ]);
        if (!$res['ok']) {
            $stats['error'] = (string)($res['error'] ?? 'payments failed');
            SqnsSyncStateRepository::mark('import_payments', false, (string)$stats['error'], $stats);
            return $stats;
        }

        $cash = [];
        $accountId = SqnsConfig::int('ledger_account_id', 0);
        $typeId = SqnsConfig::int('ledger_type_id', 0);
        $refundType = SqnsConfig::int('ledger_refund_type_id', 0);
        $ledgerOn = SqnsConfig::ledgerReady();

        foreach ($res['rows'] as $i => $row) {
            $stats['fetched']++;
            $amount = (float)($row['amount'] ?? 0);
            if ($amount == 0.0) {
                $stats['skipped']++;
                continue;
            }
            $ts = (int)($row['date'] ?? 0);
            $dt = $ts > 0 ? date('Y-m-d', $ts) : date('Y-m-d');
            $visitId = trim((string)($row['visitId'] ?? ''));
            $clientId = trim((string)($row['clientId'] ?? ''));
            $ext = 'pay-' . ($visitId !== '' ? $visitId : (string)$i) . '-' . (string)$ts;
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
                'descr' => 'SQNS payment ' . ($visitId !== '' ? $visitId : $clientId),
            ];
            if ($clientId !== '') {
                $item['client_external_id'] = $clientId;
            }
            $cash[] = $item;
        }

        if (!$ledgerOn) {
            $stats['ok'] = true;
            $stats['message'] = 'ledger_account_id / ledger_type_id not set — cash moves skipped';
            SqnsSyncStateRepository::mark('import_payments', true, '', $stats);
            return $stats;
        }

        $apply = SqnsImportHub::apply([
            'external_batch_id' => 'sqns-payments-' . date('YmdHis'),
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
        SqnsSyncStateRepository::mark('import_payments', !empty($stats['ok']), (string)($stats['error'] ?? ''), $stats);
        return $stats;
    }
}
