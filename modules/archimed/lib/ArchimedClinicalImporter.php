<?php
declare(strict_types=1);

/** Pull EPMZ HTML into a docs archive instance. Off unless data_scope=clinical. */
final class ArchimedClinicalImporter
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
            'scope' => ArchimedConfig::effectiveScope(),
            'sample_errors' => [],
        ];
        if (!ArchimedConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            ArchimedSyncStateRepository::mark('import_clinical', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!ArchimedConfig::keepClinical()) {
            $stats['ok'] = true;
            $stats['skipped'] = 1;
            $stats['message'] = 'data_scope is not clinical — EPMZ skipped';
            ArchimedSyncStateRepository::mark('import_clinical', true, '', $stats);
            return $stats;
        }
        if (!ArchimedRecordsWriter::docsReady()) {
            $stats['error'] = 'docs module required for clinical archive';
            ArchimedSyncStateRepository::mark('import_clinical', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!ArchimedConfig::apiReady() || !ArchimedImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            ArchimedSyncStateRepository::mark('import_clinical', false, (string)$stats['error'], $stats);
            return $stats;
        }

        ArchimedSyncContext::begin('archimed');
        try {
            $clients = ArchimedApiClient::listAll('medcards', ['id']);
            if (!$clients['ok']) {
                $stats['error'] = (string)($clients['error'] ?? 'medcards failed');
                ArchimedSyncStateRepository::mark('import_clinical', false, (string)$stats['error'], $stats);
                return $stats;
            }
            foreach ($clients['rows'] as $card) {
                $pcode = trim((string)($card['id'] ?? ''));
                if ($pcode === '') {
                    continue;
                }
                $local = ArchimedIdMapRepository::findLocalId('client', $pcode);
                if ($local === null || $local < 1) {
                    $stats['skipped']++;
                    continue;
                }
                $epmz = ArchimedApiClient::listAll('epmz', ['id', 'date', 'html', 'name', 'creator', 'number', 'fullname'], [
                    'mcid' => $pcode,
                ]);
                if (!$epmz['ok']) {
                    $stats['skipped']++;
                    if (count($stats['sample_errors']) < 8) {
                        $stats['sample_errors'][] = (string)($epmz['error'] ?? 'epmz failed');
                    }
                    continue;
                }
                foreach ($epmz['rows'] as $row) {
                    $stats['fetched']++;
                    $item = $row;
                    $item['pcode'] = $pcode;
                    $item['diagnosis'] = self::diagnosisFromHtml((string)($row['html'] ?? ''));
                    if (ArchimedRecordsWriter::writeEpmz($item, $dryRun)) {
                        $stats['written']++;
                    } else {
                        $stats['skipped']++;
                    }
                }
            }
            $stats['ok'] = true;
            ArchimedSyncStateRepository::mark('import_clinical', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            ArchimedSyncStateRepository::mark('import_clinical', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            ArchimedSyncContext::end();
        }
    }

    private static function diagnosisFromHtml(string $html): string
    {
        if (preg_match('/Диагноз[^<]*<\/[^>]+>\s*<[^>]+>([^<]+)/u', $html, $m)) {
            return trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        return '';
    }
}
