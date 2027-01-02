<?php
declare(strict_types=1);

/** Update engine: UpdateGithub. */
final class UpdateGithub
{
    public const USER_AGENT = 'FreeSaaS-UpdateEngine/1.0';

    /**
     * Resolve remote version + archive URL for a package.
     *
     * @param array<string,mixed> $pkg
     * @return array{version:string,url:string,sha256?:?string,artifact?:?string,ref?:string}
     */
    public static function resolveRemoteMeta(array $pkg): array
    {
        if (isset($pkg['_remote']) && is_array($pkg['_remote']) && !empty($pkg['_remote']['url'])) {
            /** @var array{version:string,url:string,sha256?:?string,artifact?:?string,ref?:string} */
            return $pkg['_remote'];
        }
        $provider = (string)($pkg['provider'] ?? 'github');
        if ($provider === 'http') {
            return UpdateGithub::resolveHttpMeta($pkg);
        }
        return UpdateGithub::resolveGithubMeta($pkg);
    }

    /**
     * @param array<string,mixed> $pkg
     * @return array{version:string,url:string,sha256?:?string,artifact?:?string,ref?:string}
     */
    public static function resolveHttpMeta(array $pkg): array
    {
        $manifestUrl = (string)($pkg['manifest_url'] ?: $pkg['url']);
        if ($manifestUrl === '') {
            throw new RuntimeException('http provider needs manifest_url');
        }
        $data = json_decode(UpdateGithub::httpGet($manifestUrl, (string)$pkg['token']), true);
        if (!is_array($data)) {
            throw new RuntimeException('Invalid HTTP manifest');
        }
        $version = trim((string)($data['version'] ?? ''));
        $url = trim((string)($data['url'] ?? $data['download_url'] ?? ''));
        if ($version === '' || $url === '') {
            throw new RuntimeException('HTTP manifest missing version/url');
        }
        // No commit pin to fall back on here: an unsigned artifact cannot be trusted.
        $sha = strtolower(trim((string)($data['sha256'] ?? '')));
        if (strlen($sha) !== 64 || !ctype_xdigit($sha)) {
            throw new RuntimeException('HTTP manifest missing sha256');
        }
        $out = ['version' => $version, 'url' => $url, 'sha256' => $sha, 'artifact' => (string)($data['artifact'] ?? basename($url))];
        return $out;
    }

    /**
     * @param array<string,mixed> $pkg
     * @return array{version:string,url:string,sha256?:?string,artifact?:?string,ref:string}
     */
    public static function resolveGithubMeta(array $pkg): array
    {
        $repo = (string)$pkg['repo'];
        if ($repo === '' || !preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo)) {
            throw new RuntimeException('github provider requires repo=owner/name');
        }
        $token = (string)$pkg['token'];
        $ref = UpdateGithub::resolveGitRef($pkg);
        $bundle = (string)($pkg['bundle'] ?? 'monorepo');
        $id = (string)$pkg['id'];
        $kind = (string)$pkg['kind'];
        $channel = strtolower((string)($pkg['channel'] ?? 'main'));
        $isRelease = $channel === 'stable' || $channel === 'latest' || (isset($channel[0]) && $channel[0] === 'v');

        // Floating ref (branch): pin the commit first and read the version from that same commit.
        // GitHub caches /contents and /commits independently; reading both by branch name could
        // report the new version while downloading the previous commit.
        $commit = '';
        if (!$isRelease) {
            try {
                $commit = UpdateGithub::commitShaCached($repo, $ref, $token);
            } catch (Throwable $e) {
                $commit = '';
            }
        }
        $readRef = $commit !== '' ? $commit : $ref;

        // Version from modules/<id>/module.json on the ref (core included). Root VERSION is not used.
        // Themes ([theme.<id>]) carry it in theme.json.
        $versionFile = $kind === 'theme' ? 'theme.json' : 'module.json';
        if ($bundle === 'external' && (string)($pkg['path_prefix'] ?? '') === '') {
            $path = $versionFile;
        } elseif ($bundle === 'external' && (string)($pkg['path_prefix'] ?? '') !== '') {
            $path = rtrim((string)$pkg['path_prefix'], '/') . '/' . $versionFile;
        } else {
            $path = 'modules/' . ($kind === 'core' ? 'core' : $id) . '/module.json';
        }
        $raw = UpdateGithub::githubFileContents($repo, $path, $readRef, $token);
        $j = json_decode($raw, true);
        $ver = is_array($j) ? trim((string)($j['version'] ?? '')) : '';
        if ($ver === '') {
            throw new RuntimeException('Cannot read remote version for ' . $id . ' @ ' . $ref);
        }

        $url = '';
        $sha = null;
        $artifact = null;

        // Stable: prefer one full release zip asset; else zipball of the release tag/ref.
        if ($isRelease) {
            $release = UpdateGithub::githubRelease($repo, (string)$pkg['channel'], $token);
            $assets = isset($release['assets']) && is_array($release['assets']) ? $release['assets'] : [];
            $want = (string)($pkg['asset'] ?? '');
            $picked = null;
            foreach ($assets as $a) {
                if (!is_array($a)) {
                    continue;
                }
                $name = (string)($a['name'] ?? '');
                if ($want !== '' && $name === $want) {
                    $picked = $a;
                    break;
                }
            }
            if ($picked === null) {
                // Full monorepo zip only: freesaas-1.2.3.zip (not core-/module-).
                foreach ($assets as $a) {
                    if (!is_array($a)) {
                        continue;
                    }
                    $name = (string)($a['name'] ?? '');
                    if (preg_match('/^freesaas-\d+\.\d+.*\.zip$/i', $name)) {
                        $picked = $a;
                        break;
                    }
                }
            }
            if ($picked !== null) {
                $url = UpdateGithub::githubAssetDownloadUrl($picked);
                $artifact = (string)($picked['name'] ?? '');
            }
            if ($url === '') {
                $url = UpdateGithub::githubArchiveUrl($repo, $ref);
                $artifact = 'zipball:' . $ref;
            }
        } else {
            // Branch / floating channel: archive of the pinned commit (fallback: ref)
            $url = UpdateGithub::githubArchiveUrl($repo, $readRef);
            $artifact = 'zipball:' . $ref;
        }

        $out = [
            'version' => $ver,
            'url' => $url,
            'sha256' => $sha,
            'artifact' => $artifact,
            'ref' => $ref,
        ];
        if ($commit !== '') {
            $out['commit'] = $commit;
        }
        return $out;
    }

    /** @var array<string,string> repo@ref → commit sha (one GitHub call per check/apply run) */
    private static array $commitCache = [];

    public static function commitShaCached(string $repo, string $ref, string $token): string
    {
        $key = $repo . '@' . $ref;
        if (!array_key_exists($key, self::$commitCache)) {
            self::$commitCache[$key] = UpdateGithub::commitSha($repo, $ref, $token);
        }
        return self::$commitCache[$key];
    }

    /**
     * @param array<string,mixed> $pkg
     */
    public static function resolveGitRef(array $pkg): string
    {
        $explicit = trim((string)($pkg['ref'] ?? ''));
        if ($explicit !== '') {
            return $explicit;
        }
        $channel = trim((string)($pkg['channel'] ?? 'main'));
        if ($channel === '' || $channel === 'stable' || $channel === 'latest') {
            if ($channel === 'stable' || $channel === 'latest') {
                $rel = UpdateGithub::githubRelease((string)$pkg['repo'], $channel, (string)$pkg['token']);
                return (string)($rel['tag_name'] ?? 'main');
            }
            return 'main';
        }
        return $channel;
    }

    /**
     * @return array<string,mixed>
     */
    public static function githubRelease(string $repo, string $channel, string $token): array
    {
        if ($channel === '' || $channel === 'stable' || $channel === 'latest') {
            $api = 'https://api.github.com/repos/' . $repo . '/releases/latest';
        } else {
            $api = 'https://api.github.com/repos/' . $repo . '/releases/tags/' . rawurlencode($channel);
        }
        $data = json_decode(UpdateGithub::httpGet($api, $token), true);
        if (!is_array($data) || empty($data['tag_name'])) {
            throw new RuntimeException('GitHub release not found for ' . $repo . ' channel=' . $channel);
        }
        return $data;
    }

    public static function githubFileContents(string $repo, string $path, string $ref, string $token): string
    {
        $api = 'https://api.github.com/repos/' . $repo . '/contents/' . implode('/', array_map('rawurlencode', explode('/', $path)))
            . '?ref=' . rawurlencode($ref);
        try {
            $data = json_decode(UpdateGithub::httpGet($api, $token), true);
            if (!is_array($data)) {
                throw new RuntimeException('Cannot read ' . $path . ' @ ' . $ref);
            }
            if (($data['encoding'] ?? '') === 'base64' && isset($data['content'])) {
                $bin = base64_decode(preg_replace('/\s+/', '', (string)$data['content']) ?: '', true);
                return is_string($bin) ? $bin : '';
            }
            if (!empty($data['download_url'])) {
                return UpdateGithub::httpGet((string)$data['download_url'], $token);
            }
            throw new RuntimeException('Unexpected contents payload for ' . $path);
        } catch (Throwable $e) {
            // Shared hosting often hits anonymous Contents API 403; public raw CDN still works.
            if ($token !== '') {
                throw $e;
            }
            $raw = 'https://raw.githubusercontent.com/' . $repo . '/' . rawurlencode($ref) . '/'
                . implode('/', array_map('rawurlencode', explode('/', $path)));
            try {
                return UpdateGithub::httpGet($raw, '');
            } catch (Throwable $e2) {
                throw $e;
            }
        }
    }

    public static function commitSha(string $repo, string $ref, string $token): string
    {
        $api = 'https://api.github.com/repos/' . $repo . '/commits/' . rawurlencode($ref);
        $data = json_decode(UpdateGithub::httpGet($api, $token), true);
        $sha = is_array($data) ? (string)($data['sha'] ?? '') : '';
        return preg_match('/^[0-9a-f]{40}$/i', $sha) ? strtolower($sha) : '';
    }

    /**
     * Resolve the commit behind a moving ref and download that exact commit, so the
     * installed tree can later serve as a baseline for local-edit detection.
     *
     * @param array<string,mixed> $pkg
     * @param array<string,mixed> $remote
     * @return array<string,mixed>
     */
    public static function pinCommit(array $pkg, array $remote): array
    {
        if ((string)($pkg['provider'] ?? 'github') !== 'github' || !empty($remote['commit'])) {
            return $remote;
        }
        $repo = (string)($pkg['repo'] ?? '');
        $ref = (string)($remote['ref'] ?? '');
        if ($repo === '' || $ref === '') {
            return $remote;
        }
        // Anonymous Commits/Contents API is rate-limited on shared hosting; keep floating ref URL.
        if (trim((string)($pkg['token'] ?? '')) === '') {
            return $remote;
        }
        try {
            $sha = UpdateGithub::commitShaCached($repo, $ref, (string)($pkg['token'] ?? ''));
        } catch (Throwable $e) {
            return $remote;
        }
        if ($sha === '') {
            return $remote;
        }
        $remote['commit'] = $sha;
        if (strpos((string)($remote['artifact'] ?? ''), 'zipball:') === 0) {
            $remote['url'] = UpdateGithub::githubArchiveUrl($repo, $sha);
        }
        return $remote;
    }

    /** @param array<string,mixed> $asset */
    public static function githubAssetDownloadUrl(array $asset): string
    {
        $api = trim((string)($asset['url'] ?? ''));
        if ($api !== '' && strpos($api, 'api.github.com/') !== false) {
            return $api;
        }
        return trim((string)($asset['browser_download_url'] ?? ''));
    }

    public static function downloadFile(string $url, string $dest, string $token): void
    {
        $fh = fopen($dest, 'wb');
        if ($fh === false) {
            throw new RuntimeException('Cannot create download file');
        }
        try {
            if (!function_exists('curl_init')) {
                throw new RuntimeException('curl extension required for updates');
            }
            // Release asset API needs octet-stream; zipball/tarball reject it with HTTP 415.
            $accept = UpdateGithub::downloadAcceptForUrl($url);
            UpdateGithub::requestWithRedirects($url, $token, [
                'Accept: ' . $accept,
            ], $fh, 600);
        } finally {
            fclose($fh);
        }
        if (!is_file($dest) || filesize($dest) < 1) {
            throw new RuntimeException('Downloaded file is empty');
        }
    }

    /**
     * Follow redirects manually: every hop is validated (public host, https), the bearer token is
     * dropped when a hop leaves the original host, and DNS is pinned to the vetted IP (no rebinding).
     *
     * @param resource $sink stream for the body; null = capture into a string
     */
    private static function requestWithRedirects(
        string $url,
        string $token,
        array $baseHeaders,
        $sink,
        int $timeout,
        bool $describeErrors = false
    ): string {
        $host0 = strtolower((string)parse_url($url, PHP_URL_HOST));
        $cur = $url;
        for ($hop = 0; $hop < 6; $hop++) {
            $v = SafeHttp::validateOutboundUrl($cur, true);
            if (empty($v['ok'])) {
                throw new RuntimeException('Refusing update URL: ' . (string)($v['error'] ?? 'invalid'));
            }
            $curHost = strtolower((string)$v['host']);
            $headers = $baseHeaders;
            $headers[] = 'User-Agent: ' . UpdateGithub::USER_AGENT;
            // Never hand the PAT to a host other than the one the source was configured for.
            if ($token !== '' && $curHost === $host0) {
                $headers[] = 'Authorization: Bearer ' . $token;
            }
            $ch = curl_init($cur);
            if ($ch === false) {
                throw new RuntimeException('curl_init failed');
            }
            $opts = [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 30,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                // Pin the connection to the IP we just vetted (defeats DNS rebinding).
                CURLOPT_RESOLVE => [$curHost . ':' . (int)$v['port'] . ':' . (string)$v['ip']],
            ];
            if ($sink !== null) {
                $opts[CURLOPT_FILE] = $sink;
            } else {
                $opts[CURLOPT_RETURNTRANSFER] = true;
            }
            curl_setopt_array($ch, $opts);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = (string)curl_error($ch);
            $loc = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            // Free the handle by dropping the reference: the explicit close call is
            // a no-op since PHP 8.0 and deprecated in 8.5.
            unset($ch);
            if ($code >= 300 && $code < 400 && $loc !== '') {
                $cur = $loc;
                continue;
            }
            if ($body === false || $code < 200 || $code >= 300) {
                $hint = '';
                if ($describeErrors && is_string($body) && $body !== '') {
                    $j = json_decode($body, true);
                    if (is_array($j) && isset($j['message']) && is_string($j['message']) && $j['message'] !== '') {
                        $hint = ': ' . $j['message'];
                        if (!empty($j['documentation_url']) && is_string($j['documentation_url'])) {
                            $hint .= ' (' . $j['documentation_url'] . ')';
                        }
                    }
                }
                if ($hint === '' && $err !== '') {
                    $hint = ': ' . $err;
                }
                $what = $describeErrors ? 'HTTP GET failed' : 'Download failed';
                throw new RuntimeException($what . ' ' . $code . $hint . ($describeErrors ? (' for ' . $cur) : ''));
            }
            return $sink === null ? (string)$body : '';
        }
        throw new RuntimeException('Too many redirects');
    }

    /** Accept header for archive download (GitHub API media types differ by endpoint). */
    public static function downloadAcceptForUrl(string $url): string
    {
        if (strpos($url, 'api.github.com/') !== false && strpos($url, '/releases/assets/') !== false) {
            return 'application/octet-stream';
        }
        if (strpos($url, 'api.github.com/') !== false
            && (strpos($url, '/zipball/') !== false || strpos($url, '/tarball/') !== false)
        ) {
            // octet-stream → HTTP 415 on /zipball/; vnd.github+json redirects to codeload.
            return 'application/vnd.github+json';
        }
        return '*/*';
    }

    /**
     * Build remote meta for monorepo install from modules-catalog.json (no Contents API).
     * Version comes from the catalog row; archive is codeload zip of the channel/ref.
     *
     * @param array<string,mixed> $core UpdateConfig::coreSource()
     * @param array<string,mixed> $catalogRow normalizeCatalogRow() + optional ref
     * @return array{version:string,url:string,sha256:?string,artifact:string,ref:string}
     */
    public static function remoteMetaFromCatalog(array $core, array $catalogRow): array
    {
        $repo = trim((string)($core['repo'] ?? ''));
        if ($repo === '' || !preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo)) {
            throw new RuntimeException('github provider requires repo=owner/name');
        }
        $ref = trim((string)($catalogRow['ref'] ?? ''));
        if ($ref === '') {
            $ref = UpdateGithub::resolveGitRef([
                'repo' => $repo,
                'channel' => (string)($core['channel'] ?? 'main'),
                'ref' => (string)($core['ref'] ?? ''),
                'token' => (string)($core['token'] ?? ''),
            ]);
        }
        $version = trim((string)($catalogRow['version'] ?? ''));
        $id = trim((string)($catalogRow['id'] ?? ''));
        $channel = strtolower(trim((string)($core['channel'] ?? 'main')));
        $token = (string)($core['token'] ?? '');
        if ($id !== '' && $version !== '' && ($channel === 'stable' || $channel === 'release')) {
            try {
                $release = UpdateGithub::githubRelease($repo, (string)($core['channel'] ?? 'stable'), $token);
                $assets = isset($release['assets']) && is_array($release['assets']) ? $release['assets'] : [];
                $want = 'freesaas-module-' . $id . '-' . $version . '.zip';
                foreach ($assets as $a) {
                    if (!is_array($a)) {
                        continue;
                    }
                    if ((string)($a['name'] ?? '') === $want) {
                        return [
                            'version' => $version,
                            'url' => UpdateGithub::githubAssetDownloadUrl($a),
                            'sha256' => null,
                            'artifact' => $want,
                            'ref' => $ref,
                        ];
                    }
                }
            } catch (Throwable $e) {
                // Fall through to the monorepo zipball; overlay still extracts one folder.
            }
        }
        return [
            'version' => $version,
            'url' => UpdateGithub::githubArchiveUrl($repo, $ref),
            'sha256' => null,
            'artifact' => 'zipball:' . $ref,
            'ref' => $ref,
        ];
    }

    /**
     * Archive URL for a git ref. Prefer codeload (works with Accept star/star);
     * API zipball needs application/vnd.github+json (octet-stream returns 415).
     */
    public static function githubArchiveUrl(string $repo, string $ref): string
    {
        $ref = trim($ref);
        if ($ref === '') {
            $ref = 'main';
        }
        if (preg_match('/^[0-9a-f]{40}$/i', $ref)) {
            return 'https://codeload.github.com/' . $repo . '/zip/' . $ref;
        }
        // API zipball resolves branch vs tag; keep as fallback path via downloadAcceptForUrl.
        // Codeload is more reliable when we know it's a branch name used as channel.
        if (preg_match('/^[A-Za-z0-9._\/-]+$/', $ref)) {
            if ($ref[0] === 'v' || preg_match('/^\d+\.\d+/', $ref)) {
                return 'https://codeload.github.com/' . $repo . '/zip/refs/tags/' . rawurlencode($ref);
            }
            return 'https://codeload.github.com/' . $repo . '/zip/refs/heads/' . rawurlencode($ref);
        }
        return 'https://api.github.com/repos/' . $repo . '/zipball/' . rawurlencode($ref);
    }

    public static function httpGet(string $url, string $token, bool $octetStream = false): string
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('curl extension required for updates');
        }
        if (!$octetStream && strpos($url, 'api.github.com/') !== false && strpos($url, '/releases/assets/') !== false) {
            $octetStream = true;
        }
        return UpdateGithub::requestWithRedirects($url, $token, [
            'Accept: ' . ($octetStream ? 'application/octet-stream' : 'application/vnd.github+json, application/json'),
        ], null, 60, true);
    }

}
