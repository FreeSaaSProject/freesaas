<?php
declare(strict_types=1);

/**
 * Same-origin module icons for the public configurator.
 *
 * An uninstalled module has no files on this instance. The widget used to point
 * the browser at GitHub raw URLs; those fail when GitHub is slow or blocked.
 * Missing files are fetched once, stored under var/cache/configurator-icons/,
 * and served from /configurator/icon/{id}/{file}.
 */
final class ConfiguratorIcons
{
    private const MAX_BYTES = 65536;
    private const MISS_TTL = 1200;
    private const STALE_TTL = 604800;
    private const FETCH_TIMEOUT = 8;

    /**
     * Local file if the module, a storefront icon pack, or the cache already has it.
     *
     * @return array{path:string,url:string}|null
     */
    public static function local(string $id, string $file): ?array
    {
        if (!self::validId($id) || !self::validFile($file)) {
            return null;
        }
        foreach (self::filesToTry($file) as $cand) {
            foreach (self::localCandidates($id, $cand) as $rel) {
                $abs = base_path($rel);
                if (is_file($abs)) {
                    return [
                        'path' => $abs,
                        'url' => '/' . $rel . '?v=' . (string)filemtime($abs),
                    ];
                }
            }
            $cached = self::cachePath($id, $cand);
            if (is_file($cached)) {
                return [
                    'path' => $cached,
                    'url' => self::publicUrl($id, $cand, (int)filemtime($cached)),
                ];
            }
        }

        return null;
    }

    /** Widget URL: a same-origin file, or the cache endpoint that fills on first request. */
    public static function widgetUrl(string $id, string $file): string
    {
        if (!self::validId($id)) {
            return '';
        }
        foreach (self::filesToTry($file) as $cand) {
            $hit = self::local($id, $cand);
            if ($hit !== null) {
                return $hit['url'];
            }
        }
        if (!self::validFile($file)) {
            $file = 'icon.svg';
        }

        return self::publicUrl($id, $file, 1);
    }

    public static function serve(string $id, string $file): void
    {
        $path = self::ensure($id, $file);
        if ($path === null || !is_file($path)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: public, max-age=60');
            echo 'not found';
            return;
        }
        $mtime = (int)filemtime($path);
        $head = (string)file_get_contents($path, false, null, 0, 16);
        $type = strncmp($head, "\x89PNG", 4) === 0 ? 'image/png' : 'image/svg+xml; charset=utf-8';
        header('Content-Type: ' . $type);
        header('X-Content-Type-Options: nosniff');
        header('Content-Security-Policy: default-src \'none\'; style-src \'unsafe-inline\'');
        header('Cache-Control: public, max-age=86400');
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
        header('Content-Length: ' . (string)filesize($path));
        readfile($path);
    }

    /**
     * Fetch missing icons. Cron calls this so the first visitor does not wait on GitHub.
     *
     * @return array{ok:bool,processed:int,fetched:int,failed:int,message:string}
     */
    public static function warm(int $limit = 30): array
    {
        $limit = max(1, min(80, $limit));
        $fetched = 0;
        $failed = 0;
        $processed = 0;
        if (!class_exists('ConfiguratorCatalog', false)) {
            return ['ok' => true, 'processed' => 0, 'fetched' => 0, 'failed' => 0, 'message' => 'catalog missing'];
        }
        $catalog = ConfiguratorCatalog::current();
        foreach ($catalog['modules'] as $id => $row) {
            if ($processed >= $limit) {
                break;
            }
            if (!is_array($row)) {
                continue;
            }
            $icon = is_array($row['icon'] ?? null) ? $row['icon'] : [];
            $url = (string)($icon['url'] ?? '');
            $file = 'icon.svg';
            if (preg_match('#/configurator/icon/[^/]+/([^/?]+)#', $url, $m) === 1) {
                $file = rawurldecode($m[1]);
            } elseif (!empty($icon['wordmark'])) {
                $file = 'mark.svg';
            }
            $ready = self::widgetUrl((string)$id, $file);
            if ($ready !== '' && strpos($ready, '/configurator/icon/') === false) {
                continue;
            }
            $processed++;
            if (self::ensure((string)$id, $file, true) !== null) {
                $fetched++;
            } else {
                $failed++;
            }
        }

        return [
            'ok' => true,
            'processed' => $processed,
            'fetched' => $fetched,
            'failed' => $failed,
            'message' => 'icons ' . $fetched . '/' . $processed,
        ];
    }

    public static function ensure(string $id, string $file, bool $refreshStale = false): ?string
    {
        if (!self::validId($id) || !self::validFile($file)) {
            return null;
        }
        $hit = self::local($id, $file);
        if ($hit !== null && !($refreshStale && self::isStale($id, $file) && self::isCachePath($hit['path']))) {
            return $hit['path'];
        }
        if ($hit === null && self::missFresh($id, $file)) {
            return null;
        }

        $dir = dirname(self::cachePath($id, $file));
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return $hit['path'] ?? null;
        }
        $lockPath = self::cachePath($id, $file) . '.lock';
        $lock = @fopen($lockPath, 'c');
        if ($lock === false) {
            return $hit['path'] ?? null;
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                return $hit['path'] ?? null;
            }
            $again = self::local($id, $file);
            if ($again !== null && !($refreshStale && self::isStale($id, $file) && self::isCachePath($again['path']))) {
                return $again['path'];
            }
            if ($again === null && self::missFresh($id, $file)) {
                return null;
            }
            $body = null;
            $stored = $file;
            foreach (self::filesToTry($file) as $cand) {
                $body = self::fetch($id, $cand);
                if ($body !== null) {
                    $stored = $cand;
                    break;
                }
            }
            if ($body === null) {
                @file_put_contents(self::missPath($id, $file), (string)time());
                return $again['path'] ?? null;
            }
            $tmp = self::cachePath($id, $stored) . '.tmp';
            if (@file_put_contents($tmp, $body) === false || !@rename($tmp, self::cachePath($id, $stored))) {
                @unlink($tmp);
                return $again['path'] ?? null;
            }
            @unlink(self::missPath($id, $file));

            return self::cachePath($id, $stored);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function fetch(string $id, string $file): ?string
    {
        if (!class_exists('SafeHttp', false)) {
            return null;
        }
        [$repo, $ref] = self::source();
        $path = 'modules/' . $id . '/assets/catalog/' . $file;
        $url = 'https://raw.githubusercontent.com/' . $repo . '/' . rawurlencode($ref) . '/'
            . implode('/', array_map('rawurlencode', explode('/', $path)));
        $res = SafeHttp::get($url, self::MAX_BYTES, self::FETCH_TIMEOUT, 2, [
            'Accept: image/svg+xml,text/plain,*/*',
            'User-Agent: FreeSaaS-ConfiguratorIcons/1.0',
        ]);
        if (empty($res['ok']) || (int)($res['http'] ?? 0) !== 200) {
            return null;
        }
        $body = (string)($res['body'] ?? '');

        return self::looksLikeImage($body) ? $body : null;
    }

    /** @return array{0:string,1:string} */
    private static function source(): array
    {
        $repo = 'FreeSaaSProject/freesaas';
        $ref = 'main';
        if (!class_exists('UpdateConfig', false)) {
            return [$repo, $ref];
        }
        try {
            foreach (UpdateConfig::sources() as $src) {
                if (($src['kind'] ?? '') !== 'core' || ($src['provider'] ?? '') !== 'github') {
                    continue;
                }
                $candidate = trim((string)($src['repo'] ?? ''));
                if (preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $candidate) !== 1) {
                    continue;
                }
                $repo = $candidate;
                $channel = trim((string)(($src['ref'] ?? '') !== '' ? $src['ref'] : ($src['channel'] ?? 'main')));
                if ($channel !== '' && preg_match('#^[A-Za-z0-9._/-]+$#', $channel) === 1 && strpos($channel, '..') === false) {
                    $ref = $channel;
                }
                break;
            }
        } catch (Throwable $e) {
            return [$repo, $ref];
        }

        return [$repo, $ref];
    }

    /** @return list<string> */
    private static function localCandidates(string $id, string $file): array
    {
        return [
            'modules/' . $id . '/assets/catalog/' . $file,
            'modules/freesaas_site/assets/module-icons/' . $id . '/' . $file,
        ];
    }

    private static function publicUrl(string $id, string $file, int $ver): string
    {
        return '/configurator/icon/' . rawurlencode($id) . '/' . rawurlencode($file) . '?v=' . $ver;
    }

    private static function cacheDir(): string
    {
        return base_path('var/cache/configurator-icons');
    }

    private static function cachePath(string $id, string $file): string
    {
        return self::cacheDir() . '/' . $id . '/' . $file;
    }

    private static function missPath(string $id, string $file): string
    {
        return self::cachePath($id, $file) . '.miss2';
    }

    private static function isCachePath(string $path): bool
    {
        $root = self::cacheDir();

        return strpos($path, $root . '/') === 0;
    }

    private static function isStale(string $id, string $file): bool
    {
        $path = self::cachePath($id, $file);
        if (!is_file($path)) {
            return false;
        }

        return (time() - (int)filemtime($path)) > self::STALE_TTL;
    }

    private static function missFresh(string $id, string $file): bool
    {
        $path = self::missPath($id, $file);
        if (!is_file($path)) {
            return false;
        }
        $at = (int)trim((string)@file_get_contents($path));

        return $at > 0 && (time() - $at) < self::MISS_TTL;
    }

    private static function validId(string $id): bool
    {
        return preg_match('/^[a-z][a-z0-9_]*$/', $id) === 1;
    }

    private static function validFile(string $file): bool
    {
        return preg_match('/^(icon|mark)\.(svg|png)$/', $file) === 1;
    }

    /** @return list<string> */
    private static function filesToTry(string $file): array
    {
        $out = [];
        if (self::validFile($file)) {
            $out[] = $file;
        }
        foreach (['mark.svg', 'icon.svg', 'mark.png', 'icon.png'] as $cand) {
            if (!in_array($cand, $out, true)) {
                $out[] = $cand;
            }
        }

        return $out;
    }

    private static function looksLikeImage(string $body): bool
    {
        $len = strlen($body);
        if ($len < 8 || $len > self::MAX_BYTES) {
            return false;
        }
        if (strncmp($body, "\x89PNG", 4) === 0) {
            return true;
        }
        if (stripos($body, '<svg') === false) {
            return false;
        }
        if (preg_match('/<script|javascript:|on[a-z]+\s*=/i', $body) === 1) {
            return false;
        }

        return true;
    }
}
