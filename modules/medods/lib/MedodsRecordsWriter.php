<?php
declare(strict_types=1);

/**
 * Clinical protocol archive when data_scope is clinical.
 * HTML is stored as a docs instance and kept in base_medods_protocol.
 */
final class MedodsRecordsWriter
{
    /**
     * @param array<string,mixed> $item
     */
    public static function writeProtocol(array $item, bool $dryRun): bool
    {
        $pcode = trim((string)($item['clientId'] ?? ''));
        $clientId = $pcode !== '' ? (MedodsIdMapRepository::findLocalId('client', $pcode) ?? 0) : 0;
        if ($clientId < 1) {
            return false;
        }
        $extId = trim((string)($item['id'] ?? ''));
        $html = (string)($item['html'] ?? '');
        if ($extId === '' || trim($html) === '') {
            return false;
        }
        if ($dryRun) {
            return self::docsReady() || Database::tableExists('base_medods_protocol');
        }
        $instanceId = 0;
        if (self::docsReady()) {
            $instanceId = self::writeDocsArchive($clientId, $item);
        }
        if (Database::tableExists('base_medods_protocol')) {
            $now = time();
            Database::pdo()->prepare(
                'INSERT INTO base_medods_protocol
                 (ext_id, id_client, id_instance, protocol_name, protocol_at, html, created_at, updated_at)
                 VALUES (?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE
                   id_client = VALUES(id_client),
                   id_instance = VALUES(id_instance),
                   protocol_name = VALUES(protocol_name),
                   protocol_at = VALUES(protocol_at),
                   html = VALUES(html),
                   updated_at = VALUES(updated_at)'
            )->execute([
                $extId,
                $clientId,
                $instanceId,
                mb_substr(trim((string)($item['title'] ?? '')), 0, 255),
                mb_substr(trim((string)($item['date'] ?? '')), 0, 32),
                $html,
                $now,
                $now,
            ]);
        }
        if ($instanceId > 0) {
            MedodsIdMapRepository::upsert('protocol', $extId, $instanceId);
        }
        return $instanceId > 0 || Database::tableExists('base_medods_protocol');
    }

    /** @param array<string,mixed> $item */
    private static function writeDocsArchive(int $clientId, array $item): int
    {
        $def = self::ensureProtocolDef();
        if ($def === null) {
            return 0;
        }
        $extId = trim((string)($item['id'] ?? ''));
        $mapped = $extId !== '' ? (MedodsIdMapRepository::findLocalId('protocol', $extId) ?? 0) : 0;
        $html = mb_substr((string)($item['html'] ?? ''), 0, 20000);
        $fields = [
            'html' => $html,
            'protocol_name' => trim((string)($item['title'] ?? '')),
            'protocol_date' => trim((string)($item['date'] ?? '')),
            'diagnosis' => trim((string)($item['diagnosis'] ?? '')),
        ];
        try {
            if ($mapped > 0 && DocsInstancesRepository::find($mapped) !== null) {
                DocsInstancesRepository::updateFields($mapped, $fields, 'medods');
                return $mapped;
            }
            return DocsInstancesRepository::create($def, [
                'client' => $clientId,
                'payload' => $fields,
                'source' => 'medods',
            ]);
        } catch (Throwable $e) {
            return 0;
        }
    }

    /** @return array<string,mixed>|null */
    private static function ensureProtocolDef(): ?array
    {
        if (!self::docsReady()) {
            return null;
        }
        $existing = DocsDefsRepository::findByCode('medods_protocol');
        if ($existing !== null) {
            return $existing;
        }
        try {
            $id = DocsDefsRepository::create(
                [
                    'code' => 'medods_protocol',
                    'kind' => 'medcard_visit',
                    'name' => t('medods.docs.protocol_name'),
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
                            'title' => t('medods.docs.protocol_name'),
                            'fields' => [
                                ['id' => 'protocol_name', 'type' => 'text', 'label' => t('medods.docs.protocol_name')],
                                ['id' => 'protocol_date', 'type' => 'text', 'label' => t('medods.docs.protocol_date')],
                                ['id' => 'diagnosis', 'type' => 'text', 'label' => t('medods.docs.protocol_diagnosis')],
                                ['id' => 'html', 'type' => 'textarea', 'label' => t('medods.docs.protocol_html')],
                            ],
                        ]],
                    ], JSON_UNESCAPED_UNICODE),
                    'print_html' => '<p>{protocol_name} {protocol_date}</p><div>{html}</div>',
                ]
            );
            return DocsDefsRepository::find($id);
        } catch (Throwable $e) {
            return DocsDefsRepository::findByCode('medods_protocol');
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
}
