<?php
declare(strict_types=1);

/**
 * Identity extras and clinical EPMZ archive when data_scope is raised.
 * Passport/addresses go through ImportApply; SNILS and workplace go to docs / egisz.
 */
final class ArchimedRecordsWriter
{
    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function identityPayload(array $row): array
    {
        $out = [];
        $docs = ArchimedFields::documentsOf($row);
        if ($docs['serie'] !== '') {
            $out['passport_serie'] = $docs['serie'];
        }
        if ($docs['number'] !== '') {
            $out['passport_number'] = $docs['number'];
        }
        if ($docs['issued_by'] !== '') {
            $out['passport_issued_by'] = $docs['issued_by'];
        }
        if ($docs['issued_at'] !== '') {
            $out['passport_issued_at'] = $docs['issued_at'];
        }
        $addr = trim((string)($row['registration_address'] ?? ''));
        if ($addr !== '') {
            $out['address_passport'] = $addr;
        }
        $fact = trim((string)($row['residence_address'] ?? ''));
        if ($fact !== '') {
            $out['address_fact'] = $fact;
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $row
     * @return array{snils:bool,workplace:bool,skipped:int,journal:list<string>}
     */
    public static function writeIdentityExtras(int $clientId, array $row, bool $dryRun): array
    {
        $stats = ['snils' => false, 'workplace' => false, 'skipped' => 0, 'journal' => []];
        if ($clientId < 1) {
            return $stats;
        }
        $docs = ArchimedFields::documentsOf($row);
        $snils = $docs['snils'];
        $work = trim((string)($row['work_name'] ?? ''));
        $prof = trim((string)($row['profession'] ?? ''));
        if ($snils === '' && $work === '' && $prof === '') {
            return $stats;
        }
        if ($dryRun) {
            $stats['snils'] = $snils !== '';
            $stats['workplace'] = $work !== '' || $prof !== '';
            return $stats;
        }
        if ($snils !== '') {
            $stats['snils'] = self::writeSnils($clientId, $snils);
            if (!$stats['snils']) {
                $stats['skipped']++;
                $stats['journal'][] = 'snils: nowhere to store (enable docs or egisz)';
            }
        }
        if ($work !== '' || $prof !== '') {
            $fields = [];
            if ($work !== '') {
                $fields['work_place'] = $work;
            }
            if ($prof !== '') {
                $fields['work_position'] = $prof;
            }
            $stats['workplace'] = self::writeProfileFields($clientId, $fields);
            if (!$stats['workplace']) {
                $stats['skipped']++;
                $stats['journal'][] = 'workplace: nowhere to store (enable docs)';
            }
        }
        return $stats;
    }

    /**
     * @param array<string,mixed> $item
     */
    public static function writeEpmz(array $item, bool $dryRun): bool
    {
        $pcode = trim((string)($item['pcode'] ?? ''));
        $clientId = $pcode !== '' ? (ArchimedIdMapRepository::findLocalId('client', $pcode) ?? 0) : 0;
        if ($clientId < 1) {
            return false;
        }
        $extId = trim((string)($item['id'] ?? ''));
        $html = (string)($item['html'] ?? '');
        if ($extId === '' || trim($html) === '') {
            return false;
        }
        if ($dryRun) {
            return self::docsReady() || Database::tableExists('base_archimed_epmz');
        }
        $eventId = (int)($item['event_id'] ?? 0);
        $instanceId = 0;
        if (self::docsReady()) {
            $instanceId = self::writeDocsArchive($clientId, $eventId, $item);
        }
        if (Database::tableExists('base_archimed_epmz')) {
            $now = time();
            Database::pdo()->prepare(
                'INSERT INTO base_archimed_epmz
                 (ext_id, id_client, id_event, id_instance, protocol_name, protocol_at, html, created_at, updated_at)
                 VALUES (?,?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE
                   id_client = VALUES(id_client),
                   id_event = VALUES(id_event),
                   id_instance = VALUES(id_instance),
                   protocol_name = VALUES(protocol_name),
                   protocol_at = VALUES(protocol_at),
                   html = VALUES(html),
                   updated_at = VALUES(updated_at)'
            )->execute([
                $extId,
                $clientId,
                $eventId,
                $instanceId,
                mb_substr(trim((string)($item['name'] ?? '')), 0, 255),
                mb_substr(trim((string)($item['date'] ?? '')), 0, 32),
                $html,
                $now,
                $now,
            ]);
        }
        if ($instanceId > 0) {
            ArchimedIdMapRepository::upsert('epmz', $extId, $instanceId);
        }
        return $instanceId > 0 || Database::tableExists('base_archimed_epmz');
    }

    /** @param array<string,mixed> $item */
    private static function writeDocsArchive(int $clientId, int $eventId, array $item): int
    {
        $def = self::ensureEpmzDef();
        if ($def === null) {
            return 0;
        }
        $extId = trim((string)($item['id'] ?? ''));
        $mapped = $extId !== '' ? (ArchimedIdMapRepository::findLocalId('epmz', $extId) ?? 0) : 0;
        $html = mb_substr((string)($item['html'] ?? ''), 0, 20000);
        $fields = [
            'html' => $html,
            'protocol_name' => trim((string)($item['name'] ?? '')),
            'protocol_date' => trim((string)($item['date'] ?? '')),
            'diagnosis' => trim((string)($item['diagnosis'] ?? '')),
        ];
        try {
            if ($mapped > 0 && DocsInstancesRepository::find($mapped) !== null) {
                DocsInstancesRepository::updateFields($mapped, $fields, 'archimed');
                return $mapped;
            }
            return DocsInstancesRepository::create($def, [
                'client' => $clientId,
                'event' => $eventId,
                'payload' => $fields,
                'source' => 'archimed',
            ]);
        } catch (Throwable $e) {
            return 0;
        }
    }

    /** @return array<string,mixed>|null */
    private static function ensureEpmzDef(): ?array
    {
        if (!self::docsReady()) {
            return null;
        }
        $existing = DocsDefsRepository::findByCode('archimed_epmz');
        if ($existing !== null) {
            return $existing;
        }
        try {
            $id = DocsDefsRepository::create(
                [
                    'code' => 'archimed_epmz',
                    'kind' => 'medcard_visit',
                    'name' => t('archimed.docs.epmz_name'),
                    'scope' => 'event',
                    'trigger_mode' => 'manual',
                    'trigger_types' => [],
                    'trigger_procs' => [],
                    'expire_days' => 0,
                    'require_medcard' => 0,
                    'enabled' => 1,
                    'num' => 900,
                ],
                [
                    'schema_json' => (string)json_encode([
                        'sections' => [[
                            'id' => 'archive',
                            'title' => t('archimed.docs.epmz_name'),
                            'fields' => [
                                ['id' => 'protocol_name', 'type' => 'text', 'label' => t('archimed.docs.epmz_name')],
                                ['id' => 'protocol_date', 'type' => 'text', 'label' => t('archimed.docs.epmz_date')],
                                ['id' => 'diagnosis', 'type' => 'text', 'label' => t('archimed.docs.epmz_diagnosis')],
                                ['id' => 'html', 'type' => 'textarea', 'label' => t('archimed.docs.epmz_html')],
                            ],
                        ]],
                    ], JSON_UNESCAPED_UNICODE),
                    'print_html' => '<p>{protocol_name} {protocol_date}</p><div>{html}</div>',
                ]
            );
            return DocsDefsRepository::find($id);
        } catch (Throwable $e) {
            return DocsDefsRepository::findByCode('archimed_epmz');
        }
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
                DocsInstancesRepository::updateFields((int)$latest['id'], $fields, 'archimed');
                return true;
            }
            DocsInstancesRepository::create($def, [
                'client' => $clientId,
                'payload' => $fields,
                'source' => 'archimed',
            ]);
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function docsReady(): bool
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
