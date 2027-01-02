<?php
declare(strict_types=1);

/** Payment web-scripts → cash_moves when ledger account and type are set. */
final class AdentaPaymentsImporter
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
        if (!AdentaConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            AdentaSyncStateRepository::mark('import_payments', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!AdentaImportHub::boot()) {
            $stats['error'] = 'import module / id map required';
            AdentaSyncStateRepository::mark('import_payments', false, (string)$stats['error'], $stats);
            return $stats;
        }

        $res = AdentaApiClient::payments();
        if (!$res['ok']) {
            $stats['error'] = (string)($res['error'] ?? 'payments failed');
            AdentaSyncStateRepository::mark('import_payments', false, (string)$stats['error'], $stats);
            return $stats;
        }

        $cash = [];
        $accountId = AdentaConfig::int('ledger_account_id', 0);
        $typeId = AdentaConfig::int('ledger_type_id', 0);
        $refundType = AdentaConfig::int('ledger_refund_type_id', 0);
        $ledgerOn = AdentaConfig::ledgerReady();

        foreach ($res['rows'] as $row) {
            $stats['fetched']++;
            if (!empty($row['deleted']) || (int)($row['action'] ?? 1) === 3) {
                $stats['skipped']++;
                continue;
            }
            $amount = (float)($row['amount'] ?? $row['total'] ?? 0);
            if ($amount == 0.0) {
                $stats['skipped']++;
                continue;
            }
            $dt = AdentaFields::toYmd((string)($row['date'] ?? ''));
            if ($dt === '') {
                $dt = date('Y-m-d');
            }
            $payId = trim((string)($row['id'] ?? ''));
            $clientId = trim((string)($row['patient_id'] ?? ''));
            $ext = 'pay-' . ($payId !== '' ? $payId : $dt);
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
                'descr' => 'Adenta payment ' . $payId,
            ];
            if ($clientId !== '') {
                $item['client_external_id'] = $clientId;
            }
            $cash[] = $item;
        }

        if (!$ledgerOn) {
            $stats['ok'] = true;
            $stats['message'] = 'ledger_account_id / ledger_type_id not set — cash moves skipped';
            AdentaSyncStateRepository::mark('import_payments', true, '', $stats);
            return $stats;
        }

        $apply = AdentaImportHub::apply([
            'external_batch_id' => 'adenta-payments-' . date('YmdHis'),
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
        AdentaSyncStateRepository::mark('import_payments', !empty($stats['ok']), (string)($stats['error'] ?? ''), $stats);
        return $stats;
    }
}
