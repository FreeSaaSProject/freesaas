<?php
declare(strict_types=1);

/**
 * Keyed pseudonyms for the `pseudonymized` data mode: token = HMAC-SHA256(key, domain NUL value), 128 bits.
 *
 * - Plain SHA-256 of a phone number is reversible by enumeration (about 10^10 numbers); the secret key is what
 *   makes the token useless to someone who only holds a copy of the database. Whoever holds the key can still
 *   check whether a known phone is present: this is pseudonymization, not anonymization.
 * - Keyring lives in `cfg/modules/import.ini` → `[import] pseudo_secret` (JSON `{current, keys{id: base64}}`);
 *   the key name ends in `secret`, so `[app] secrets_encrypt=1` seals it (modules/security/docs/agent.md).
 * - Tokens carry the key id (`ps:<key id>:<hex>`). After a rotation new data is written under the new key and
 *   lookups try every key of the ring, so old rows stay findable; records written under different keys are
 *   NOT linked to each other (documented limitation).
 * - Domains separate what is hashed (`patient_phone`, `patient_ext`, `staff_ext`, …) so the same value in two
 *   roles never produces the same token.
 */
final class Pseudonymizer
{
    /** Marker at the start of every token; also the marker of a pseudonymized `base_clients.tel`. */
    public const PREFIX = 'ps:';
    private const INI_SECTION = 'import';
    private const INI_KEY = 'pseudo_secret';
    private const KEY_BYTES = 32;
    private const TOKEN_BYTES = 16;

    /** @return array{current:string,keys:array<string,string>} id => raw key */
    public static function keyring(): array
    {
        $raw = trim((string)Config::get(self::INI_SECTION, self::INI_KEY, ''));
        if ($raw === '') {
            return ['current' => '', 'keys' => []];
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !is_array($data['keys'] ?? null)) {
            return ['current' => '', 'keys' => []];
        }
        $keys = [];
        foreach ($data['keys'] as $id => $b64) {
            $bin = base64_decode((string)$b64, true);
            if (is_string($bin) && strlen($bin) === self::KEY_BYTES && (string)$id === self::keyId($bin)) {
                $keys[(string)$id] = $bin;
            }
        }
        $current = (string)($data['current'] ?? '');
        if (!isset($keys[$current])) {
            $current = $keys === [] ? '' : (string)array_key_last($keys);
        }
        return ['current' => $current, 'keys' => $keys];
    }

    public static function hasKey(): bool
    {
        return self::keyring()['current'] !== '';
    }

    public static function currentKeyId(): string
    {
        return self::keyring()['current'];
    }

    /** @return list<string> */
    public static function keyIds(): array
    {
        // An id of digits only becomes an integer key of a PHP array.
        return array_map('strval', array_keys(self::keyring()['keys']));
    }

    /** Create the first key when the ring is empty; returns the current key id. */
    public static function ensureKey(): string
    {
        $ring = self::keyring();
        if ($ring['current'] !== '') {
            return $ring['current'];
        }
        return self::addKey($ring);
    }

    /** Add a new key and make it current (old keys stay for lookups). Returns the new key id. */
    public static function rotate(): string
    {
        return self::addKey(self::keyring());
    }

    /**
     * @param array{current:string,keys:array<string,string>} $ring
     */
    private static function addKey(array $ring): string
    {
        $bin = random_bytes(self::KEY_BYTES);
        $id = self::keyId($bin);
        $ring['keys'][$id] = $bin;
        $out = ['current' => $id, 'keys' => []];
        foreach ($ring['keys'] as $kid => $raw) {
            $out['keys'][$kid] = base64_encode($raw);
        }
        Config::set(self::INI_SECTION, self::INI_KEY, (string)json_encode($out));
        return $id;
    }

    public static function keyId(string $rawKey): string
    {
        return substr(hash('sha256', $rawKey), 0, 8);
    }

    /**
     * Token for a value under the current key (creates the key on first use).
     */
    public static function token(string $domain, string $value): string
    {
        $id = self::ensureKey();
        return self::tokenWith($id, $domain, $value);
    }

    /**
     * Tokens of a value under every key of the ring, current key first (for lookups after rotation).
     *
     * @return list<string>
     */
    public static function allTokens(string $domain, string $value): array
    {
        $ring = self::keyring();
        $ids = array_keys($ring['keys']);
        usort($ids, static fn (string $a, string $b): int => ($b === $ring['current'] ? 1 : 0) <=> ($a === $ring['current'] ? 1 : 0));
        $out = [];
        foreach ($ids as $id) {
            $out[] = self::tokenWith((string)$id, $domain, $value);
        }
        return $out;
    }

    public static function tokenWith(string $keyId, string $domain, string $value): string
    {
        $ring = self::keyring();
        if (!isset($ring['keys'][$keyId])) {
            throw new RuntimeException('pseudonymization key not found');
        }
        $mac = hash_hmac('sha256', $domain . "\0" . $value, $ring['keys'][$keyId], true);
        return self::PREFIX . $keyId . ':' . bin2hex(substr($mac, 0, self::TOKEN_BYTES));
    }

    public static function isToken(string $value): bool
    {
        return (bool)preg_match('/^ps:[0-9a-f]{8}:[0-9a-f]{32}$/', $value);
    }

    /** Short, human-readable label derived from a token (for display names): `a1b2c3d4`. */
    public static function shortLabel(string $token): string
    {
        $pos = strrpos($token, ':');
        $hex = $pos === false ? $token : substr($token, $pos + 1);
        return substr($hex, 0, 8);
    }

    /** Normalise a value before hashing so equal people hash equally (phone → 7XXXXXXXXXX, others trimmed + lower). */
    public static function normalize(string $domain, string $value): string
    {
        if ($domain === 'patient_phone') {
            if (class_exists('ImportPhone', false)) {
                $n = ImportPhone::normalize($value);
                if ($n !== null) {
                    return $n;
                }
            }
            return preg_replace('/\D+/', '', $value) ?? '';
        }
        return mb_strtolower(trim($value));
    }
}
