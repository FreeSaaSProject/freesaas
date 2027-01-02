<?php
declare(strict_types=1);

/**
 * Persist identity extras and clinical visit text when cutover flags are on.
 * Writes only into owning modules (clients fields via ImportApply, SNILS via egisz/docs, chart text via docs).
 */
final class InfodentRecordsWriter
{
    /**
     * Map a kept Infodent client row onto ImportApply identity keys.
     *
     * @param array<string,string> $row
     * @return array<string,mixed>
     */
    public static function identityPayload(array $row): array
    {
        $out = [];
        $serie = trim((string)($row['PASPSER'] ?? ''));
        $number = trim((string)($row['PASPNUM'] ?? ''));
        $combined = trim((string)($row['PASSPORT'] ?? ''));
        if ($serie === '' && $number === '' && $combined !== '') {
            $number = $combined;
        }
        if ($serie !== '') {
            $out['passport_serie'] = $serie;
        }
        if ($number !== '') {
            $out['passport_number'] = $number;
        }
        $issuedBy = trim((string)($row['PASPVID'] ?? ''));
        if ($issuedBy !== '') {
            $out['passport_issued_by'] = $issuedBy;
        }
        $issuedAt = InfodentXml::ymdToDate((string)($row['PASPDATE'] ?? ''));
        if ($issuedAt !== '') {
            $out['passport_issued_at'] = $issuedAt;
        }
        $addr = trim((string)($row['PADDR'] ?? ''));
        if ($addr !== '') {
            $out['address_passport'] = $addr;
        }
        $fact = trim((string)($row['PADDR2'] ?? ''));
        if ($fact !== '') {
            $out['address_fact'] = $fact;
        }
        $comment = trim((string)($row['COMMENT'] ?? ''));
        if ($comment !== '') {
            $out['notes'] = $comment;
        }
        return $out;
    }

    /**
     * SNILS and workplace after the client row exists.
     *
     * @param array<string,string> $row
     * @return array{snils:bool,workplace:bool,skipped:int}
     */
    public static function writeIdentityExtras(int $clientId, array $row, bool $dryRun): array
    {
        $stats = ['snils' => false, 'workplace' => false, 'skipped' => 0];
        if ($clientId < 1) {
            return $stats;
        }
        $snils = trim((string)($row['SNILS'] ?? ''));
        $work = trim((string)($row['TREATPLACE'] ?? $row['WORKPLACE'] ?? $row['WORK_PLACE'] ?? ''));
        if ($snils === '' && $work === '') {
            return $stats;
        }
        if ($dryRun) {
            $stats['snils'] = $snils !== '';
            $stats['workplace'] = $work !== '';
            return $stats;
        }
        if ($snils !== '') {
            $stats['snils'] = self::writeSnils($clientId, $snils);
            if (!$stats['snils']) {
                $stats['skipped']++;
            }
        }
        if ($work !== '') {
            $stats['workplace'] = self::writeProfileFields($clientId, ['work_place' => $work]);
            if (!$stats['workplace']) {
                $stats['skipped']++;
            }
        }
        return $stats;
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return array{written:int,skipped:int}
     */
    public static function writeClinicalBatch(array $items, bool $dryRun): array
    {
        $stats = ['written' => 0, 'skipped' => 0];
        if ($items === []) {
            return $stats;
        }
        if (!self::docsReady()) {
            $stats['skipped'] = count($items);
            return $stats;
        }
        foreach ($items as $item) {
            if (self::writeClinical($item, $dryRun)) {
                $stats['written']++;
            } else {
                $stats['skipped']++;
            }
        }
        return $stats;
    }

    /**
     * @param array<string,mixed> $item
     */
    public static function writeClinical(array $item, bool $dryRun): bool
    {
        $pcode = trim((string)($item['pcode'] ?? ''));
        $clientId = $pcode !== '' ? (InfodentIdMapRepository::findLocalId('client', $pcode) ?? 0) : 0;
        if ($clientId < 1) {
            return false;
        }
        $diagnosis = trim((string)($item['diagnosis'] ?? ''));
        $protocol = trim((string)($item['protocol'] ?? ''));
        if ($diagnosis === '' && $protocol === '') {
            return false;
        }
        if ($dryRun) {
            return self::docsReady();
        }
        if (!self::docsReady()) {
            return false;
        }
        DocsDefsRepository::ensureSeeded();
        $def = DocsDefsRepository::findByCode('medcard_visit') ?? DocsDefsRepository::firstOfKind('medcard_visit');
        if ($def === null) {
            return false;
        }
        $schedId = trim((string)($item['schedid'] ?? ''));
        $eventId = $schedId !== '' ? (InfodentIdMapRepository::findLocalId('appointment', $schedId) ?? 0) : 0;
        $treat = trim((string)($item['treatcode'] ?? ''));
        $procId = $treat !== '' ? (InfodentIdMapRepository::findLocalId('procedure', $treat) ?? 0) : 0;
        $fields = [];
        if ($diagnosis !== '') {
            $fields['dia_codes'] = $diagnosis;
        }
        if ($protocol !== '') {
            $fields['ana_obj'] = $protocol;
        }
        $existingId = 0;
        if ($eventId > 0) {
            $existingId = DocsInstancesRepository::findForEventDef($eventId, (int)$def['id']) ?? 0;
        }
        try {
            if ($existingId > 0) {
                DocsInstancesRepository::updateFields($existingId, $fields, 'infodent');
                return true;
            }
            DocsInstancesRepository::create($def, [
                'client' => $clientId,
                'event' => $eventId,
                'procedure' => $procId,
                'payload' => $fields,
                'source' => 'infodent',
            ]);
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function diagnosisFromRow(array $row): string
    {
        foreach (['DIAGNOSIS', 'MKB', 'ICD'] as $k) {
            $v = trim((string)($row[$k] ?? ''));
            if ($v !== '') {
                return $v;
            }
        }
        return '';
    }

    private static function writeSnils(int $clientId, string $snils): bool
    {
        $ok = false;
        if (self::egiszReady()) {
            $cur = EgiszClientIdsRepository::find($clientId);
            $ok = EgiszClientIdsRepository::upsert(
                $clientId,
                $snils,
                isset($cur['OMS_POLICY']) ? (string)$cur['OMS_POLICY'] : null,
                isset($cur['OMS_INSURER']) ? (string)$cur['OMS_INSURER'] : null
            ) || $ok;
        }
        if (self::docsReady()) {
            $ok = self::writeProfileFields($clientId, ['snils' => $snils]) || $ok;
        }
        return $ok;
    }

    /** @param array<string,string> $fields */
    private static function writeProfileFields(int $clientId, array $fields): bool
    {
        if (!self::docsReady()) {
            return false;
        }
        DocsDefsRepository::ensureSeeded();
        $def = DocsDefsRepository::findByCode('medcard_profile') ?? DocsDefsRepository::firstOfKind('medcard_profile');
        if ($def === null) {
            return false;
        }
        try {
            $latest = DocsInstancesRepository::latestForClient($clientId, 'medcard_profile');
            if ($latest !== null) {
                DocsInstancesRepository::updateFields((int)$latest['id'], $fields, 'infodent');
                return true;
            }
            DocsInstancesRepository::create($def, [
                'client' => $clientId,
                'payload' => $fields,
                'source' => 'infodent',
            ]);
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function docsReady(): bool
    {
        if (!Config::moduleEnabled('docs')) {
            return false;
        }
        foreach ([
            'DocsSchema.php',
            'DocsSeed.php',
            'DocsDefsRepository.php',
            'DocsInstancesRepository.php',
        ] as $file) {
            $path = base_path('modules/docs/lib/' . $file);
            if (!is_file($path)) {
                return false;
            }
            require_once $path;
        }
        return class_exists('DocsInstancesRepository', false) && DocsInstancesRepository::tableReady();
    }

    private static function egiszReady(): bool
    {
        if (!Config::moduleEnabled('egisz')) {
            return false;
        }
        foreach (['Snils.php', 'EgiszClientIdsRepository.php'] as $file) {
            $path = base_path('modules/egisz/lib/' . $file);
            if (!is_file($path)) {
                return false;
            }
            require_once $path;
        }
        return class_exists('EgiszClientIdsRepository', false);
    }
}
