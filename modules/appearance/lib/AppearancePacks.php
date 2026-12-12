<?php
declare(strict_types=1);

/**
 * Admin UI appearance packs (CSS/JS overlays on core tokens).
 * Built-in: modules/appearance/packs/<id>/
 * Uploaded: var/appearance/packs/<id>/
 */
final class AppearancePacks
{
    public const PREF_PACK = 'appearance.pack';
    public const PREF_OPT_IN = 'appearance.opt_in';

    public static function builtInRoot(): string
    {
        return base_path('modules/appearance/packs');
    }

    public static function uploadedRoot(): string
    {
        return base_path('var/appearance/packs');
    }

    public static function ensureUploadedRoot(): void
    {
        $dir = self::uploadedRoot();
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
    }

    /**
     * @return list<array{id:string,name:string,version:string,description:string,seasonal:bool,source:string,dir:string,assets:array{css:list<string>,js:list<string>},preview:?string}>
     */
    public static function listAll(): array
    {
        $byId = [];
        foreach (self::scanDir(self::builtInRoot(), 'builtin') as $pack) {
            $byId[$pack['id']] = $pack;
        }
        foreach (self::scanDir(self::uploadedRoot(), 'uploaded') as $pack) {
            $byId[$pack['id']] = $pack; // uploaded overrides builtin same id
        }
        $disabled = array_fill_keys(AppearanceConfig::disabledPacks(), true);
        $list = [];
        foreach ($byId as $pack) {
            if (isset($disabled[$pack['id']])) {
                continue;
            }
            $list[] = $pack;
        }
        usort($list, static function (array $a, array $b): int {
            return strcmp($a['id'], $b['id']);
        });
        return $list;
    }

    public static function get(string $id): ?array
    {
        $id = AppearanceConfig::safeId($id);
        if ($id === '' || AppearanceConfig::isDisabled($id)) {
            return null;
        }
        foreach (self::listAll() as $pack) {
            if ($pack['id'] === $id) {
                return $pack;
            }
        }
        return null;
    }

    /**
     * Resolve pack id for the current request (empty = stock core chrome).
     * Free choice: user pref → instance default_pack.
     */
    public static function resolvePackId(?int $userId = null): string
    {
        $default = AppearanceConfig::defaultPack();
        if ($default !== '' && self::get($default) === null) {
            $default = '';
        }
        $uid = $userId ?? (Auth::check() ? Auth::userId() : 0);
        if ($uid > 0 && class_exists('UserPrefsRepository', false)) {
            $raw = UserPrefsRepository::get($uid, self::PREF_PACK);
            if ($raw !== null && $raw !== '') {
                // Explicit stock choice.
                if ($raw === 'stock' || $raw === 'none' || $raw === 'off') {
                    return '';
                }
                $userPack = AppearanceConfig::safeId((string)$raw);
                if ($userPack !== '' && self::get($userPack) !== null) {
                    return $userPack;
                }
                if ($userPack === '' && ($raw === 'stock' || $raw === 'none')) {
                    return '';
                }
            }
        }
        return $default;
    }

    /**
     * @return array{pack:string,ny:string}
     */
    public static function resolve(?int $userId = null): array
    {
        return [
            'pack' => self::resolvePackId($userId),
            'ny' => '',
        ];
    }

    public static function canDelete(string $id): bool
    {
        $id = AppearanceConfig::safeId($id);
        if ($id === '') {
            return false;
        }
        $default = AppearanceConfig::defaultPack();
        if ($id === $default) {
            return false;
        }
        return self::get($id) !== null;
    }

    /**
     * HTML link/script tags for active packs (after core.css).
     */
    public static function assetTags(?int $userId = null): string
    {
        $html = '';
        $id = self::resolvePackId($userId);
        if ($id === '') {
            return $html;
        }
        $pack = self::get($id);
        if ($pack === null) {
            return $html;
        }
        foreach ($pack['assets']['css'] as $file) {
            $url = self::assetUrl($id, $file);
            if ($url === '') {
                continue;
            }
            $path = self::assetPath($id, $file);
            $v = $path !== '' ? (int)@filemtime($path) : 0;
            $html .= '<link rel="stylesheet" href="' . e($url . '?v=' . $v) . '" data-appearance-pack="' . e($id) . '">' . "\n";
        }
        foreach ($pack['assets']['js'] as $file) {
            $url = self::assetUrl($id, $file);
            if ($url === '') {
                continue;
            }
            $path = self::assetPath($id, $file);
            $v = $path !== '' ? (int)@filemtime($path) : 0;
            $html .= '<script src="' . e($url . '?v=' . $v) . '" defer></script>' . "\n";
        }
        return $html;
    }

    public static function assetPath(string $packId, string $file): string
    {
        $pack = self::get($packId);
        if ($pack === null) {
            return '';
        }
        $file = basename(str_replace('\\', '/', $file));
        if ($file === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $file)) {
            return '';
        }
        $path = rtrim((string)$pack['dir'], '/') . '/assets/' . $file;
        return is_file($path) ? $path : '';
    }

    public static function assetUrl(string $packId, string $file): string
    {
        $packId = AppearanceConfig::safeId($packId);
        $file = basename(str_replace('\\', '/', $file));
        if ($packId === '' || $file === '' || self::assetPath($packId, $file) === '') {
            return '';
        }
        return '/appearance/pack-asset/' . rawurlencode($packId) . '/' . rawurlencode($file);
    }

    /**
     * Install pack tree from an extracted directory that contains pack.json.
     *
     * @return array{ok:bool,id?:string,version?:string,error?:string}
     */
    public static function installFromDir(string $fromDir): array
    {
        $manifestPath = rtrim($fromDir, '/') . '/pack.json';
        if (!is_file($manifestPath)) {
            return ['ok' => false, 'error' => 'pack.json missing'];
        }
        $raw = json_decode((string)file_get_contents($manifestPath), true);
        if (!is_array($raw)) {
            return ['ok' => false, 'error' => 'Invalid pack.json'];
        }
        $id = AppearanceConfig::safeId((string)($raw['id'] ?? ''));
        if ($id === '') {
            return ['ok' => false, 'error' => 'Invalid pack id'];
        }
        $err = self::validatePackTree($fromDir, $raw);
        if ($err !== null) {
            return ['ok' => false, 'error' => $err];
        }
        self::ensureUploadedRoot();
        $dest = self::uploadedRoot() . '/' . $id;
        if (is_dir($dest)) {
            self::rmTree($dest);
        }
        self::copyTree($fromDir, $dest);
        $version = trim((string)($raw['version'] ?? '0.0.0'));
        return ['ok' => true, 'id' => $id, 'version' => $version];
    }

    public static function deleteUploaded(string $id): array
    {
        return self::deletePack($id);
    }

    /**
     * Delete any pack except the instance default: uploaded → remove files; built-in → soft-disable.
     *
     * @return array{ok:bool,id?:string,error?:string}
     */
    public static function deletePack(string $id): array
    {
        $id = AppearanceConfig::safeId($id);
        if ($id === '') {
            return ['ok' => false, 'error' => 'Invalid id'];
        }
        if (!self::canDelete($id)) {
            return ['ok' => false, 'error' => 'Cannot delete default pack'];
        }
        $pack = self::get($id);
        if ($pack === null) {
            return ['ok' => false, 'error' => 'Pack not found'];
        }
        if (($pack['source'] ?? '') === 'uploaded') {
            $dir = self::uploadedRoot() . '/' . $id;
            if (is_dir($dir)) {
                self::rmTree($dir);
            }
            return ['ok' => true, 'id' => $id];
        }
        if (!AppearanceConfig::disablePack($id)) {
            return ['ok' => false, 'error' => 'Cannot disable pack'];
        }
        return ['ok' => true, 'id' => $id];
    }

    /**
     * Catalog payload for the chrome picker (JSON-safe).
     *
     * @return list<array{id:string,name:string,active:bool}>
     */
    public static function pickerCatalog(?int $userId = null): array
    {
        $active = self::resolvePackId($userId);
        $out = [
            [
                'id' => '',
                'name' => t('appearance.pack.stock'),
                'active' => $active === '',
            ],
        ];
        foreach (self::listAll() as $p) {
            $out[] = [
                'id' => $p['id'],
                'name' => t($p['name']),
                'active' => $active === $p['id'],
            ];
        }
        return $out;
    }

    public static function packDirForExport(string $id): ?string
    {
        $pack = self::get($id);
        return $pack !== null ? (string)$pack['dir'] : null;
    }

    /**
     * @param array<string,mixed> $raw
     */
    private static function validatePackTree(string $dir, array $raw): ?string
    {
        $assets = $raw['assets'] ?? null;
        if (!is_array($assets)) {
            return 'pack.json assets required';
        }
        $css = $assets['css'] ?? [];
        $js = $assets['js'] ?? [];
        if (!is_array($css) || !is_array($js)) {
            return 'Invalid assets lists';
        }
        if ($css === [] && $js === []) {
            return 'Pack needs at least one css or js asset';
        }
        foreach (array_merge($css, $js) as $file) {
            $file = basename(str_replace('\\', '/', (string)$file));
            if ($file === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $file)) {
                return 'Unsafe asset name';
            }
            $path = rtrim($dir, '/') . '/assets/' . $file;
            if (!is_file($path)) {
                return 'Missing asset: ' . $file;
            }
            if (substr($file, -4) === '.css') {
                $cssErr = self::scanCssSafety((string)file_get_contents($path));
                if ($cssErr !== null) {
                    return $cssErr;
                }
            }
        }
        return null;
    }

    private static function scanCssSafety(string $css): ?string
    {
        if (preg_match('/@import\s+(?!.*url\(\s*[\'"]?#)/i', $css)) {
            // Allow only if no remote http(s)
        }
        if (preg_match('/@import\s+[^;]*https?:/i', $css)) {
            return 'Remote @import not allowed in pack CSS';
        }
        if (preg_match('/url\s*\(\s*[\'"]?\s*javascript:/i', $css)) {
            return 'javascript: urls not allowed in pack CSS';
        }
        if (preg_match('/url\s*\(\s*[\'"]?\s*https?:\/\//i', $css)) {
            return 'Remote url() not allowed in pack CSS';
        }
        return null;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private static function scanDir(string $root, string $source): array
    {
        $out = [];
        if (!is_dir($root)) {
            return $out;
        }
        foreach (scandir($root) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $dir = $root . '/' . $name;
            if (!is_dir($dir) || !is_file($dir . '/pack.json')) {
                continue;
            }
            $raw = json_decode((string)file_get_contents($dir . '/pack.json'), true);
            if (!is_array($raw)) {
                continue;
            }
            $id = AppearanceConfig::safeId((string)($raw['id'] ?? $name));
            if ($id === '' || $id !== $name) {
                // folder name must match id
                if ($id === '' || !is_dir($root . '/' . $id)) {
                    continue;
                }
            }
            $css = [];
            $js = [];
            $assets = is_array($raw['assets'] ?? null) ? $raw['assets'] : [];
            foreach (($assets['css'] ?? []) as $f) {
                $f = basename((string)$f);
                if ($f !== '') {
                    $css[] = $f;
                }
            }
            foreach (($assets['js'] ?? []) as $f) {
                $f = basename((string)$f);
                if ($f !== '') {
                    $js[] = $f;
                }
            }
            $preview = null;
            foreach (['preview.png', 'preview.jpg', 'preview.webp'] as $p) {
                if (is_file($dir . '/' . $p)) {
                    $preview = $p;
                    break;
                }
            }
            $out[] = [
                'id' => $id,
                'name' => (string)($raw['name'] ?? $id),
                'version' => (string)($raw['version'] ?? '0.0.0'),
                'description' => (string)($raw['description'] ?? ''),
                'seasonal' => !empty($raw['seasonal']),
                'source' => $source,
                'dir' => $dir,
                'assets' => ['css' => $css, 'js' => $js],
                'preview' => $preview,
            ];
        }
        return $out;
    }

    private static function copyTree(string $from, string $to): void
    {
        if (!is_dir($to) && !@mkdir($to, 0755, true) && !is_dir($to)) {
            throw new RuntimeException('Cannot create ' . $to);
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        /** @var SplFileInfo $file */
        foreach ($it as $file) {
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($from) + 1));
            if ($rel === '' || strpos($rel, '..') !== false) {
                continue;
            }
            $dest = $to . '/' . $rel;
            if ($file->isDir()) {
                if (!is_dir($dest) && !@mkdir($dest, 0755, true) && !is_dir($dest)) {
                    throw new RuntimeException('Cannot create ' . $dest);
                }
                continue;
            }
            $dir = dirname($dest);
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException('Cannot create ' . $dir);
            }
            if (!@copy($file->getPathname(), $dest)) {
                throw new RuntimeException('Cannot copy ' . $rel);
            }
        }
    }

    private static function rmTree(string $dir): void
    {
        if (!is_dir($dir)) {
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
