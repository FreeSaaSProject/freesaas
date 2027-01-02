<?php
declare(strict_types=1);

/**
 * Surface A (/agent/audio_dicts/*) — scripts & dictionaries via agent_token.
 * For remote script-debug without a staff session. See modules/audio_dicts/docs/audio-scripts-debug.md.
 */
final class AudioDictsAgentOps
{
    public static function register(): void
    {
        $ops = [
            ['GET', '/agent/audio_dicts/scripts', 'audio_dicts.agent.scripts_list', [self::class, 'scriptsList'], [
                'description' => 'List root scripts (q, include_disabled=0|1)',
                'query' => ['q', 'include_disabled'],
            ]],
            ['GET', '/agent/audio_dicts/script', 'audio_dicts.agent.script_get', [self::class, 'scriptGet'], [
                'description' => 'Root + all parts + fingerprint hash; query id=',
                'query' => ['id'],
            ]],
            ['POST', '/agent/audio_dicts/script', 'audio_dicts.agent.script_save', [self::class, 'scriptSave'], [
                'description' => 'Update root meta + full parts tree; body: id, confirm=1, meta{}, parts[]',
                'body' => ['id', 'confirm', 'meta', 'parts'],
            ]],
            ['POST', '/agent/audio_dicts/script/part', 'audio_dicts.agent.script_part_save', [self::class, 'scriptPartSave'], [
                'description' => 'Upsert one part; body: script_id, part{} (id optional for create)',
                'body' => ['script_id', 'part', 'confirm'],
            ]],
            ['POST', '/agent/audio_dicts/script/part/delete', 'audio_dicts.agent.script_part_delete', [self::class, 'scriptPartDelete'], [
                'description' => 'Delete one part; body: script_id, part_id, confirm=1',
                'body' => ['script_id', 'part_id', 'confirm'],
            ]],
            ['GET', '/agent/audio_dicts/script/versions', 'audio_dicts.agent.script_versions', [self::class, 'scriptVersions'], [
                'description' => 'List published versions + dirty flag; query id=',
                'query' => ['id'],
            ]],
            ['POST', '/agent/audio_dicts/script/publish', 'audio_dicts.agent.script_publish', [self::class, 'scriptPublish'], [
                'description' => 'Save working tree into a version; body: id, confirm=1; target=new|existing (default new); for new: mode=from_date|rewrite, valid_from_date, rewrite_confirm; for existing: version_id',
                'body' => ['id', 'confirm', 'target', 'version_id', 'mode', 'valid_from_date', 'rewrite_confirm'],
            ]],
            ['POST', '/agent/audio_dicts/script/restore', 'audio_dicts.agent.script_restore', [self::class, 'scriptRestore'], [
                'description' => 'Restore working tree from version_id; body: id, version_id, confirm=1; publish=1 (default rewrite) or publish=0 for draft only',
                'body' => ['id', 'version_id', 'confirm', 'publish', 'mode'],
            ]],
            ['POST', '/agent/audio_dicts/script/open', 'audio_dicts.agent.script_open', [self::class, 'scriptOpen'], [
                'description' => 'Load a published version into the working tree; body: id, version_id, confirm=1',
                'body' => ['id', 'version_id', 'confirm'],
            ]],
            ['POST', '/agent/audio_dicts/script/valid-from', 'audio_dicts.agent.script_valid_from', [self::class, 'scriptValidFrom'], [
                'description' => 'Change VALID_FROM for a version; body: id, version_id, confirm=1, valid_from_date=YYYY-MM-DD (empty → epoch)',
                'body' => ['id', 'version_id', 'confirm', 'valid_from_date'],
            ]],
            ['GET', '/agent/audio_dicts/dicts', 'audio_dicts.agent.dicts_list', [self::class, 'dictsList'], [
                'description' => 'List dictionaries (q, include_disabled)',
                'query' => ['q', 'include_disabled'],
            ]],
            ['GET', '/agent/audio_dicts/dict', 'audio_dicts.agent.dict_get', [self::class, 'dictGet'], [
                'description' => 'One dictionary + key count; query id=',
                'query' => ['id'],
            ]],
            ['GET', '/agent/audio_dicts/keys', 'audio_dicts.agent.keys_list', [self::class, 'keysList'], [
                'description' => 'Keys for a dictionary; query dict=, q=, limit=',
                'query' => ['dict', 'q', 'limit', 'offset'],
            ]],
            ['GET', '/agent/audio_dicts/key', 'audio_dicts.agent.key_get', [self::class, 'keyGet'], [
                'description' => 'One key by id= or exact name=',
                'query' => ['id', 'name'],
            ]],
            ['GET', '/agent/audio_dicts/keys/check-overlap', 'audio_dicts.agent.keys_check_overlap', [self::class, 'keysCheckOverlap'], [
                'description' => 'Overlap preview; query name=, optional exclude_id=',
                'query' => ['name', 'exclude_id'],
            ]],
            ['POST', '/agent/audio_dicts/key', 'audio_dicts.agent.key_save', [self::class, 'keySave'], [
                'description' => 'Create/update key; body confirm=1, name, dict (or id_dictonary); id= update; force=1 for hard overlaps',
                'body' => ['confirm', 'id', 'name', 'dict', 'id_dictonary', 'disabled', 'id_looklike', 'force'],
            ]],
            ['POST', '/agent/audio_dicts/key/delete', 'audio_dicts.agent.key_delete', [self::class, 'keyDelete'], [
                'description' => 'Delete key; body id, confirm=1',
                'body' => ['id', 'confirm'],
            ]],
        ];

        foreach ($ops as [$method, $path, $opId, $handler, $meta]) {
            AgentOps::registerModuleOp($method, $path, $opId, $handler, $meta);
        }

        $routes = [
            '/agent/audio_dicts/scripts' => ['GET'],
            '/agent/audio_dicts/script' => ['GET', 'POST'],
            '/agent/audio_dicts/script/part' => ['POST'],
            '/agent/audio_dicts/script/part/delete' => ['POST'],
            '/agent/audio_dicts/script/versions' => ['GET'],
            '/agent/audio_dicts/script/publish' => ['POST'],
            '/agent/audio_dicts/script/restore' => ['POST'],
            '/agent/audio_dicts/script/open' => ['POST'],
            '/agent/audio_dicts/script/valid-from' => ['POST'],
            '/agent/audio_dicts/dicts' => ['GET'],
            '/agent/audio_dicts/dict' => ['GET'],
            '/agent/audio_dicts/keys' => ['GET'],
            '/agent/audio_dicts/key' => ['GET', 'POST'],
            '/agent/audio_dicts/keys/check-overlap' => ['GET'],
            '/agent/audio_dicts/key/delete' => ['POST'],
        ];
        foreach ($routes as $path => $methods) {
            ModuleManager::registerRoute($path, [
                'module' => 'audio_dicts',
                'public' => true,
                'csrf' => false,
                'methods' => $methods,
                'handler' => static function (): void {
                    require_once base_path('app/agent_http.php');
                },
            ]);
        }
    }

    /** @return array<string,mixed> */
    public static function scriptsList(): array
    {
        $in = AgentOps::requestInput();
        $includeDisabled = !empty($in['include_disabled'])
            && !in_array(strtolower((string)$in['include_disabled']), ['0', 'false', 'no'], true);
        $result = RecordsScriptsRepository::listRoots([
            'q' => trim((string)($in['q'] ?? '')),
            'limit' => 200,
            'offset' => 0,
        ]);
        $items = $result['items'] ?? [];
        if (!$includeDisabled) {
            $items = array_values(array_filter(
                $items,
                static fn (array $r): bool => (int)($r['disabled'] ?? 0) < 1
            ));
        }
        // Drop heavy nested parts summary from list (use script_get for full tree).
        foreach ($items as &$row) {
            unset($row['parts']);
        }
        unset($row);
        return [
            'ok' => true,
            'total' => count($items),
            'items' => $items,
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function scriptGet(): array
    {
        $in = AgentOps::requestInput();
        $id = (int)($in['id'] ?? 0);
        if ($id < 1) {
            return ['ok' => false, 'error' => 'id required', 'http' => 400];
        }
        $tree = RecordsScriptsRepository::findWithParts($id);
        if ($tree === null) {
            return ['ok' => false, 'error' => 'not_found', 'http' => 404];
        }
        $parts = $tree['parts'];
        $versioning = null;
        if (class_exists('ScriptVersionsRepository', false) && ScriptVersionsRepository::tableReady()) {
            ScriptVersionsRepository::ensureBackfilled($id);
            $cur = ScriptVersionsRepository::current($id);
            $versioning = [
                'dirty' => ScriptVersionsRepository::isDirty($id),
                'current' => $cur === null ? null : [
                    'id' => (int)$cur['id'],
                    'version' => (int)$cur['version'],
                    'valid_from' => (int)$cur['valid_from'],
                    'status' => (string)$cur['status'],
                ],
                'versions' => ScriptVersionsRepository::listForScript($id),
            ];
        }
        return [
            'ok' => true,
            'root' => $tree['root'],
            'parts' => $parts,
            'parts_count' => count($parts),
            'fingerprint' => substr(sha1(json_encode($parts) ?: ''), 0, 12),
            'versioning' => $versioning,
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function scriptVersions(): array
    {
        $in = AgentOps::requestInput();
        $id = (int)($in['id'] ?? 0);
        if ($id < 1) {
            return ['ok' => false, 'error' => 'id required', 'http' => 400];
        }
        if (!class_exists('ScriptVersionsRepository', false) || !ScriptVersionsRepository::tableReady()) {
            return ['ok' => false, 'error' => 'versioning_not_ready', 'http' => 503];
        }
        if (RecordsScriptsRepository::findWithParts($id) === null) {
            return ['ok' => false, 'error' => 'not_found', 'http' => 404];
        }
        ScriptVersionsRepository::ensureBackfilled($id);
        $cur = ScriptVersionsRepository::current($id);
        return [
            'ok' => true,
            'id' => $id,
            'dirty' => ScriptVersionsRepository::isDirty($id),
            'current' => $cur === null ? null : [
                'id' => (int)$cur['id'],
                'version' => (int)$cur['version'],
                'valid_from' => (int)$cur['valid_from'],
                'status' => (string)$cur['status'],
            ],
            'versions' => ScriptVersionsRepository::listForScript($id),
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function scriptPublish(): array
    {
        $in = AgentOps::requestInput();
        if (!self::confirmed($in)) {
            return ['ok' => false, 'error' => 'confirm=1 required', 'http' => 400];
        }
        $id = (int)($in['id'] ?? 0);
        if ($id < 1) {
            return ['ok' => false, 'error' => 'id required', 'http' => 400];
        }
        if (!class_exists('ScriptVersionsRepository', false) || !ScriptVersionsRepository::tableReady()) {
            return ['ok' => false, 'error' => 'versioning_not_ready', 'http' => 503];
        }
        $target = strtolower(trim((string)($in['target'] ?? 'new')));
        if ($target === 'existing') {
            $versionId = (int)($in['version_id'] ?? 0);
            if ($versionId < 1) {
                return ['ok' => false, 'error' => 'version_id required for target=existing', 'http' => 400];
            }
            try {
                $result = ScriptVersionsRepository::updateContent($id, $versionId);
                if (!empty($result['unchanged'])) {
                    return [
                        'ok' => false,
                        'error' => t('audio_dicts.scripts.versions.err.no_changes'),
                        'http' => 400,
                    ];
                }
                Database::pdo()->prepare(
                    'UPDATE base_records_scripts SET ID_VERSION_CURRENT = ? WHERE ID = ? AND PID = 0'
                )->execute([$versionId, $id]);
                ScriptVersionsRepository::clearRequestCache();
            } catch (Throwable $e) {
                return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
            }
            return [
                'ok' => true,
                'message' => 'saved_into',
                'target' => 'existing',
                'saved' => $result,
                'dirty' => ScriptVersionsRepository::isDirty($id),
                'http' => 200,
            ];
        }
        $mode = trim((string)($in['mode'] ?? ScriptVersionsRepository::MODE_FROM_DATE));
        if ($mode === ScriptVersionsRepository::MODE_REWRITE) {
            $ack = $in['rewrite_confirm'] ?? null;
            if (!in_array(strtolower(trim((string)$ack)), ['1', 'true', 'yes', 'on'], true)) {
                return ['ok' => false, 'error' => 'rewrite_confirm=1 required for mode=rewrite', 'http' => 400];
            }
        }
        try {
            $result = ScriptVersionsRepository::publish($id, [
                'mode' => $mode,
                'valid_from_date' => trim((string)($in['valid_from_date'] ?? '')),
            ]);
            if (!empty($result['unchanged'])) {
                return [
                    'ok' => false,
                    'error' => t('audio_dicts.scripts.versions.err.no_changes'),
                    'http' => 400,
                ];
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }
        return [
            'ok' => true,
            'message' => 'published',
            'target' => 'new',
            'published' => $result,
            'dirty' => ScriptVersionsRepository::isDirty($id),
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function scriptOpen(): array
    {
        $in = AgentOps::requestInput();
        if (!self::confirmed($in)) {
            return ['ok' => false, 'error' => 'confirm=1 required', 'http' => 400];
        }
        $id = (int)($in['id'] ?? 0);
        $versionId = (int)($in['version_id'] ?? 0);
        if ($id < 1 || $versionId < 1) {
            return ['ok' => false, 'error' => 'id and version_id required', 'http' => 400];
        }
        if (!class_exists('ScriptVersionsRepository', false) || !ScriptVersionsRepository::tableReady()) {
            return ['ok' => false, 'error' => 'versioning_not_ready', 'http' => 503];
        }
        try {
            $opened = ScriptVersionsRepository::openForEdit($id, $versionId);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }
        $fresh = RecordsScriptsRepository::findWithParts($id);
        return [
            'ok' => true,
            'message' => 'opened',
            'opened' => $opened,
            'root' => $fresh['root'] ?? null,
            'parts_count' => count($fresh['parts'] ?? []),
            'dirty' => ScriptVersionsRepository::isDirtyAgainst($id, $versionId),
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function scriptValidFrom(): array
    {
        $in = AgentOps::requestInput();
        if (!self::confirmed($in)) {
            return ['ok' => false, 'error' => 'confirm=1 required', 'http' => 400];
        }
        $id = (int)($in['id'] ?? 0);
        $versionId = (int)($in['version_id'] ?? 0);
        if ($id < 1 || $versionId < 1) {
            return ['ok' => false, 'error' => 'id and version_id required', 'http' => 400];
        }
        if (!class_exists('ScriptVersionsRepository', false) || !ScriptVersionsRepository::tableReady()) {
            return ['ok' => false, 'error' => 'versioning_not_ready', 'http' => 503];
        }
        $date = trim((string)($in['valid_from_date'] ?? ''));
        $validFrom = 0;
        if ($date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $tz = date_default_timezone_get() ?: 'UTC';
            $dt = DateTimeImmutable::createFromFormat(
                'Y-m-d H:i:s',
                $date . ' 00:00:00',
                new DateTimeZone($tz)
            );
            if ($dt instanceof DateTimeImmutable) {
                $validFrom = $dt->getTimestamp();
            }
        }
        try {
            $result = ScriptVersionsRepository::updateValidFrom($id, $versionId, $validFrom);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }
        return [
            'ok' => true,
            'message' => 'valid_from_saved',
            'valid_from' => $result,
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function scriptRestore(): array
    {
        $in = AgentOps::requestInput();
        if (!self::confirmed($in)) {
            return ['ok' => false, 'error' => 'confirm=1 required', 'http' => 400];
        }
        $id = (int)($in['id'] ?? 0);
        $versionId = (int)($in['version_id'] ?? 0);
        if ($id < 1 || $versionId < 1) {
            return ['ok' => false, 'error' => 'id and version_id required', 'http' => 400];
        }
        if (!class_exists('ScriptVersionsRepository', false) || !ScriptVersionsRepository::tableReady()) {
            return ['ok' => false, 'error' => 'versioning_not_ready', 'http' => 503];
        }
        $publish = !isset($in['publish'])
            || !in_array(strtolower(trim((string)$in['publish'])), ['0', 'false', 'no'], true);
        try {
            $result = ScriptVersionsRepository::restore($id, $versionId, [
                'publish' => $publish,
                'mode' => (string)($in['mode'] ?? ScriptVersionsRepository::MODE_REWRITE),
            ]);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }
        $fresh = RecordsScriptsRepository::findWithParts($id);
        return [
            'ok' => true,
            'message' => $publish ? 'restored_published' : 'restored_draft',
            'restored' => $result,
            'root' => $fresh['root'] ?? null,
            'parts_count' => count($fresh['parts'] ?? []),
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function scriptSave(): array
    {
        $in = AgentOps::requestInput();
        if (!self::confirmed($in)) {
            return ['ok' => false, 'error' => 'confirm=1 required for script save', 'http' => 400];
        }
        $id = (int)($in['id'] ?? 0);
        if ($id < 1) {
            return ['ok' => false, 'error' => 'id required', 'http' => 400];
        }
        $tree = RecordsScriptsRepository::findWithParts($id);
        if ($tree === null) {
            return ['ok' => false, 'error' => 'not_found', 'http' => 404];
        }
        $metaIn = is_array($in['meta'] ?? null) ? $in['meta'] : [];
        $meta = array_merge([
            'name' => (string)$tree['root']['name'],
            'disabled' => (int)$tree['root']['disabled'],
            'num' => (int)$tree['root']['num'],
            'id_position' => (string)$tree['root']['id_position'],
            'rating_enabled' => (int)($tree['root']['rating_enabled'] ?? 0),
            'is_hidden' => (int)($tree['root']['is_hidden'] ?? 0),
            'legacy_type_id' => (int)($tree['root']['legacy_type_id'] ?? 0),
            'day_bonus' => (int)($tree['root']['day_bonus'] ?? 0),
            'day_bonus_sum' => (int)($tree['root']['day_bonus_sum'] ?? 0),
            'day_gates' => $tree['root']['day_gates'] ?? [],
            'proc_ratio_min' => (int)($tree['root']['proc_ratio_min'] ?? 0),
        ], $metaIn);

        $parts = is_array($in['parts'] ?? null) ? $in['parts'] : null;
        if ($parts === null) {
            $parts = $tree['parts'];
        }
        try {
            RecordsScriptsRepository::update($id, $meta, $parts);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }
        $fresh = RecordsScriptsRepository::findWithParts($id);
        return [
            'ok' => true,
            'message' => 'script_saved',
            'root' => $fresh['root'] ?? null,
            'parts_count' => count($fresh['parts'] ?? []),
            'fingerprint' => substr(sha1(json_encode($fresh['parts'] ?? []) ?: ''), 0, 12),
            'dirty' => class_exists('ScriptVersionsRepository', false)
                && ScriptVersionsRepository::tableReady()
                && ScriptVersionsRepository::isDirty($id),
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function scriptPartSave(): array
    {
        $in = AgentOps::requestInput();
        if (!self::confirmed($in)) {
            return ['ok' => false, 'error' => 'confirm=1 required', 'http' => 400];
        }
        $scriptId = (int)($in['script_id'] ?? 0);
        $part = is_array($in['part'] ?? null) ? $in['part'] : [];
        if ($scriptId < 1 || $part === []) {
            return ['ok' => false, 'error' => 'script_id and part{} required', 'http' => 400];
        }
        try {
            $saved = RecordsScriptsRepository::savePart($scriptId, $part);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }
        $fresh = RecordsScriptsRepository::findWithParts($scriptId);
        return [
            'ok' => true,
            'message' => 'part_saved',
            'part' => $saved,
            'fingerprint' => substr(sha1(json_encode($fresh['parts'] ?? []) ?: ''), 0, 12),
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function scriptPartDelete(): array
    {
        $in = AgentOps::requestInput();
        if (!self::confirmed($in)) {
            return ['ok' => false, 'error' => 'confirm=1 required', 'http' => 400];
        }
        $scriptId = (int)($in['script_id'] ?? 0);
        $partId = (int)($in['part_id'] ?? 0);
        if ($scriptId < 1 || $partId < 1) {
            return ['ok' => false, 'error' => 'script_id and part_id required', 'http' => 400];
        }
        try {
            RecordsScriptsRepository::deletePart($scriptId, $partId);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }
        $fresh = RecordsScriptsRepository::findWithParts($scriptId);
        return [
            'ok' => true,
            'message' => 'part_deleted',
            'parts_count' => count($fresh['parts'] ?? []),
            'fingerprint' => substr(sha1(json_encode($fresh['parts'] ?? []) ?: ''), 0, 12),
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function dictsList(): array
    {
        $in = AgentOps::requestInput();
        $includeDisabled = !empty($in['include_disabled']);
        $result = RecordsDictsRepository::list([
            'q' => trim((string)($in['q'] ?? '')),
            'limit' => 200,
            'offset' => 0,
        ]);
        $items = $result['items'] ?? [];
        if (!$includeDisabled) {
            $items = array_values(array_filter(
                $items,
                static fn (array $r): bool => (int)($r['disabled'] ?? 0) < 1
            ));
        }
        return [
            'ok' => true,
            'total' => count($items),
            'items' => $items,
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function dictGet(): array
    {
        $in = AgentOps::requestInput();
        $id = (int)($in['id'] ?? 0);
        if ($id < 1) {
            return ['ok' => false, 'error' => 'id required', 'http' => 400];
        }
        $row = RecordsDictsRepository::find($id);
        if ($row === null) {
            return ['ok' => false, 'error' => 'not_found', 'http' => 404];
        }
        $keys = RecordsKeysRepository::list(['dict' => $id, 'limit' => 0]);
        return [
            'ok' => true,
            'dict' => $row,
            'keys_total' => (int)($keys['total'] ?? 0),
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function keysList(): array
    {
        $in = AgentOps::requestInput();
        $dict = (int)($in['dict'] ?? 0);
        if ($dict < 1) {
            return ['ok' => false, 'error' => 'dict= required', 'http' => 400];
        }
        $limit = max(1, min(500, (int)($in['limit'] ?? 100)));
        $offset = max(0, (int)($in['offset'] ?? 0));
        $result = RecordsKeysRepository::list([
            'dict' => $dict,
            'q' => trim((string)($in['q'] ?? '')),
            'limit' => $limit,
            'offset' => $offset,
            'order' => 'k.NAME ASC',
        ]);
        return [
            'ok' => true,
            'dict' => $dict,
            'total' => (int)($result['total'] ?? 0),
            'items' => $result['items'] ?? [],
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function keyGet(): array
    {
        $in = AgentOps::requestInput();
        $id = (int)($in['id'] ?? 0);
        $name = trim((string)($in['name'] ?? ''));
        $row = null;
        if ($id > 0) {
            $row = RecordsKeysRepository::find($id);
        } elseif ($name !== '') {
            $row = RecordsKeysRepository::findByName($name);
        } else {
            return ['ok' => false, 'error' => 'id= or name= required', 'http' => 400];
        }
        if ($row === null) {
            return ['ok' => false, 'error' => 'not_found', 'http' => 404];
        }
        return ['ok' => true, 'key' => $row, 'http' => 200];
    }

    /** @return array<string,mixed> */
    public static function keysCheckOverlap(): array
    {
        $in = AgentOps::requestInput();
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') {
            return ['ok' => false, 'error' => 'name= required', 'http' => 400];
        }
        $exclude = (int)($in['exclude_id'] ?? 0);
        $dictId = (int)($in['dict'] ?? $in['id_dictonary'] ?? 0);
        $hits = RecordsKeysRepository::findOverlaps($name, $exclude, 40);
        $stem = [];
        if ($dictId > 0 && class_exists('KeyStemConflict', false)) {
            $stem = KeyStemConflict::find($name, $dictId, $exclude, 40);
        }
        $soft = RecordsKeysRepository::isSoftContainsOnly($hits) && $stem === [];
        $hasExact = false;
        foreach ($hits as $ov) {
            if ((string)($ov['relation'] ?? '') === 'exact') {
                $hasExact = true;
                break;
            }
        }
        return [
            'ok' => true,
            'name' => $name,
            'normalized' => RecordsKeysRepository::normalizeName($name),
            'overlaps' => $hits,
            'stem_conflicts' => $stem,
            'has_exact' => $hasExact,
            'soft_contains_only' => $soft,
            'force_needed' => ($hits !== [] && !$soft && !$hasExact) || $stem !== [],
            'http' => 200,
        ];
    }

    /**
     * Create or update a key with the same overlap rules as the UI form.
     *
     * @return array<string,mixed>
     */
    public static function keySave(): array
    {
        $in = AgentOps::requestInput();
        if (!self::confirmed($in)) {
            return ['ok' => false, 'error' => 'confirm=1 required', 'http' => 400];
        }
        $id = (int)($in['id'] ?? 0);
        $isNew = $id < 1;
        $existing = $isNew ? null : RecordsKeysRepository::find($id);
        if (!$isNew && $existing === null) {
            return ['ok' => false, 'error' => 'not_found', 'http' => 404];
        }
        // Replacement fields are applied only when present in the call (absent = keep link).
        $replaceIn = [];
        foreach (['replace_text', 'id_replace'] as $rk) {
            if (array_key_exists($rk, $in)) {
                $replaceIn[$rk] = $in[$rk];
            }
        }
        try {
            $data = RecordsKeysRepository::dataFromPost(array_merge([
                'name' => $in['name'] ?? ($existing['name'] ?? ''),
                'disabled' => $in['disabled'] ?? ($existing['disabled'] ?? 0),
                'id_dictonary' => $in['dict'] ?? $in['id_dictonary']
                    ?? ($existing['id_dictonary'] ?? 0),
                'id_looklike' => $in['id_looklike'] ?? ($existing['id_looklike'] ?? 0),
            ], $replaceIn));
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }
        if ((int)$data['id_dictonary'] < 1) {
            return ['ok' => false, 'error' => 'dict (id_dictonary) required', 'http' => 400];
        }
        if (RecordsDictsRepository::find((int)$data['id_dictonary']) === null) {
            return ['ok' => false, 'error' => 'dict_not_found', 'http' => 404];
        }

        $force = !empty($in['force'])
            && !in_array(strtolower((string)$in['force']), ['0', 'false', 'no'], true);
        $excludeKey = $isNew ? 0 : $id;
        $overlaps = RecordsKeysRepository::findOverlaps(
            (string)$data['name'],
            $excludeKey,
            40
        );
        $stem = [];
        if (class_exists('KeyStemConflict', false)) {
            $stem = KeyStemConflict::find(
                (string)$data['name'],
                (int)$data['id_dictonary'],
                $excludeKey,
                40
            );
        }
        $hasExact = false;
        foreach ($overlaps as $ov) {
            if ((string)($ov['relation'] ?? '') === 'exact') {
                $hasExact = true;
                break;
            }
        }
        if ($hasExact) {
            return [
                'ok' => false,
                'error' => 'exact_duplicate',
                'overlaps' => $overlaps,
                'stem_conflicts' => $stem,
                'http' => 409,
            ];
        }
        $softOnly = RecordsKeysRepository::isSoftContainsOnly($overlaps) && $stem === [];
        $hard = ($overlaps !== [] && !RecordsKeysRepository::isSoftContainsOnly($overlaps))
            || $stem !== [];
        if ($hard && !$force) {
            $lookSrc = $stem[0] ?? $overlaps[0] ?? null;
            if ((int)$data['id_looklike'] < 1 && is_array($lookSrc)) {
                $data['id_looklike'] = (int)($lookSrc['id'] ?? 0);
            }
            return [
                'ok' => false,
                'error' => $stem !== [] ? 'stem_conflict_force_required' : 'overlap_force_required',
                'force_needed' => true,
                'overlaps' => $overlaps,
                'stem_conflicts' => $stem,
                'hint' => $stem !== []
                    ? 'Retry with force=1 to consciously allow stem eating; or change the phrase'
                    : 'Retry with force=1 to create despite nesting; or pick a non-overlapping name',
                'http' => 409,
            ];
        }
        if (($overlaps !== [] || $stem !== []) && ($force || $softOnly) && (int)$data['id_looklike'] < 1) {
            $lookSrc = $overlaps[0] ?? $stem[0] ?? null;
            if (is_array($lookSrc)) {
                $data['id_looklike'] = (int)($lookSrc['id'] ?? 0);
            }
        }

        $onDependents = self::dependentsPolicy($in);
        try {
            if ($isNew) {
                $id = RecordsKeysRepository::create($data);
                // Some PDO/MySQL setups return 0 from lastInsertId — resolve by name.
                if ($id < 1) {
                    $byName = RecordsKeysRepository::findByName((string)$data['name']);
                    $id = (int)($byName['id'] ?? 0);
                }
            } else {
                RecordsKeysRepository::update($id, $data, $onDependents);
            }
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'error_code' => 'replace_invalid', 'http' => 409];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 500];
        }
        $row = $id > 0 ? RecordsKeysRepository::find($id) : RecordsKeysRepository::findByName((string)$data['name']);
        $id = (int)($row['id'] ?? $id);
        return [
            'ok' => true,
            'message' => $isNew ? 'key_created' : 'key_updated',
            'id' => $id,
            'key' => $row,
            'overlaps' => $overlaps,
            'stem_conflicts' => $stem,
            'forced' => $force && $hard,
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function keyDelete(): array
    {
        $in = AgentOps::requestInput();
        if (!self::confirmed($in)) {
            return ['ok' => false, 'error' => 'confirm=1 required', 'http' => 400];
        }
        $id = (int)($in['id'] ?? 0);
        if ($id < 1) {
            return ['ok' => false, 'error' => 'id required', 'http' => 400];
        }
        if (RecordsKeysRepository::find($id) === null) {
            return ['ok' => false, 'error' => 'not_found', 'http' => 404];
        }
        try {
            $n = RecordsKeysRepository::deleteByIds([$id], self::dependentsPolicy($in));
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'error_code' => 'has_variants', 'http' => 409];
        }
        return [
            'ok' => true,
            'message' => 'key_deleted',
            'deleted' => $n,
            'http' => 200,
        ];
    }

    /**
     * Policy for variants of a canonical key: cascade | detach | '' (ask; refused when variants exist).
     *
     * @param array<string,mixed> $in
     */
    private static function dependentsPolicy(array $in): string
    {
        $p = strtolower(trim((string)($in['on_dependents'] ?? '')));

        return in_array($p, ['cascade', 'detach'], true) ? $p : '';
    }

    /** @param array<string,mixed> $in */
    private static function confirmed(array $in): bool
    {
        $c = $in['confirm'] ?? null;
        if ($c === true || $c === 1 || $c === '1') {
            return true;
        }
        return is_string($c) && in_array(strtolower($c), ['1', 'true', 'yes'], true);
    }
}
