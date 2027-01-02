<?php
declare(strict_types=1);

/** BI_PAYMENTS (or stub) → ledger cash_moves / refunds when account and type are set. */
final class InfodentPaymentsImporter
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
        if (!InfodentConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            InfodentSyncStateRepository::mark('import_payments', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!InfodentConfig::ledgerReady()) {
            $stats['ok'] = true;
            $stats['skipped'] = 1;
            $stats['message'] = 'ledger_account_id / ledger_type_id not set — payments skipped';
            InfodentSyncStateRepository::mark('import_payments', true, '', $stats);
            return $stats;
        }
        if (!InfodentImportHub::boot()) {
            $stats['error'] = 'import module / id map required';
            InfodentSyncStateRepository::mark('import_payments', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!InfodentConfig::biEnabled() && !InfodentConfig::isStub()) {
            $stats['ok'] = true;
            $stats['message'] = 'bi_enabled=0 — payments skipped until BI option is on';
            InfodentSyncStateRepository::mark('import_payments', true, '', $stats);
            return $stats;
        }

        $accountId = InfodentConfig::int('ledger_account_id', 0);
        $typeId = InfodentConfig::int('ledger_type_id', 0);
        $refundType = InfodentConfig::int('ledger_refund_type_id', 0);
        if ($refundType < 1) {
            $refundType = $typeId;
        }

        $res = InfodentApiClient::biQuery(
            'select treatcode, paydate, payamount, paytype, paymethod, pcode from bi_payments'
        );
        if (!$res['ok']) {
            $stats['error'] = (string)($res['error'] ?? 'BI_PAYMENTS failed');
            InfodentSyncStateRepository::mark('import_payments', false, (string)$stats['error'], $stats);
            return $stats;
        }

        $cash = [];
        $refunds = [];
        foreach ($res['rows'] as $row) {
            $stats['fetched']++;
            $treat = (string)($row['treatcode'] ?? $row['TREATCODE'] ?? '');
            $amount = (float)($row['payamount'] ?? $row['PAYAMOUNT'] ?? 0);
            $paytype = (int)($row['paytype'] ?? $row['PAYTYPE'] ?? 0);
            $paydate = (string)($row['paydate'] ?? $row['PAYDATE'] ?? date('Y-m-d'));
            if ($treat === '' || abs($amount) < 0.00001) {
                $stats['skipped']++;
                continue;
            }
            $ext = $treat . '-' . $paytype . '-' . $paydate . '-' . (string)$amount;
            $item = [
                'external_id' => $ext,
                'account_id' => $accountId,
                'type_id' => $paytype === 1 ? $refundType : $typeId,
                'summ' => abs($amount),
                'dt' => $paydate,
                'descr' => 'Infodent treat ' . $treat,
            ];
            if ($paytype === 1) {
                $refunds[] = $item;
            } else {
                $cash[] = $item;
            }
        }

        $apply = InfodentImportHub::apply([
            'external_batch_id' => 'infodent-payments-' . date('YmdHis') . '-' . bin2hex(random_bytes(3)),
            'dry_run' => $dryRun,
            'cash_moves' => $cash,
            'refunds' => $refunds,
        ]);
        $stats['created'] = (int)($apply['created'] ?? 0);
        $stats['skipped'] += (int)($apply['skipped'] ?? 0);
        $stats['errors'] = (int)($apply['errors'] ?? 0);
        $stats['ok'] = empty($apply['error']) || $stats['created'] > 0 || $dryRun;
        if (!empty($apply['error'])) {
            $stats['error'] = (string)$apply['error'];
        }
        InfodentSyncStateRepository::mark('import_payments', !empty($stats['ok']), (string)($stats['error'] ?? ''), $stats);
        return $stats;
    }
}
