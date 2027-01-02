<?php
declare(strict_types=1);

/** GET /payments (dateAfter/dateBefore) → cash_moves when ledger account and type are set. */
final class MedodsPaymentsImporter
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
        if (!MedodsConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            MedodsSyncStateRepository::mark('import_payments', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!MedodsImportHub::boot()) {
            $stats['error'] = 'import module / id map required';
            MedodsSyncStateRepository::mark('import_payments', false, (string)$stats['error'], $stats);
            return $stats;
        }

        $from = date('Y-m-d', strtotime('-89 days'));
        $to = date('Y-m-d');
        $query = [
            'dateAfter' => $from,
            'dateBefore' => $to,
        ];
        $clinicId = MedodsConfig::clinicId();
        if ($clinicId > 0) {
            $query['clinicId'] = $clinicId;
        }
        $res = MedodsApiClient::listAll('payments', $query);
        if (!$res['ok']) {
            $stats['error'] = (string)($res['error'] ?? 'payments failed');
            MedodsSyncStateRepository::mark('import_payments', false, (string)$stats['error'], $stats);
            return $stats;
        }

        $cash = [];
        $accountId = MedodsConfig::int('ledger_account_id', 0);
        $typeId = MedodsConfig::int('ledger_type_id', 0);
        $refundType = MedodsConfig::int('ledger_refund_type_id', 0);
        $ledgerOn = MedodsConfig::ledgerReady();

        foreach ($res['rows'] as $row) {
            $stats['fetched']++;
            $amount = (float)($row['totalPaid'] ?? $row['totalIncome'] ?? 0);
            $kind = (string)($row['kind'] ?? '');
            $isRefund = in_array($kind, ['order_refund', 'cash_in_refund', 'cash_out'], true);
            if ($amount == 0.0 && !$isRefund) {
                $stats['skipped']++;
                continue;
            }
            $extId = trim((string)($row['id'] ?? ''));
            $clientId = trim((string)($row['destinationClientId'] ?? ''));
            $dt = MedodsFields::toYmd((string)($row['date'] ?? ''));
            if ($dt === '') {
                $dt = date('Y-m-d');
            }
            if (!$ledgerOn) {
                $stats['skipped']++;
                continue;
            }
            $moveType = $typeId;
            $summ = abs($amount);
            if ($isRefund && $refundType > 0) {
                $moveType = $refundType;
            }
            $item = [
                'external_id' => 'pay-' . ($extId !== '' ? $extId : $dt . '-' . $clientId),
                'account_id' => $accountId,
                'type_id' => $moveType,
                'summ' => $summ,
                'dt' => $dt,
                'descr' => 'MEDODS payment ' . $extId,
            ];
            if ($clientId !== '') {
                $item['client_external_id'] = $clientId;
            }
            $cash[] = $item;
        }

        if (!$ledgerOn) {
            $stats['ok'] = true;
            $stats['message'] = 'ledger_account_id / ledger_type_id not set — cash moves skipped';
            MedodsSyncStateRepository::mark('import_payments', true, '', $stats);
            return $stats;
        }

        $apply = MedodsImportHub::apply([
            'external_batch_id' => 'medods-payments-' . date('YmdHis'),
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
        MedodsSyncStateRepository::mark('import_payments', !empty($stats['ok']), (string)($stats['error'] ?? ''), $stats);
        return $stats;
    }
}
