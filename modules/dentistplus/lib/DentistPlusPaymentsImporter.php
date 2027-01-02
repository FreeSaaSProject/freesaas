<?php
declare(strict_types=1);

/** GET /payments → cash_moves when ledger account and type are set. */
final class DentistPlusPaymentsImporter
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
        if (!DentistPlusConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            DentistPlusSyncStateRepository::mark('import_payments', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!DentistPlusImportHub::boot()) {
            $stats['error'] = 'import module / id map required';
            DentistPlusSyncStateRepository::mark('import_payments', false, (string)$stats['error'], $stats);
            return $stats;
        }

        $from = date('Y-m-d', strtotime('-89 days'));
        $to = date('Y-m-d');
        $res = DentistPlusApiClient::listAll('payments', [
            'date_from' => $from,
            'date_to' => $to,
        ], 50, 200);
        if (!$res['ok']) {
            $stats['error'] = (string)($res['error'] ?? 'payments failed');
            DentistPlusSyncStateRepository::mark('import_payments', false, (string)$stats['error'], $stats);
            return $stats;
        }

        $cash = [];
        $accountId = DentistPlusConfig::int('ledger_account_id', 0);
        $typeId = DentistPlusConfig::int('ledger_type_id', 0);
        $refundType = DentistPlusConfig::int('ledger_refund_type_id', 0);
        $ledgerOn = DentistPlusConfig::ledgerReady();

        foreach ($res['rows'] as $row) {
            $stats['fetched']++;
            if (!empty($row['deleted_at'])) {
                $stats['skipped']++;
                continue;
            }
            $amount = (float)($row['sum'] ?? $row['amount'] ?? 0);
            if ($amount == 0.0) {
                $stats['skipped']++;
                continue;
            }
            $dt = DentistPlusFields::toYmd((string)($row['date'] ?? ''));
            if ($dt === '') {
                $dt = date('Y-m-d');
            }
            $payId = trim((string)($row['id'] ?? ''));
            $visitId = trim((string)($row['visit_id'] ?? ''));
            $clientId = trim((string)($row['client_id'] ?? $row['patient_id'] ?? ''));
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
                'descr' => 'Dentist Plus payment ' . ($visitId !== '' ? $visitId : $clientId),
            ];
            if ($clientId !== '') {
                $item['client_external_id'] = $clientId;
            }
            $cash[] = $item;
        }

        if (!$ledgerOn) {
            $stats['ok'] = true;
            $stats['message'] = 'ledger_account_id / ledger_type_id not set — cash moves skipped';
            DentistPlusSyncStateRepository::mark('import_payments', true, '', $stats);
            return $stats;
        }

        $apply = DentistPlusImportHub::apply([
            'external_batch_id' => 'dentistplus-payments-' . date('YmdHis'),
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
        DentistPlusSyncStateRepository::mark('import_payments', !empty($stats['ok']), (string)($stats['error'] ?? ''), $stats);
        return $stats;
    }
}
