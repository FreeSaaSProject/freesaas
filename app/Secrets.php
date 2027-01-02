<?php
declare(strict_types=1);

/**
 * At-rest protection for integration secrets (bank/bot/mail tokens, API keys) kept in cfg/*.ini and DB columns.
 *
 * - Envelope: `enc:v1:<key id>:<base64url(nonce|ciphertext)>`; XChaCha20-Poly1305 (libsodium) with the
 *   context (`ini:section.key` / `db:table.column`) as associated data, so a sealed value cannot be moved
 *   to another field and still open.
 * - Key: `cfg/secret.key` (0600, created on first seal) or env FREESAAS_SECRET_KEY (base64, 32 bytes).
 *   Independent of `salts.site` (which must never rotate). The key is part of the instance state: back it
 *   up with cfg/ — without it sealed values cannot be read.
 * - Backward compatible: `open()` returns any value that is not an envelope unchanged, so plaintext rows
 *   keep working; writing sealed values is opt-in (`[app] secrets_encrypt=1` or the `secrets seal` CLI).
 * - Never throws on read: a value that cannot be opened is returned as '' and recorded in `failures()`
 *   (Health `platform.secrets`) — the sealed blob is never handed to an API as if it were a token.
 *
 * This is protection of data at rest against copied dumps/config files, not against code running as the
 * web user (which can read the key as well).
 */
final class Secrets
{
    public const PREFIX = 'enc:v1:';
    private const KEY_FILE = 'secret.key';
    private const KEY_BYTES = 32;

    /** @var string|null directory with the key file (cfg/); null = unset */
    private static $dir = null;
    /** @var string|null raw key */
    private static $key = null;
    private static bool $keyLoaded = false;
    /** @var array<string,string> context => reason */
    private static array $failures = [];
    /** @var array<string,true> */
    private static array $sealedSeen = [];

    public static function useDir(string $dir): void
    {
        self::$dir = rtrim($dir, '/');
        self::$key = null;
        self::$keyLoaded = false;
        self::$failures = [];
        self::$sealedSeen = [];
    }

    public static function available(): bool
    {
        return function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')
            && function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt');
    }

    public static function isSealed(string $value): bool
    {
        return strncmp($value, self::PREFIX, strlen(self::PREFIX)) === 0;
    }

    /** New writes are sealed when `[app] secrets_encrypt=1`. */
    public static function enabled(): bool
    {
        return self::available() && (string)Config::get('app', 'secrets_encrypt', '0') === '1';
    }

    /** Seal a value for storage when the instance opted in; otherwise the value as is. */
    public static function protect(string $plain, string $context): string
    {
        if ($plain === '' || !self::enabled()) {
            return $plain;
        }
        try {
            return self::seal($plain, $context);
        } catch (Throwable $e) {
            AppLog::warn('secrets', $context . ' not sealed: ' . $e->getMessage());
            return $plain;
        }
    }

    /**
     * Encrypt (idempotent for an already sealed value). Creates the key file on first use.
     *
     * @throws RuntimeException when libsodium or the key is unavailable
     */
    public static function seal(string $plain, string $context): string
    {
        if ($plain === '' || self::isSealed($plain)) {
            return $plain;
        }
        if (!self::available()) {
            throw new RuntimeException('libsodium is not available');
        }
        $key = self::key(true);
        if ($key === null) {
            throw new RuntimeException('secret key is not available');
        }
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $ct = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $context, $nonce, $key);
        return self::PREFIX . self::keyId($key) . ':' . self::b64($nonce . $ct);
    }

    /** Decrypt an envelope; any other value is returned unchanged (plaintext legacy). */
    public static function open(string $stored, string $context): string
    {
        if (!self::isSealed($stored)) {
            return $stored;
        }
        self::$sealedSeen[$context] = true;
        $parts = explode(':', substr($stored, strlen(self::PREFIX)), 2);
        if (count($parts) !== 2) {
            return self::fail($context, 'malformed');
        }
        if (!self::available()) {
            return self::fail($context, 'no_sodium');
        }
        $key = self::key(false);
        if ($key === null) {
            return self::fail($context, 'no_key');
        }
        if (!hash_equals(self::keyId($key), $parts[0])) {
            return self::fail($context, 'key_mismatch');
        }
        $raw = self::unb64($parts[1]);
        $nonceLen = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($raw === null || strlen($raw) <= $nonceLen) {
            return self::fail($context, 'malformed');
        }
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($raw, $nonceLen),
            $context,
            substr($raw, 0, $nonceLen),
            $key
        );
        return is_string($plain) ? $plain : self::fail($context, 'tampered_or_moved');
    }

    // ---- database columns -------------------------------------------------------------------------

    public static function dbContext(string $table, string $column): string
    {
        return 'db:' . strtolower($table) . '.' . strtolower($column);
    }

    /** Value read from a sealed-capable column: plaintext rows pass through, envelopes are opened. */
    public static function openDb(?string $value, string $table, string $column): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        return self::open($value, self::dbContext($table, $column));
    }

    /**
     * Value to store in a sealed-capable column. Plain unless `[app] secrets_encrypt=1`; when the envelope
     * would not fit the column (`$maxLen` > 0) the value stays plain and the problem is logged.
     */
    public static function protectDb(?string $value, string $table, string $column, int $maxLen = 0): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        $ctx = self::dbContext($table, $column);
        $sealed = self::protect($value, $ctx);
        if ($maxLen > 0 && strlen($sealed) > $maxLen) {
            AppLog::warn('secrets', $ctx . ' not sealed: envelope longer than the column (' . $maxLen . ')');
            return $value;
        }
        return $sealed;
    }

    /**
     * Open several columns of one fetched row.
     *
     * @param array<string,mixed> $row
     * @param array<string,string> $map row key => column name
     * @return array<string,mixed>
     */
    public static function openRow(array $row, string $table, array $map): array
    {
        foreach ($map as $key => $column) {
            if (isset($row[$key]) && is_string($row[$key])) {
                $row[$key] = (string)self::openDb($row[$key], $table, $column);
            }
        }
        return $row;
    }

    /**
     * Sealed-capable columns declared by modules: `module.json` → `data.sealed` { "base_table": ["COLUMN"] }.
     * Declare a column only when its repository opens on read and protects on write.
     *
     * @return array<string,list<string>> table => columns
     */
    public static function dbColumns(): array
    {
        $out = [];
        foreach (ModuleManager::all() as $meta) {
            $sealed = $meta['data']['sealed'] ?? null;
            if (!is_array($sealed)) {
                continue;
            }
            foreach ($sealed as $table => $cols) {
                if (!is_string($table) || !is_array($cols) || !preg_match('/^base_[a-z0-9_]+$/i', $table)) {
                    continue;
                }
                foreach ($cols as $col) {
                    if (is_string($col) && preg_match('/^[A-Za-z0-9_]+$/', $col)) {
                        $out[$table][$col] = $col;
                    }
                }
            }
        }
        return array_map('array_values', $out);
    }

    /**
     * Key file / env state for health and CLI. Never exposes key material.
     *
     * @return array{sodium:bool,source:string,present:bool,id:string,mode:string,path:string}
     */
    public static function keyStatus(): array
    {
        $env = trim((string)(getenv('FREESAAS_SECRET_KEY') ?: ''));
        $path = self::keyPath();
        $key = self::available() ? self::key(false) : null;
        $mode = '';
        if ($env === '' && is_file($path)) {
            $perms = @fileperms($path);
            $mode = is_int($perms) ? sprintf('%04o', $perms & 0777) : '';
        }
        return [
            'sodium' => self::available(),
            'source' => $env !== '' ? 'env' : (is_file($path) ? 'file' : 'none'),
            'present' => $key !== null,
            'id' => $key !== null ? self::keyId($key) : '',
            'mode' => $mode,
            'path' => $path,
        ];
    }

    /** @return array<string,string> context => reason, for values that could not be opened */
    public static function failures(): array
    {
        return self::$failures;
    }

    /** Number of distinct sealed contexts seen in this process (health evidence that sealing is in use). */
    public static function sealedSeen(): int
    {
        return count(self::$sealedSeen);
    }

    public static function keyPath(): string
    {
        $file = trim((string)(getenv('FREESAAS_SECRET_KEY_FILE') ?: ''));
        if ($file !== '') {
            return $file;
        }
        $dir = self::$dir;
        if ($dir === null || $dir === '') {
            $dir = dirname(Config::path());
        }
        return $dir . '/' . self::KEY_FILE;
    }

    /**
     * Config keys that hold credentials (token|secret|password|api key). Used by the CLI sweep and by
     * Config::set() when sealing is enabled. `connect`, `salts`, `modules` are never touched.
     */
    public static function looksSecretIniKey(string $section, string $key): bool
    {
        $section = strtolower($section);
        if (in_array($section, ['connect', 'salts', 'modules'], true)) {
            return false;
        }
        return (bool)preg_match('/(?:^|[_.-])(?:token|secret|password|passwd|apikey|api_key|secret_key|terminal_key|private_key|webhook_secret)$/i', $key);
    }

    private static function fail(string $context, string $reason): string
    {
        if (!isset(self::$failures[$context])) {
            self::$failures[$context] = $reason;
            AppLog::warn('secrets', 'cannot open ' . $context . ': ' . $reason);
        }
        return '';
    }

    private static function key(bool $create): ?string
    {
        if (self::$keyLoaded && self::$key !== null) {
            return self::$key;
        }
        $key = null;
        $env = trim((string)(getenv('FREESAAS_SECRET_KEY') ?: ''));
        if ($env !== '') {
            $raw = base64_decode($env, true);
            $key = is_string($raw) && strlen($raw) === self::KEY_BYTES ? $raw : null;
        } else {
            $path = self::keyPath();
            if (is_file($path)) {
                $raw = base64_decode(trim((string)@file_get_contents($path)), true);
                $key = is_string($raw) && strlen($raw) === self::KEY_BYTES ? $raw : null;
            } elseif ($create) {
                $key = self::createKeyFile($path);
            }
        }
        self::$key = $key;
        self::$keyLoaded = $key !== null;
        return $key;
    }

    private static function createKeyFile(string $path): ?string
    {
        $dir = dirname($path);
        if (!is_dir($dir) || !is_writable($dir)) {
            return null;
        }
        $key = random_bytes(self::KEY_BYTES);
        $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
        $old = umask(0077);
        try {
            $ok = file_put_contents($tmp, base64_encode($key) . "\n", LOCK_EX) !== false;
        } finally {
            umask($old);
        }
        if (!$ok) {
            @unlink($tmp);
            return null;
        }
        @chmod($tmp, 0600);
        // link() fails if another process created the key meanwhile: never overwrite an existing key.
        if (!@link($tmp, $path)) {
            @unlink($tmp);
            $raw = is_file($path) ? base64_decode(trim((string)@file_get_contents($path)), true) : false;
            return is_string($raw) && strlen($raw) === self::KEY_BYTES ? $raw : null;
        }
        @unlink($tmp);
        return $key;
    }

    private static function keyId(string $key): string
    {
        return substr(hash('sha256', 'freesaas-secret-key-id|' . $key), 0, 8);
    }

    private static function b64(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function unb64(string $s): ?string
    {
        $raw = base64_decode(strtr($s, '-_', '+/'), true);
        return is_string($raw) ? $raw : null;
    }
}
