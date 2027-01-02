<?php
declare(strict_types=1);

/** Update engine: UpdateCatalog. */
final class UpdateCatalog
{
    /**
     * Fetch remote modules-catalog.json (or list modules/ + module.json fallback).
     * Cached in cfg/updates.state.json (TTL 1h unless $force).
     *
     * @return array{ok:bool,modules:list<array<string,mixed>>,ref:string,fetched_at:string,error?:string,http:int}
     */
    public static function fetchRemoteCatalog(bool $force = false): array
    {
        $core = UpdateConfig::coreSource();
        if ($core === null || trim((string)($core['repo'] ?? '')) === '') {
            return [
                'ok' => false,
                'error' => 'No update sources (configure /updates/settings)',
                'modules' => [],
                'ref' => '',
                'fetched_at' => '',
                'http' => 400,
            ];
        }
        $state = UpdateFs::readState();
        $cached = is_array($state['remote_catalog'] ?? null) ? $state['remote_catalog'] : null;
        if (!$force && is_array($cached)) {
            $fetchedAt = (string)($cached['fetched_at'] ?? '');
            $ts = $fetchedAt !== '' ? strtotime($fetchedAt) : false;
            if ($ts !== false && (time() - $ts) < 3600 && is_array($cached['modules'] ?? null)) {
                return [
                    'ok' => true,
                    'modules' => $cached['modules'],
                    'ref' => (string)($cached['ref'] ?? ''),
                    'fetched_at' => $fetchedAt,
                    'schema' => (int)($cached['schema'] ?? 1),
                    'http' => 200,
                ];
            }
        }

        try {
            $ref = UpdateGithub::resolveGitRef($core);
            $token = (string)($core['token'] ?? '');
            $repo = (string)$core['repo'];
            $modules = [];
            $remoteSchema = 0;
            try {
                $raw = UpdateGithub::githubFileContents($repo, 'modules-catalog.json', $ref, $token);
                $data = json_decode($raw, true);
                if (is_array($data)) {
                    $remoteSchema = (int)($data['schema'] ?? 1);
                    $rows = is_array($data['modules'] ?? null) ? $data['modules'] : [];
                    if ($remoteSchema >= 2) {
                        $rows = UpdateCatalog::mergeRemoteShards($repo, $ref, $token, $data, $rows);
                    }
                    foreach ($rows as $row) {
                        if (!is_array($row)) {
                            continue;
                        }
                        $norm = UpdateCatalog::normalizeCatalogRow($row);
                        if ($norm !== null) {
                            $modules[] = $norm;
                        }
                    }
                }
            } catch (Throwable $e) {
                // Fallback: list modules/ directory
                $modules = UpdateCatalog::catalogFromGithubListing($repo, $ref, $token);
            }
            if ($modules === []) {
                $modules = UpdateCatalog::catalogFromGithubListing($repo, $ref, $token);
            }

            $now = gmdate('c');
            $state['remote_catalog'] = [
                'fetched_at' => $now,
                'ref' => $ref,
                'schema' => $remoteSchema,
                'modules' => $modules,
            ];
            UpdateFs::writeState($state);
            return [
                'ok' => true,
                'modules' => $modules,
                'ref' => $ref,
                'fetched_at' => $now,
                'schema' => $remoteSchema,
                'http' => 200,
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'error' => $e->getMessage(),
                'modules' => is_array($cached['modules'] ?? null) ? $cached['modules'] : [],
                'ref' => (string)($cached['ref'] ?? ''),
                'fetched_at' => (string)($cached['fetched_at'] ?? ''),
                'schema' => (int)($cached['schema'] ?? 1),
                'http' => 400,
            ];
        }
    }

    /**
     * One available-to-install catalog row (includes dismissed when present in cache).
     *
     * @return array<string,mixed>|null
     */
    public static function findAvailableRow(string $id, bool $forceRefresh = false): ?array
    {
        $id = strtolower(trim($id));
        if ($id === '' || !preg_match('/^[a-z][a-z0-9_]*$/', $id)) {
            return null;
        }
        foreach (UpdateCatalog::availableToInstall($forceRefresh, true) as $row) {
            if ((string)($row['id'] ?? '') === $id) {
                return $row;
            }
        }
        return null;
    }

    /**
     * Modules present in remote catalog but not on local disk.
     * Hidden ("dismissed") modules are excluded unless $includeDismissed.
     *
     * @return list<array<string,mixed>>
     */
    public static function availableToInstall(bool $forceRefresh = false, bool $includeDismissed = false): array
    {
        $cat = UpdateCatalog::fetchRemoteCatalog($forceRefresh);
        if (empty($cat['ok']) && ($cat['modules'] ?? []) === []) {
            return [];
        }
        $private = array_fill_keys(UpdateConfig::privateModuleIds(), true);
        $dismissed = array_fill_keys(UpdateCatalog::dismissedIds(), true);
        $ref = (string)($cat['ref'] ?? '');
        $out = [];
        foreach ($cat['modules'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (string)($row['id'] ?? '');
            if ($id === '' || $id === 'core' || isset($private[$id])) {
                continue;
            }
            if (ModuleManager::get($id) !== null) {
                continue;
            }
            if (is_dir(base_path('modules/' . $id))) {
                continue;
            }
            $row['dismissed'] = isset($dismissed[$id]);
            if ($row['dismissed'] && !$includeDismissed) {
                continue;
            }
            $row['ref'] = $ref;
            $out[] = $row;
        }
        usort($out, static function (array $a, array $b): int {
            return strcmp((string)$a['id'], (string)$b['id']);
        });
        return $out;
    }

    /** @return list<array<string,mixed>> installable modules the admin chose to hide */
    public static function dismissedToInstall(): array
    {
        $out = [];
        foreach (UpdateCatalog::availableToInstall(false, true) as $row) {
            if (!empty($row['dismissed'])) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** @return list<string> */
    public static function dismissedIds(): array
    {
        $state = UpdateFs::readState();
        $ids = is_array($state['dismissed_available'] ?? null) ? $state['dismissed_available'] : [];
        $out = [];
        foreach ($ids as $id) {
            if (is_string($id) && preg_match('/^[a-z][a-z0-9_]*$/', $id)) {
                $out[$id] = true;
            }
        }
        return array_keys($out);
    }

    /** @return array{ok:bool,id:string,dismissed:list<string>,error?:string,http:int} */
    public static function dismissAvailable(string $id): array
    {
        return UpdateCatalog::setDismissed($id, true);
    }

    /** @return array{ok:bool,id:string,dismissed:list<string>,error?:string,http:int} */
    public static function restoreAvailable(string $id): array
    {
        return UpdateCatalog::setDismissed($id, false);
    }

    /**
     * Hide every currently visible "available to install" module in one write.
     *
     * @return array{ok:bool,dismissed:list<string>,count:int,http:int}
     */
    public static function dismissAllAvailable(): array
    {
        $ids = array_fill_keys(UpdateCatalog::dismissedIds(), true);
        $added = 0;
        foreach (UpdateCatalog::availableToInstall(false, false) as $row) {
            $id = strtolower(trim((string)($row['id'] ?? '')));
            if ($id === '' || $id === 'core' || !preg_match('/^[a-z][a-z0-9_]*$/', $id)) {
                continue;
            }
            if (!isset($ids[$id])) {
                $ids[$id] = true;
                $added++;
            }
        }
        $list = array_keys($ids);
        sort($list);
        $state = UpdateFs::readState();
        $state['dismissed_available'] = $list;
        UpdateFs::writeState($state);
        return ['ok' => true, 'dismissed' => $list, 'count' => $added, 'http' => 200];
    }

    /** @return array{ok:bool,id:string,dismissed:list<string>,error?:string,http:int} */
    private static function setDismissed(string $id, bool $dismissed): array
    {
        $id = strtolower(trim($id));
        if (!preg_match('/^[a-z][a-z0-9_]*$/', $id) || $id === 'core') {
            return ['ok' => false, 'id' => $id, 'dismissed' => [], 'error' => 'Bad module id', 'http' => 400];
        }
        $ids = array_fill_keys(UpdateCatalog::dismissedIds(), true);
        if ($dismissed) {
            $ids[$id] = true;
        } else {
            unset($ids[$id]);
        }
        $list = array_keys($ids);
        sort($list);
        $state = UpdateFs::readState();
        $state['dismissed_available'] = $list;
        UpdateFs::writeState($state);
        return ['ok' => true, 'id' => $id, 'dismissed' => $list, 'http' => 200];
    }

    /**
     * Download monorepo archive and overlay modules/<id>/ for a package not yet on disk.
     * Writes [modules] <id>=0 first so the new module stays disabled (absent key also means disabled).
     *
     * @return array{ok:bool,id:string,version?:string,files_copied?:int,error?:string,http:int}
     */
    public static function installModule(string $id): array
    {
        try {
            $id = UpdateVersions::normalizeTarget($id);
        } catch (Throwable $e) {
            return ['ok' => false, 'id' => $id, 'error' => $e->getMessage(), 'http' => 400];
        }
        if ($id === 'core') {
            return ['ok' => false, 'id' => $id, 'error' => 'Cannot install core via module install', 'http' => 400];
        }
        if (!UpdateCatalog::catalogReaderReady()) {
            return [
                'ok' => false,
                'id' => $id,
                'error' => 'Remote catalog is newer than this platform. Update core first.',
                'http' => 409,
            ];
        }
        if (ModuleManager::get($id) !== null || is_dir(base_path('modules/' . $id))) {
            return ['ok' => false, 'id' => $id, 'error' => 'Module already on disk: ' . $id, 'http' => 409];
        }

        // Prefer cached catalog (avoids Contents API 403 on shared hosting); refresh only if missing.
        $found = UpdateCatalog::findAvailableRow($id, false);
        if ($found === null) {
            $found = UpdateCatalog::findAvailableRow($id, true);
        }
        if ($found === null) {
            return [
                'ok' => false,
                'id' => $id,
                'error' => 'Module not in remote catalog: ' . $id,
                'http' => 404,
            ];
        }

        $core = UpdateConfig::coreSource();
        if ($core === null) {
            return ['ok' => false, 'id' => $id, 'error' => 'No update sources', 'http' => 400];
        }

        $pkg = [
            'id' => $id,
            'kind' => 'module',
            'module' => $id,
            'provider' => $core['provider'],
            'repo' => $core['repo'],
            'url' => '',
            'manifest_url' => '',
            'channel' => $core['channel'],
            'ref' => $core['ref'],
            'asset' => $core['asset'],
            'path_prefix' => '',
            'token_set' => $core['token_set'],
            'token' => $core['token'],
            'bundle' => 'monorepo',
            // Skip Contents API: version from catalog, zip from codeload.
            'catalog_install' => true,
        ];
        $provider = strtolower(trim((string)($core['provider'] ?? 'github')));
        if ($provider === 'github' || $provider === '') {
            try {
                $pkg['_remote'] = UpdateGithub::remoteMetaFromCatalog($core, $found);
            } catch (Throwable $e) {
                return ['ok' => false, 'id' => $id, 'error' => $e->getMessage(), 'http' => 400];
            }
        }

        $lock = UpdateFs::acquireLock();
        if ($lock === null) {
            return ['ok' => false, 'id' => $id, 'error' => 'Update already in progress (lock)', 'http' => 409];
        }
        try {
            Config::setModuleEnabled($id, false);
            $cache = [];
            $one = UpdateApply::applyOne($pkg, false, $cache);
            if (empty($one['ok'])) {
                return [
                    'ok' => false,
                    'id' => $id,
                    'error' => (string)($one['error'] ?? 'Install failed'),
                    'http' => 500,
                ];
            }
            ModuleManager::rediscover();
            ModuleCatalog::resetLocaleCache();
            try {
                ModuleManager::syncRegistry();
            } catch (Throwable $e) {
                // ignore
            }
            // Drop from cached remote catalog so UI refreshes immediately.
            $state = UpdateFs::readState();
            if (is_array($state['remote_catalog']['modules'] ?? null)) {
                $kept = [];
                foreach ($state['remote_catalog']['modules'] as $row) {
                    if (is_array($row) && (string)($row['id'] ?? '') !== $id) {
                        $kept[] = $row;
                    }
                }
                $state['remote_catalog']['modules'] = $kept;
                UpdateFs::writeState($state);
            }
            UpdateCatalog::restoreAvailable($id);
            return [
                'ok' => true,
                'id' => $id,
                'enabled' => false,
                'version' => (string)($one['version'] ?? $found['version'] ?? ''),
                'files_copied' => (int)($one['files_copied'] ?? 0),
                'http' => 200,
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'id' => $id, 'error' => $e->getMessage(), 'http' => 400];
        } finally {
            UpdateFs::releaseLock($lock);
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    public static function normalizeCatalogRow(array $row): ?array
    {
        $id = strtolower(trim((string)($row['id'] ?? '')));
        if ($id === '' || $id === 'core' || !preg_match('/^[a-z][a-z0-9_]*$/', $id)) {
            return null;
        }
        $cats = [];
        $catalog = is_array($row['catalog'] ?? null) ? $row['catalog'] : [];
        $catSrc = is_array($row['categories'] ?? null) ? $row['categories'] : ($catalog['categories'] ?? []);
        if (is_array($catSrc)) {
            foreach ($catSrc as $c) {
                if (is_string($c) && $c !== '') {
                    $cats[] = $c;
                }
            }
        }
        $tags = [];
        $tagSrc = is_array($row['tags'] ?? null) ? $row['tags'] : ($catalog['tags'] ?? []);
        if (is_array($tagSrc)) {
            foreach ($tagSrc as $tg) {
                if (is_string($tg) && $tg !== '') {
                    $tags[] = $tg;
                }
            }
        }
        $maturity = strtolower(trim((string)($row['maturity'] ?? $catalog['maturity'] ?? 'beta')));
        if (!in_array($maturity, ['alpha', 'beta', 'release'], true)) {
            $maturity = 'beta';
        }
        $bilocale = static function ($v): array {
            if (!is_array($v)) {
                return ['en' => '', 'ru' => ''];
            }
            return [
                'en' => trim((string)($v['en'] ?? '')),
                'ru' => trim((string)($v['ru'] ?? '')),
            ];
        };
        $out = [
            'id' => $id,
            'version' => (string)($row['version'] ?? '0.0.0'),
            'type' => (string)($row['type'] ?? 'product'),
            'name' => $bilocale($row['name'] ?? null),
            'description' => $bilocale($row['description'] ?? null),
            'summary' => $bilocale($row['summary'] ?? null),
            'requires' => is_array($row['requires'] ?? null) ? $row['requires'] : [],
            'optionalRequires' => is_array($row['optionalRequires'] ?? null) ? $row['optionalRequires'] : [],
            'categories' => array_values(array_unique($cats)),
            'tags' => array_values(array_unique($tags)),
            'maturity' => $maturity,
        ];
        if (is_array($row['icon'] ?? null)) {
            $out['icon'] = $row['icon'];
        }
        // Customer-facing offer of the module (read by the `configurator` module, if enabled).
        if (is_array($row['configurator'] ?? null)) {
            $out['configurator'] = $row['configurator'];
        }

        return $out;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function catalogFromGithubListing(string $repo, string $ref, string $token): array
    {
        $entries = UpdateCatalog::githubDirListing($repo, 'modules', $ref, $token);
        $out = [];
        $private = array_fill_keys(UpdateConfig::privateModuleIds(), true);
        foreach ($entries as $ent) {
            if (($ent['type'] ?? '') !== 'dir') {
                continue;
            }
            $id = (string)($ent['name'] ?? '');
            if ($id === '' || $id === 'core' || isset($private[$id]) || !preg_match('/^[a-z][a-z0-9_]*$/', $id)) {
                continue;
            }
            try {
                $raw = UpdateGithub::githubFileContents($repo, 'modules/' . $id . '/module.json', $ref, $token);
                $meta = json_decode($raw, true);
                if (!is_array($meta)) {
                    continue;
                }
                $meta['id'] = $id;
                $norm = UpdateCatalog::normalizeCatalogRow([
                    'id' => $id,
                    'version' => $meta['version'] ?? '0.0.0',
                    'type' => $meta['type'] ?? 'product',
                    'requires' => $meta['requires'] ?? [],
                    'optionalRequires' => $meta['optionalRequires'] ?? [],
                    'catalog' => $meta['catalog'] ?? [],
                    'name' => ['en' => $id, 'ru' => $id],
                    'description' => ['en' => '', 'ru' => ''],
                    'summary' => ['en' => '', 'ru' => ''],
                ]);
                if ($norm !== null) {
                    $out[] = $norm;
                }
            } catch (Throwable $e) {
                continue;
            }
        }
        return $out;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function githubDirListing(string $repo, string $path, string $ref, string $token): array
    {
        $api = 'https://api.github.com/repos/' . $repo . '/contents/' . implode('/', array_map('rawurlencode', explode('/', $path)))
            . '?ref=' . rawurlencode($ref);
        $data = json_decode(UpdateGithub::httpGet($api, $token), true);
        if (!is_array($data)) {
            throw new RuntimeException('Cannot list ' . $path . ' @ ' . $ref);
        }
        // Single file response is an object; directory is a list.
        if (isset($data['type'])) {
            return [];
        }
        $out = [];
        foreach ($data as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /**
     * Candidates: module.json update.repository without [module.id] ini (external later).
     *
     * @return list<array<string,mixed>>
     */
    public static function moduleHints(): array
    {
        $configured = array_fill_keys(UpdateConfig::privateModuleIds(), true);
        $hints = [];
        foreach (ModuleManager::all() as $id => $meta) {
            $id = (string)$id;
            if ($id === 'core' || isset($configured[$id]) || !is_array($meta)) {
                continue;
            }
            $upd = $meta['update'] ?? null;
            if (!is_array($upd)) {
                continue;
            }
            $repository = trim((string)($upd['repository'] ?? $upd['url'] ?? ''));
            if ($repository === '') {
                continue;
            }
            $hints[] = [
                'id' => $id,
                'kind' => 'module',
                'repository' => $repository,
                'repo' => UpdateVersions::repoFromUrl($repository),
                'channel' => trim((string)($upd['channel'] ?? 'main')) ?: 'main',
                'local_version' => UpdateVersions::localVersion($id),
                'configured' => false,
            ];
        }
        usort($hints, static function (array $a, array $b): int {
            return strcmp($a['id'], $b['id']);
        });
        return $hints;
    }

    public const READER_SCHEMA = 2;

    public static function readerSupports(int $remoteSchema): bool
    {
        return $remoteSchema <= self::READER_SCHEMA;
    }

    public static function catalogReaderReady(): bool
    {
        $state = UpdateFs::readState();
        $schema = (int)($state['remote_catalog']['schema'] ?? 1);
        return UpdateCatalog::readerSupports($schema);
    }

    /**
     * @param array<string,mixed> $data
     * @param list<mixed> $rows
     * @return list<array<string,mixed>>
     */
    public static function mergeRemoteShards(string $repo, string $ref, string $token, array $data, array $rows): array
    {
        $byId = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['id'])) {
                $byId[(string)$row['id']] = $row;
            }
        }
        $shards = [];
        if (is_array($data['shards'] ?? null)) {
            foreach ($data['shards'] as $rel) {
                if (is_string($rel) && $rel !== '') {
                    $shards[] = $rel;
                }
            }
        }
        if ($shards === []) {
            $seen = [];
            foreach ($byId as $id => $_) {
                $letter = strtolower(substr((string)$id, 0, 1));
                if ($letter !== '' && !isset($seen[$letter])) {
                    $seen[$letter] = true;
                    $shards[] = 'catalog/' . $letter . '.json';
                }
            }
        }
        foreach ($shards as $rel) {
            if (!preg_match('#^catalog/[a-z0-9]\.json$#', $rel)) {
                continue;
            }
            try {
                $raw = UpdateGithub::githubFileContents($repo, $rel, $ref, $token);
            } catch (Throwable $e) {
                continue;
            }
            $shard = json_decode($raw, true);
            $detailRows = is_array($shard) && is_array($shard['modules'] ?? null) ? $shard['modules'] : [];
            foreach ($detailRows as $detail) {
                if (!is_array($detail)) {
                    continue;
                }
                $id = (string)($detail['id'] ?? '');
                if ($id !== '' && isset($byId[$id])) {
                    $byId[$id] = array_merge($byId[$id], $detail);
                }
            }
        }
        return array_values($byId);
    }

    /**
     * Local disk catalog (schema 2 index + shards, or schema 1).
     *
     * @return list<array<string,mixed>>
     */
    public static function localCatalogRows(): array
    {
        $path = base_path('modules-catalog.json');
        if (!is_file($path)) {
            return [];
        }
        $data = json_decode((string)file_get_contents($path), true);
        if (!is_array($data)) {
            return [];
        }
        $rows = is_array($data['modules'] ?? null) ? $data['modules'] : [];
        $schema = (int)($data['schema'] ?? 1);
        if ($schema >= 2) {
            $byId = [];
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['id'])) {
                    $byId[(string)$row['id']] = $row;
                }
            }
            foreach (glob(base_path('catalog') . '/*.json') ?: [] as $file) {
                $shard = json_decode((string)file_get_contents($file), true);
                $details = is_array($shard) && is_array($shard['modules'] ?? null) ? $shard['modules'] : [];
                foreach ($details as $detail) {
                    if (!is_array($detail)) {
                        continue;
                    }
                    $id = (string)($detail['id'] ?? '');
                    if ($id !== '' && isset($byId[$id])) {
                        $byId[$id] = array_merge($byId[$id], $detail);
                    }
                }
            }
            $rows = array_values($byId);
        }
        return $rows;
    }

}
