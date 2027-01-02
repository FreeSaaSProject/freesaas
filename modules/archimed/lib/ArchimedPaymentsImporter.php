<?php
declare(strict_types=1);

/** accounts + accountcontents → procedures and cash_moves when ledger account/type are set. */
final class ArchimedPaymentsImporter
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
            'procedures' => 0,
        ];
        if (!ArchimedConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            ArchimedSyncStateRepository::mark('import_payments', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!ArchimedImportHub::boot()) {
            $stats['error'] = 'import module / id map required';
            ArchimedSyncStateRepository::mark('import_payments', false, (string)$stats['error'], $stats);
            return $stats;
        }

        $accounts = ArchimedApiClient::listAll('accounts', [
            'id', 'patient_id', 'creation_datetime', 'services_cost', 'payments_cost', 'isopen', 'updatedatetime',
        ]);
        if (!$accounts['ok']) {
            $stats['error'] = (string)($accounts['error'] ?? 'accounts failed');
            ArchimedSyncStateRepository::mark('import_payments', false, (string)$stats['error'], $stats);
            return $stats;
        }

        $procedures = [];
        $cash = [];
        $accountId = ArchimedConfig::int('ledger_account_id', 0);
        $typeId = ArchimedConfig::int('ledger_type_id', 0);
        $ledgerOn = ArchimedConfig::ledgerReady();

        foreach ($accounts['rows'] as $row) {
            $stats['fetched']++;
            $aid = trim((string)($row['id'] ?? ''));
            $pcode = trim((string)($row['patient_id'] ?? ''));
            if ($aid === '') {
                $stats['skipped']++;
                continue;
            }
            $contents = ArchimedApiClient::listAll('accounts/' . rawurlencode($aid) . '/accountcontents', []);
            $dt = ArchimedFields::dmyToYmd((string)($row['creation_datetime'] ?? $row['updatedatetime'] ?? ''));
            if ($dt === '') {
                $dt = date('Y-m-d');
            }
            $start = strtotime($dt . ' 12:00:00') ?: time();
            if (!empty($contents['ok'])) {
                foreach ($contents['rows'] as $c) {
                    $cid = trim((string)($c['id'] ?? ''));
                    $svc = trim((string)($c['service_id'] ?? ''));
                    $summ = (float)($c['cost'] ?? $c['price'] ?? 0);
                    if ($cid === '') {
                        continue;
                    }
                    $proc = [
                        'external_id' => 'acc-' . $aid . '-' . $cid,
                        'dtstart' => $start,
                        'dtend' => $start + 1800,
                        'summ' => $summ,
                    ];
                    if ($pcode !== '') {
                        $proc['client_external_id'] = $pcode;
                    }
                    $doc = trim((string)($c['doctor_id'] ?? $c['doc_id'] ?? ''));
                    if ($doc !== '') {
                        $proc['staff_external_id'] = $doc;
                    }
                    if ($svc !== '') {
                        $proc['service_external_id'] = $svc;
                    }
                    $procedures[] = $proc;
                }
            }
            $paid = (float)($row['payments_cost'] ?? 0);
            if ($ledgerOn && $paid > 0) {
                $cash[] = [
                    'external_id' => 'accpay-' . $aid,
                    'account_id' => $accountId,
                    'type_id' => $typeId,
                    'summ' => $paid,
                    'dt' => $dt,
                    'descr' => 'ArchiMed account ' . $aid,
                ];
            } elseif ($paid > 0 && !$ledgerOn) {
                $stats['skipped']++;
            }
        }

        if ($procedures !== []) {
            $applyProc = ArchimedImportHub::apply([
                'external_batch_id' => 'archimed-acc-svc-' . date('YmdHis'),
                'dry_run' => $dryRun,
                'procedures' => $procedures,
            ]);
            $stats['procedures'] = (int)($applyProc['created'] ?? 0);
        }

        if (!$ledgerOn) {
            $stats['ok'] = true;
            $stats['message'] = 'ledger_account_id / ledger_type_id not set — cash moves skipped';
            ArchimedSyncStateRepository::mark('import_payments', true, '', $stats);
            return $stats;
        }

        $apply = ArchimedImportHub::apply([
            'external_batch_id' => 'archimed-payments-' . date('YmdHis'),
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
        ArchimedSyncStateRepository::mark('import_payments', !empty($stats['ok']), (string)($stats['error'] ?? ''), $stats);
        return $stats;
    }
}
