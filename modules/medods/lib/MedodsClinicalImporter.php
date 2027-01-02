<?php
declare(strict_types=1);

/** Pull protocol HTML into a docs archive instance. Off unless data_scope=clinical. */
final class MedodsClinicalImporter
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
            'written' => 0,
            'skipped' => 0,
            'scope' => MedodsConfig::effectiveScope(),
            'sample_errors' => [],
        ];
        if (!MedodsConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            MedodsSyncStateRepository::mark('import_clinical', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!MedodsConfig::keepClinical()) {
            $stats['ok'] = true;
            $stats['skipped'] = 1;
            $stats['message'] = 'data_scope is not clinical — protocols skipped';
            MedodsSyncStateRepository::mark('import_clinical', true, '', $stats);
            return $stats;
        }
        if (!MedodsRecordsWriter::docsReady()) {
            $stats['error'] = 'docs module required for clinical archive';
            MedodsSyncStateRepository::mark('import_clinical', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!MedodsConfig::apiReady() || !MedodsImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            MedodsSyncStateRepository::mark('import_clinical', false, (string)$stats['error'], $stats);
            return $stats;
        }

        MedodsSyncContext::begin('medods');
        try {
            $query = [
                'dateAfter' => date('Y-m-d', strtotime('-365 days')),
                'dateBefore' => date('Y-m-d'),
            ];
            $clinicId = MedodsConfig::clinicId();
            if ($clinicId > 0) {
                $query['clinicId'] = $clinicId;
            }
            $list = MedodsApiClient::listAll('protocols', $query);
            if (!$list['ok']) {
                $stats['error'] = (string)($list['error'] ?? 'protocols failed');
                MedodsSyncStateRepository::mark('import_clinical', false, (string)$stats['error'], $stats);
                return $stats;
            }
            foreach ($list['rows'] as $row) {
                $stats['fetched']++;
                $id = trim((string)($row['id'] ?? ''));
                $item = $row;
                if ($id !== '' && trim((string)($row['html'] ?? '')) === '') {
                    $got = MedodsApiClient::call('GET', 'protocols/' . rawurlencode($id));
                    if (!empty($got['ok']) && is_array($got['json'])) {
                        $item = $got['json'] + $row;
                    }
                }
                $item['diagnosis'] = self::diagnosisOf($item);
                if (MedodsRecordsWriter::writeProtocol($item, $dryRun)) {
                    $stats['written']++;
                } else {
                    $stats['skipped']++;
                }
            }
            $stats['ok'] = true;
            MedodsSyncStateRepository::mark('import_clinical', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            MedodsSyncStateRepository::mark('import_clinical', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            MedodsSyncContext::end();
        }
    }

    /** @param array<string,mixed> $row */
    private static function diagnosisOf(array $row): string
    {
        $bits = [];
        foreach ((array)($row['diagnoses'] ?? []) as $d) {
            if (!is_array($d)) {
                continue;
            }
            $code = trim((string)($d['code'] ?? ''));
            $title = trim((string)($d['title'] ?? ''));
            $line = trim($code . ' ' . $title);
            if ($line !== '') {
                $bits[] = $line;
            }
        }
        return implode('; ', $bits);
    }
}
