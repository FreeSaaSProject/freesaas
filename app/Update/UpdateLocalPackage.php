<?php
declare(strict_types=1);

/**
 * Local zip import/export for modules, storefront themes, and appearance packs.
 * Does not use GitHub update channels — overlays from an uploaded/local archive.
 */
final class UpdateLocalPackage
{
    public const MAX_BYTES = 52428800; // 50 MiB

    /**
     * Detect package kind from an extracted directory.
     *
     * @return array{kind:string,id:string,version:string,root:string}|null
     */
    public static function detect(string $stageDir): ?array
    {
        $root = UpdateOverlay::unwrapSingleTopDir($stageDir);
        if (is_file($root . '/module.json')) {
            $meta = self::readJson($root . '/module.json');
            $id = self::safeId((string)($meta['id'] ?? ''));
            if ($id === '') {
                return null;
            }
            return [
                'kind' => 'module',
                'id' => $id,
                'version' => (string)($meta['version'] ?? '0.0.0'),
                'root' => $root,
            ];
        }
        if (is_file($root . '/theme.json')) {
            $meta = self::readJson($root . '/theme.json');
            $id = self::safeId((string)($meta['id'] ?? ''));
            if ($id === '') {
                return null;
            }
            return [
                'kind' => 'theme',
                'id' => $id,
                'version' => (string)($meta['version'] ?? '0.0.0'),
                'root' => $root,
            ];
        }
        if (is_file($root . '/pack.json')) {
            $meta = self::readJson($root . '/pack.json');
            $id = self::safeId((string)($meta['id'] ?? ''));
            if ($id === '') {
                return null;
            }
            return [
                'kind' => 'appearance_pack',
                'id' => $id,
                'version' => (string)($meta['version'] ?? '0.0.0'),
                'root' => $root,
            ];
        }
        // Nested monorepo slice: modules/<id>/module.json
        if (is_dir($root . '/modules')) {
            foreach (scandir($root . '/modules') ?: [] as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $nested = $root . '/modules/' . $name;
                if (is_file($nested . '/module.json')) {
                    $meta = self::readJson($nested . '/module.json');
                    $id = self::safeId((string)($meta['id'] ?? $name));
                    if ($id === '') {
                        continue;
                    }
                    return [
                        'kind' => 'module',
                        'id' => $id,
                        'version' => (string)($meta['version'] ?? '0.0.0'),
                        'root' => $nested,
                    ];
                }
            }
        }
        if (is_dir($root . '/themes')) {
            foreach (scandir($root . '/themes') ?: [] as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $nested = $root . '/themes/' . $name;
                if (is_file($nested . '/theme.json')) {
                    $meta = self::readJson($nested . '/theme.json');
                    $id = self::safeId((string)($meta['id'] ?? $name));
                    if ($id === '') {
                        continue;
                    }
                    return [
                        'kind' => 'theme',
                        'id' => $id,
                        'version' => (string)($meta['version'] ?? '0.0.0'),
                        'root' => $nested,
                    ];
                }
            }
        }
        return null;
    }

    /**
     * @param array{kinds?:list<string>} $opts
     * @return array{ok:bool,kind?:string,id?:string,version?:string,files_copied?:int,error?:string,http:int}
     */
    public static function import(string $zipPath, array $opts = []): array
    {
        if (!is_file($zipPath)) {
            return ['ok' => false, 'error' => 'Zip not found', 'http' => 400];
        }
        $size = (int)filesize($zipPath);
        if ($size < 1 || $size > self::MAX_BYTES) {
            return ['ok' => false, 'error' => 'Zip size out of range', 'http' => 400];
        }

        $lock = UpdateFs::acquireLock();
        if ($lock === null) {
            return ['ok' => false, 'error' => 'Update already in progress (lock)', 'http' => 409];
        }

        $stage = UpdateFs::workDir() . '/local-import-' . bin2hex(random_bytes(4));
        try {
            UpdateOverlay::extractZip($zipPath, $stage);
            $detected = self::detect($stage);
            if ($detected === null) {
                return ['ok' => false, 'error' => 'Unrecognized package (need module.json, theme.json, or pack.json)', 'http' => 400];
            }
            $allowed = $opts['kinds'] ?? null;
            if (is_array($allowed) && $allowed !== [] && !in_array($detected['kind'], $allowed, true)) {
                return [
                    'ok' => false,
                    'error' => 'Package kind not allowed here: ' . $detected['kind'],
                    'http' => 400,
                ];
            }

            if ($detected['kind'] === 'appearance_pack') {
                if (!class_exists('AppearancePacks', false)) {
                    $lib = base_path('modules/appearance/lib/AppearancePacks.php');
                    $cfg = base_path('modules/appearance/lib/AppearanceConfig.php');
                    if (is_file($cfg)) {
                        require_once $cfg;
                    }
                    if (is_file($lib)) {
                        require_once $lib;
                    }
                }
                if (!class_exists('AppearancePacks', false)) {
                    return ['ok' => false, 'error' => 'appearance module files missing', 'http' => 400];
                }
                $r = AppearancePacks::installFromDir($detected['root']);
                if (empty($r['ok'])) {
                    return ['ok' => false, 'error' => (string)($r['error'] ?? 'Pack install failed'), 'http' => 400];
                }
                return [
                    'ok' => true,
                    'kind' => 'appearance_pack',
                    'id' => (string)$r['id'],
                    'version' => (string)($r['version'] ?? $detected['version']),
                    'files_copied' => 0,
                    'http' => 200,
                ];
            }

            $kind = $detected['kind'];
            $id = $detected['id'];
            if ($kind === 'module' && $id === 'core') {
                return ['ok' => false, 'error' => 'Cannot import core via local package', 'http' => 400];
            }
            if ($kind === 'module' && is_dir(base_path('modules/' . $id))) {
                // Allow overwrite of existing module tree (local package replace).
            }
            if ($kind === 'theme' && !preg_match('/^[a-z][a-z0-9_]*$/', $id)) {
                return ['ok' => false, 'error' => 'Invalid theme id', 'http' => 400];
            }

            if ($kind === 'module' && !is_dir(base_path('modules/' . $id))) {
                Config::setModuleEnabled($id, false);
            }

            $plan = UpdateOverlay::plan($detected['root'], $kind, $id, 'local', [
                'id' => $id,
                'kind' => $kind,
                'provider' => 'local',
            ]);
            $writePaths = UpdateOverlay::writePaths($plan);
            $snap = [];
            if ($writePaths !== [] && class_exists('UpdateRollback', false)) {
                $snap = UpdateRollback::snapshotBeforeOverlay($writePaths, 'local:' . $kind . ':' . $id);
            }
            $exec = UpdateOverlay::execute($plan, $kind . ':' . $id, $detected['version']);
            return [
                'ok' => true,
                'kind' => $kind,
                'id' => $id,
                'version' => $detected['version'],
                'files_copied' => (int)($exec['copied'] ?? 0),
                'snapshot' => $snap['id'] ?? ($snap['dir'] ?? ''),
                'conflicts' => $exec['conflicts'] ?? [],
                'http' => 200,
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        } finally {
            self::rmTree($stage);
            UpdateFs::releaseLock($lock);
        }
    }

    /**
     * @return array{ok:bool,path?:string,filename?:string,kind?:string,id?:string,error?:string,http:int}
     */
    public static function export(string $kind, string $id): array
    {
        $kind = strtolower(trim($kind));
        $id = self::safeId($id);
        if ($id === '') {
            return ['ok' => false, 'error' => 'Invalid id', 'http' => 400];
        }

        $src = null;
        $filename = '';
        if ($kind === 'module') {
            if ($id === 'core') {
                return ['ok' => false, 'error' => 'Export core via release artifacts', 'http' => 400];
            }
            $src = base_path('modules/' . $id);
            if (!is_dir($src) || !is_file($src . '/module.json')) {
                return ['ok' => false, 'error' => 'Module not found', 'http' => 404];
            }
            $ver = self::readJson($src . '/module.json')['version'] ?? '0.0.0';
            $filename = 'freesaas-module-' . $id . '-' . preg_replace('/[^A-Za-z0-9._-]+/', '_', (string)$ver) . '.zip';
        } elseif ($kind === 'theme') {
            $src = base_path('themes/' . $id);
            if (!is_dir($src) || !is_file($src . '/theme.json')) {
                return ['ok' => false, 'error' => 'Theme not found', 'http' => 404];
            }
            $ver = self::readJson($src . '/theme.json')['version'] ?? '0.0.0';
            $filename = 'freesaas-theme-' . $id . '-' . preg_replace('/[^A-Za-z0-9._-]+/', '_', (string)$ver) . '.zip';
        } elseif ($kind === 'appearance_pack') {
            $src = self::appearancePackDir($id);
            if ($src === null) {
                return ['ok' => false, 'error' => 'Pack not found', 'http' => 404];
            }
            $ver = '0.0.0';
            if (is_file($src . '/pack.json')) {
                $ver = (string)(self::readJson($src . '/pack.json')['version'] ?? '0.0.0');
            }
            $filename = 'freesaas-appearance-pack-' . $id . '-' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $ver) . '.zip';
        } else {
            return ['ok' => false, 'error' => 'Unknown kind (module|theme|appearance_pack)', 'http' => 400];
        }

        if (!class_exists('ZipArchive')) {
            return ['ok' => false, 'error' => 'PHP ZipArchive required', 'http' => 500];
        }

        UpdateFs::ensureDir(UpdateFs::workDir());
        $out = UpdateFs::workDir() . '/export-' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return ['ok' => false, 'error' => 'Cannot create zip', 'http' => 500];
        }
        try {
            $src = rtrim((string)$src, '/');
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)
            );
            /** @var SplFileInfo $file */
            foreach ($it as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                $full = $file->getPathname();
                $rel = str_replace('\\', '/', substr($full, strlen($src) + 1));
                if ($rel === '' || strpos($rel, '..') !== false) {
                    continue;
                }
                // Skip junk
                if (strpos($rel, '.git/') === 0 || substr($rel, -4) === '.DS_Store') {
                    continue;
                }
                $zip->addFile($full, $rel);
            }
        } finally {
            $zip->close();
        }

        return [
            'ok' => true,
            'path' => $out,
            'filename' => $filename,
            'kind' => $kind,
            'id' => $id,
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    private static function readJson(string $path): array
    {
        $raw = json_decode((string)@file_get_contents($path), true);
        return is_array($raw) ? $raw : [];
    }

    private static function safeId(string $id): string
    {
        $id = strtolower(trim($id));
        if ($id === '' || !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $id)) {
            return '';
        }
        return $id;
    }

    /** Resolve pack dir without requiring the appearance module to be enabled. */
    private static function appearancePackDir(string $id): ?string
    {
        if (class_exists('AppearancePacks', false)) {
            $dir = AppearancePacks::packDirForExport($id);
            if ($dir !== null && is_dir($dir)) {
                return $dir;
            }
        }
        $uploaded = base_path('var/appearance/packs/' . $id);
        if (is_dir($uploaded) && is_file($uploaded . '/pack.json')) {
            return $uploaded;
        }
        $builtin = base_path('modules/appearance/packs/' . $id);
        if (is_dir($builtin) && is_file($builtin . '/pack.json')) {
            return $builtin;
        }
        return null;
    }

    private static function rmTree(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        /** @var SplFileInfo $file */
        foreach ($it as $file) {
            if ($file->isDir()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }
        @rmdir($dir);
    }
}
