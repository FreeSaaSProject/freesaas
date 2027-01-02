<?php
declare(strict_types=1);

/**
 * Authenticity of update archives: an ed25519-signed release manifest (`release-manifest.json` +
 * `release-manifest.sig` inside the archive) that lists the sha256 of every shipped file.
 *
 * The archive is the unit of trust, so it works the same for GitHub zipballs, release zips and http
 * artifacts. Before the overlay writes anything, every file it would write or park must be listed in
 * the manifest with the matching hash, and the manifest must be signed by a trusted key.
 *
 * Modes (`[updates] verify` in cfg/updates.ini):
 *  - off      nothing is checked (legacy behaviour);
 *  - warn     (default) the result is recorded and journaled, the update still applies;
 *  - enforce  anything but a valid signature refuses the update before a file is touched.
 *
 * Trusted keys: built-in `app/Update/trust/*.pub`, `[updates] trusted_keys`, keys introduced by an
 * already verified manifest (`introduce`), minus `revoked_keys` / manifest `revoke`. Recovery from a lost
 * key is therefore a normal release signed by the backup key; see docs/agents/update.md.
 */
final class UpdateTrust
{
    public const MANIFEST = 'release-manifest.json';
    public const SIG = 'release-manifest.sig';
    public const MODES = ['off', 'warn', 'enforce'];

    /** @var string|null test seam */
    private static $trustDir = null;

    public static function useTrustDir(?string $dir): void
    {
        self::$trustDir = $dir;
    }

    public static function sodiumAvailable(): bool
    {
        return function_exists('sodium_crypto_sign_verify_detached');
    }

    public static function mode(): string
    {
        return UpdateConfig::verifyMode();
    }

    /** Short public fingerprint of a raw 32-byte key. */
    public static function keyId(string $pubRaw): string
    {
        return substr(hash('sha256', $pubRaw), 0, 16);
    }

    /** @return string|null raw key for a base64 string, null when malformed */
    public static function decodeKey(string $b64): ?string
    {
        $raw = base64_decode(trim($b64), true);
        return is_string($raw) && strlen($raw) === 32 ? $raw : null;
    }

    /** @return array<string,array{pub:string,source:string,label:string}> id => key, before revocations */
    public static function knownKeys(): array
    {
        $out = [];
        $dir = self::$trustDir ?? (dirname(__DIR__) . '/Update/trust');
        foreach (glob($dir . '/*.pub') ?: [] as $file) {
            foreach (preg_split('/\R/', (string)@file_get_contents($file)) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#') {
                    continue;
                }
                $raw = self::decodeKey($line);
                if ($raw !== null) {
                    $out[self::keyId($raw)] = ['pub' => $raw, 'source' => 'builtin', 'label' => basename($file, '.pub')];
                }
                break;
            }
        }
        foreach (UpdateConfig::trustedKeys() as $b64) {
            $raw = self::decodeKey($b64);
            if ($raw !== null) {
                $out[self::keyId($raw)] ??= ['pub' => $raw, 'source' => 'config', 'label' => ''];
            }
        }
        $state = self::state();
        foreach ($state['introduced'] as $b64) {
            $raw = self::decodeKey((string)$b64);
            if ($raw !== null) {
                $out[self::keyId($raw)] ??= ['pub' => $raw, 'source' => 'introduced', 'label' => ''];
            }
        }
        return $out;
    }

    /** @return list<string> revoked key ids (config + state) */
    public static function revokedIds(): array
    {
        $ids = array_merge(UpdateConfig::revokedKeys(), self::state()['revoked']);
        return array_values(array_unique(array_map('strval', $ids)));
    }

    /** @return array<string,array{pub:string,source:string,label:string}> */
    public static function effectiveKeys(): array
    {
        $revoked = array_flip(self::revokedIds());
        return array_diff_key(self::knownKeys(), $revoked);
    }

    /** @return array{introduced:list<string>,revoked:list<string>,updated_at:string} */
    public static function state(): array
    {
        $path = self::statePath();
        $data = is_file($path) ? json_decode((string)@file_get_contents($path), true) : null;
        $data = is_array($data) ? $data : [];
        return [
            'introduced' => array_values(array_filter((array)($data['introduced'] ?? []), 'is_string')),
            'revoked' => array_values(array_filter((array)($data['revoked'] ?? []), 'is_string')),
            'updated_at' => (string)($data['updated_at'] ?? ''),
        ];
    }

    private static function statePath(): string
    {
        // With the test seam the rotation state lives next to the test keys, never in var/updates.
        return (self::$trustDir ?? UpdateFs::workDir()) . '/trust.json';
    }

    /**
     * Verify a signed manifest against the files about to be installed.
     *
     * @param list<array<string,mixed>> $planFiles UpdateOverlay::plan()['files']
     * @return array{status:string,key_id:string,key_label:string,checked:int,problems:list<string>,message:string,introduce:list<string>,revoke:list<string>}
     */
    public static function verify(string $archiveRoot, string $payloadRoot, array $planFiles): array
    {
        $res = ['status' => 'unsigned', 'key_id' => '', 'key_label' => '', 'checked' => 0, 'problems' => [], 'message' => '', 'introduce' => [], 'revoke' => []];
        $base = '';
        foreach (array_unique([$payloadRoot, $archiveRoot]) as $dir) {
            if ($dir !== '' && is_file($dir . '/' . self::MANIFEST)) {
                $base = $dir;
                break;
            }
        }
        if ($base === '') {
            $res['message'] = 'archive has no ' . self::MANIFEST;
            return $res;
        }
        if (!self::sodiumAvailable()) {
            $res['status'] = 'no_sodium';
            $res['message'] = 'PHP sodium extension is required to verify signatures';
            return $res;
        }
        $manifestRaw = (string)@file_get_contents($base . '/' . self::MANIFEST);
        $sigDoc = json_decode((string)@file_get_contents($base . '/' . self::SIG), true);
        $sig = is_array($sigDoc) ? base64_decode((string)($sigDoc['sig'] ?? ''), true) : false;
        $keyId = is_array($sigDoc) ? strtolower((string)($sigDoc['key_id'] ?? '')) : '';
        if (!is_string($sig) || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES || $keyId === '') {
            $res['status'] = 'bad_signature';
            $res['message'] = self::SIG . ' is missing or malformed';
            return $res;
        }
        $res['key_id'] = $keyId;
        if (in_array($keyId, self::revokedIds(), true)) {
            $res['status'] = 'revoked_key';
            $res['message'] = 'signing key ' . $keyId . ' is revoked';
            return $res;
        }
        $keys = self::effectiveKeys();
        if (!isset($keys[$keyId])) {
            $res['status'] = 'untrusted_key';
            $res['message'] = 'signing key ' . $keyId . ' is not trusted on this instance';
            return $res;
        }
        $res['key_label'] = (string)$keys[$keyId]['label'];
        if (!sodium_crypto_sign_verify_detached($sig, $manifestRaw, $keys[$keyId]['pub'])) {
            $res['status'] = 'bad_signature';
            $res['message'] = 'signature does not match the manifest';
            return $res;
        }
        $manifest = json_decode($manifestRaw, true);
        $listed = is_array($manifest) && is_array($manifest['files'] ?? null) ? $manifest['files'] : null;
        if ($listed === null) {
            $res['status'] = 'bad_manifest';
            $res['message'] = 'manifest has no files list';
            return $res;
        }
        $prefix = rtrim(str_replace('\\', '/', $base), '/') . '/';
        foreach ($planFiles as $row) {
            if (!in_array((string)($row['action'] ?? ''), ['write', 'conflict'], true)) {
                continue;
            }
            $from = str_replace('\\', '/', (string)($row['from'] ?? ''));
            $rel = strncmp($from, $prefix, strlen($prefix)) === 0 ? substr($from, strlen($prefix)) : '';
            $res['checked']++;
            $want = $rel !== '' && isset($listed[$rel]) && is_string($listed[$rel]) ? strtolower($listed[$rel]) : '';
            if ($want === '') {
                $res['problems'][] = 'not in manifest: ' . ($rel !== '' ? $rel : (string)($row['rel'] ?? ''));
                continue;
            }
            $got = hash_file('sha256', (string)$row['from']);
            if (!is_string($got) || !hash_equals($want, $got)) {
                $res['problems'][] = 'hash mismatch: ' . $rel;
            }
        }
        if ($res['problems'] !== []) {
            $res['status'] = 'tampered';
            $res['message'] = count($res['problems']) . ' file(s) differ from the signed manifest';
            return $res;
        }
        $res['status'] = 'ok';
        $res['message'] = 'signed by ' . $keyId . ($res['key_label'] !== '' ? ' (' . $res['key_label'] . ')' : '');
        foreach ((array)($manifest['introduce'] ?? []) as $b64) {
            if (is_string($b64) && self::decodeKey($b64) !== null) {
                $res['introduce'][] = trim($b64);
            }
        }
        foreach ((array)($manifest['revoke'] ?? []) as $id) {
            $id = strtolower(trim((string)$id));
            // A key never revokes itself: a compromised signer must not be able to lock out the backup key.
            if (preg_match('/^[0-9a-f]{16}$/', $id) && $id !== $keyId) {
                $res['revoke'][] = $id;
            }
        }
        return $res;
    }

    /**
     * Apply the instance policy to the staged archive. Returns the result (also for off/warn);
     * throws in enforce mode when the archive is not validly signed.
     *
     * @param array{files:list<array<string,mixed>>} $plan
     * @return array<string,mixed>
     */
    public static function guard(string $archiveRoot, string $payloadRoot, array $plan, string $package): array
    {
        $mode = self::mode();
        if ($mode === 'off') {
            return ['status' => 'skipped', 'mode' => 'off', 'key_id' => '', 'checked' => 0, 'message' => 'verification is off'];
        }
        $res = self::verify($archiveRoot, $payloadRoot, $plan['files']);
        $res['mode'] = $mode;
        if ($res['status'] === 'ok') {
            self::applyRotation($res);
            return $res;
        }
        self::journal($package, $res, $mode);
        if ($mode === 'enforce') {
            $detail = $res['problems'] !== [] ? ' [' . implode('; ', array_slice($res['problems'], 0, 3)) . ']' : '';
            throw new RuntimeException('Update refused (signature check: ' . $res['status'] . '): ' . $res['message'] . $detail . '. Nothing was installed.');
        }
        return $res;
    }

    /** Persist keys a verified manifest introduces / revokes (so a later release may use them). @param array<string,mixed> $res */
    private static function applyRotation(array $res): void
    {
        if ($res['introduce'] === [] && $res['revoke'] === []) {
            return;
        }
        $state = self::state();
        foreach ($res['introduce'] as $b64) {
            if (!in_array($b64, $state['introduced'], true)) {
                $state['introduced'][] = $b64;
            }
        }
        foreach ($res['revoke'] as $id) {
            if (!in_array($id, $state['revoked'], true)) {
                $state['revoked'][] = $id;
            }
        }
        $state['updated_at'] = gmdate('c');
        UpdateFs::ensureDir(dirname(self::statePath()));
        @file_put_contents(self::statePath(), json_encode($state, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
        if (class_exists('EventBus', false)) {
            EventBus::emit('security.event', ['type' => 'update.trust_changed', 'severity' => 'warn', 'user_id' => 0, 'data' => [
                'introduced' => count($res['introduce']), 'revoked' => $res['revoke'], 'signed_by' => (string)$res['key_id'],
            ]]);
        }
    }

    /** @param array<string,mixed> $res */
    private static function journal(string $package, array $res, string $mode): void
    {
        AppLog::warn('updates', $package . ': signature check ' . (string)$res['status'] . ' (' . $mode . '): ' . (string)$res['message'], ['package' => $package, 'status' => (string)$res['status']]);
        if (class_exists('EventBus', false)) {
            EventBus::emit('security.event', ['type' => 'update.unverified', 'severity' => $mode === 'enforce' ? 'alert' : 'warn', 'user_id' => 0, 'data' => [
                'package' => $package, 'status' => (string)$res['status'], 'mode' => $mode, 'key_id' => (string)$res['key_id'],
            ]]);
        }
    }

    /**
     * State for the settings screen, Health and /agent/update/trust (no key material beyond public fingerprints).
     *
     * @return array<string,mixed>
     */
    public static function status(): array
    {
        $revoked = array_flip(self::revokedIds());
        $keys = [];
        foreach (self::knownKeys() as $id => $k) {
            $keys[] = ['id' => $id, 'source' => $k['source'], 'label' => $k['label'], 'revoked' => isset($revoked[$id])];
        }
        $last = UpdateFs::readState();
        return [
            'mode' => self::mode(),
            'sodium' => self::sodiumAvailable(),
            'keys' => $keys,
            'trusted' => count(self::effectiveKeys()),
            'last_core_signed' => $last['core']['signed'] ?? null,
        ];
    }

    /** Record the verification outcome next to the installed version. @param array<string,mixed> $res @return array<string,mixed> */
    public static function summary(array $res): array
    {
        return [
            'status' => (string)($res['status'] ?? ''),
            'mode' => (string)($res['mode'] ?? ''),
            'key_id' => (string)($res['key_id'] ?? ''),
            'checked' => (int)($res['checked'] ?? 0),
            'message' => (string)($res['message'] ?? ''),
        ];
    }

    /**
     * Add or remove a trusted key in `cfg/updates.ini` (settings screen and /agent/update/trust).
     *
     * @return array<string,mixed> status()
     */
    public static function saveKey(string $action, string $value): array
    {
        if ($action === 'add') {
            $raw = self::decodeKey($value);
            if ($raw === null) {
                throw new InvalidArgumentException('Key must be a base64-encoded 32-byte ed25519 public key');
            }
            UpdateConfig::saveTrust(['add_key' => trim($value)]);
        } elseif ($action === 'remove') {
            UpdateConfig::saveTrust(['remove_key' => trim($value)]);
        } else {
            throw new InvalidArgumentException('Unknown action');
        }
        return self::status();
    }
}
