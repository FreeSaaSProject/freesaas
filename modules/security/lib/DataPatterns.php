<?php
declare(strict_types=1);

/**
 * Pattern packs for the text scanner (`DataClass`). Nothing about a country or a language is hard-coded:
 * rules live in JSON files.
 *
 *   modules/security/patterns/*.json   shipped packs (generic, ru, en, zh, …) — part of the code base
 *   var/security/patterns/*.json       instance packs; same pack id replaces the shipped one;
 *                                      `custom.json` is the one edited on /security/patterns
 *
 * Pack file:
 *   { "id": "ru", "name": "…", "description": "…",
 *     "patterns": [ { "id": "snils", "class": "personal", "regex": "…", "flags": "i",
 *                     "mask": "[id]", "validator": "luhn", "weight": "strong|weak" } ],
 *     "terms":    [ { "id": "projects", "class": "secret", "words": ["…"], "mask": "[term]", "flags": "i" } ] }
 *
 *   - regex has no delimiters; the `u` flag is always on; flags allowed: i m s.
 *   - weight "weak" (markers): a class is reported only when ≥ 2 different weak rules of it matched.
 *   - mask: replacement token used by mask(); only classes personal/financial/secret can be masked.
 *   - validator: "luhn" keeps only candidates passing the Luhn checksum (card numbers).
 *   - terms: plain word lists (whole words) compiled into one rule.
 *
 * A broken rule (bad regex, matches the empty string, too expensive on a probe text) is skipped and
 * reported in errors(); it never breaks a request. `packs_disabled` in [security] switches packs off.
 */
final class DataPatterns
{
    public const CUSTOM_PACK = 'custom';
    private const DELIM = "\x01";
    private const MAX_REGEX = 600;
    private const MAX_WORDS = 500;

    /** @var array{rules:list<array<string,mixed>>,packs:list<array<string,mixed>>,errors:list<array<string,string>>}|null */
    private static $cache = null;

    public static function reset(): void
    {
        self::$cache = null;
    }

    public static function shippedDir(): string
    {
        return base_path('modules/security/patterns');
    }

    /** @var string|null test seam */
    private static $customDirOverride = null;

    public static function customDir(): string
    {
        return self::$customDirOverride ?? base_path('var/security/patterns');
    }

    /** Point the instance-pack directory elsewhere (tests only); null restores the default. */
    public static function useCustomDir(?string $dir): void
    {
        self::$customDirOverride = $dir;
        self::reset();
    }

    /** @return list<string> */
    public static function disabledPacks(): array
    {
        $out = [];
        foreach (explode(',', (string)Config::get('security', 'packs_disabled', '')) as $p) {
            $p = strtolower(trim($p));
            if ($p !== '') {
                $out[] = $p;
            }
        }

        return $out;
    }

    /** @return list<array<string,mixed>> compiled rules of enabled packs */
    public static function rules(): array
    {
        return self::load()['rules'];
    }

    /** @return list<array<string,mixed>> id, name, description, source, enabled, rules, errors, editable */
    public static function packs(): array
    {
        return self::load()['packs'];
    }

    /** @return list<array<string,string>> pack, id, error */
    public static function errors(): array
    {
        return self::load()['errors'];
    }

    /**
     * Check one rule definition. Returns an error text or '' when the rule is usable.
     *
     * @param array<string,mixed> $def pattern or term entry
     */
    public static function validateRule(array $def): string
    {
        $id = (string)($def['id'] ?? '');
        if (preg_match('/^[a-z0-9][a-z0-9_.\-]{0,47}$/i', $id) !== 1) {
            return 'id must be 1-48 chars: letters, digits, _ . -';
        }
        $class = (string)($def['class'] ?? '');
        if (!DataClass::isValid($class) || $class === DataClass::PUBLIC) {
            return 'class must be one of: ' . implode(', ', array_diff(DataClass::ALL, [DataClass::PUBLIC]));
        }
        $flags = (string)($def['flags'] ?? '');
        if (preg_match('/^[ims]*$/', $flags) !== 1) {
            return 'flags may contain only i, m, s';
        }
        $weight = (string)($def['weight'] ?? 'strong');
        if (!in_array($weight, ['strong', 'weak'], true)) {
            return 'weight must be strong or weak';
        }
        $validator = (string)($def['validator'] ?? '');
        if ($validator !== '' && $validator !== 'luhn') {
            return 'unknown validator';
        }
        $mask = (string)($def['mask'] ?? '');
        if (strlen($mask) > 24) {
            return 'mask is too long';
        }
        if (isset($def['words'])) {
            $re = self::wordsRegex($def['words']);
            if ($re === '') {
                return 'words must be a non-empty list of strings (max ' . self::MAX_WORDS . ')';
            }
        } else {
            $body = (string)($def['regex'] ?? '');
            if ($body === '' || strlen($body) > self::MAX_REGEX || strpos($body, self::DELIM) !== false) {
                return 'regex is empty, too long or contains control characters';
            }
            $re = self::DELIM . $body . self::DELIM . 'u' . $flags;
        }

        return self::probe($re);
    }

    /**
     * Compile + test a delimited regex. '' = fine.
     */
    private static function probe(string $re): string
    {
        $oldLimit = ini_get('pcre.backtrack_limit');
        $oldJit = ini_get('pcre.jit');
        try {
            if (@preg_match($re, '') === false) {
                return 'invalid regular expression';
            }
            if (preg_match($re, '') === 1) {
                return 'regular expression matches the empty string';
            }
            // Probe a copy (distinct pattern string = separate compile cache entry) without JIT and with a
            // low backtrack limit, on texts that almost match: that is where exponential patterns blow up.
            $pos = strrpos($re, self::DELIM);
            $probeRe = substr($re, 0, (int)$pos) . '(?#probe)' . substr($re, (int)$pos);
            ini_set('pcre.jit', '0');
            ini_set('pcre.backtrack_limit', '100000');
            $probes = [
                str_repeat('a', 4000),
                str_repeat('a', 30) . '!',
                str_repeat('1 ', 25) . '!',
                str_repeat('аб-', 25) . '!',
                str_repeat('a1', 25) . '@',
            ];
            foreach ($probes as $probe) {
                if (@preg_match($probeRe, $probe) === false && preg_last_error() === PREG_BACKTRACK_LIMIT_ERROR) {
                    return 'regular expression is too expensive (catastrophic backtracking)';
                }
            }
        } finally {
            if ($oldLimit !== false) {
                ini_set('pcre.backtrack_limit', (string)$oldLimit);
            }
            if ($oldJit !== false) {
                ini_set('pcre.jit', (string)$oldJit);
            }
        }

        return '';
    }

    /** @param mixed $words */
    private static function wordsRegex($words, string $flags = ''): string
    {
        if (!is_array($words)) {
            return '';
        }
        $parts = [];
        foreach ($words as $w) {
            $w = is_string($w) ? trim($w) : '';
            if ($w !== '' && strlen($w) <= 120) {
                $parts[] = preg_quote($w, self::DELIM);
            }
        }
        if ($parts === [] || count($parts) > self::MAX_WORDS) {
            return '';
        }
        usort($parts, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return self::DELIM . '(?<![\p{L}\p{N}_])(?:' . implode('|', $parts) . ')(?![\p{L}\p{N}_])' . self::DELIM . 'u' . $flags;
    }

    /**
     * @return array{rules:list<array<string,mixed>>,packs:list<array<string,mixed>>,errors:list<array<string,string>>}
     */
    private static function load(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $files = [];
        foreach ([[self::shippedDir(), 'shipped'], [self::customDir(), 'instance']] as [$dir, $source]) {
            foreach (is_dir($dir) ? (glob($dir . '/*.json') ?: []) : [] as $f) {
                $files[] = [$f, $source];
            }
        }
        $raw = [];
        $errors = [];
        foreach ($files as [$file, $source]) {
            $json = json_decode((string)@file_get_contents($file), true);
            $name = basename($file);
            if (!is_array($json) || !preg_match('/^[a-z0-9][a-z0-9_\-]{0,31}$/', (string)($json['id'] ?? ''))) {
                $errors[] = ['pack' => $name, 'id' => '', 'error' => 'not a valid pack file (JSON with id)'];
                continue;
            }
            $json['_source'] = $source;
            $json['_file'] = $name;
            $raw[(string)$json['id']] = $json; // instance pack with the same id replaces the shipped one
        }
        ksort($raw);
        $disabled = self::disabledPacks();
        $rules = [];
        $packs = [];
        foreach ($raw as $packId => $pack) {
            $enabled = !in_array((string)$packId, $disabled, true);
            $count = 0;
            $packErrors = 0;
            $entries = [];
            foreach (is_array($pack['patterns'] ?? null) ? $pack['patterns'] : [] as $d) {
                if (is_array($d)) {
                    $entries[] = $d;
                }
            }
            foreach (is_array($pack['terms'] ?? null) ? $pack['terms'] : [] as $d) {
                if (is_array($d)) {
                    $entries[] = $d;
                }
            }
            foreach ($entries as $d) {
                $err = self::validateRule($d);
                if ($err !== '') {
                    $packErrors++;
                    $errors[] = ['pack' => (string)$packId, 'id' => (string)($d['id'] ?? ''), 'error' => $err];
                    continue;
                }
                $count++;
                if (!$enabled) {
                    continue;
                }
                $flags = (string)($d['flags'] ?? '');
                $re = isset($d['words'])
                    ? self::wordsRegex($d['words'], $flags)
                    : self::DELIM . (string)$d['regex'] . self::DELIM . 'u' . $flags;
                $class = (string)$d['class'];
                $mask = in_array($class, DataClass::MASKABLE, true) ? (string)($d['mask'] ?? '') : '';
                $rules[] = [
                    'key' => $packId . '.' . $d['id'],
                    'pack' => (string)$packId,
                    'id' => (string)$d['id'],
                    'class' => $class,
                    're' => $re,
                    'mask' => $mask,
                    'validator' => (string)($d['validator'] ?? ''),
                    'weak' => (string)($d['weight'] ?? 'strong') === 'weak',
                ];
            }
            $packs[] = [
                'id' => (string)$packId,
                'name' => (string)($pack['name'] ?? $packId),
                'description' => (string)($pack['description'] ?? ''),
                'source' => (string)$pack['_source'],
                'file' => (string)$pack['_file'],
                'enabled' => $enabled,
                'rules' => $count,
                'errors' => $packErrors,
                'editable' => (string)$packId === self::CUSTOM_PACK && $pack['_source'] === 'instance',
            ];
        }
        self::$cache = ['rules' => $rules, 'packs' => $packs, 'errors' => $errors];

        return self::$cache;
    }

    // ------------------------------------------------------------------ custom pack (edited in the UI)

    /** @return array<string,mixed> */
    public static function readCustom(): array
    {
        $file = self::customDir() . '/' . self::CUSTOM_PACK . '.json';
        $json = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
        if (!is_array($json)) {
            $json = [];
        }
        $json['id'] = self::CUSTOM_PACK;
        $json['name'] = (string)($json['name'] ?? 'Custom rules');
        $json['description'] = (string)($json['description'] ?? 'Rules added on this instance.');
        $json['patterns'] = is_array($json['patterns'] ?? null) ? array_values($json['patterns']) : [];
        $json['terms'] = is_array($json['terms'] ?? null) ? array_values($json['terms']) : [];

        return $json;
    }

    /**
     * Add or replace a rule in the custom pack. `$def['words']` makes it a term list, otherwise a regex rule.
     *
     * @param array<string,mixed> $def
     * @return string error text, '' on success
     */
    public static function saveCustomRule(array $def): string
    {
        $err = self::validateRule($def);
        if ($err !== '') {
            return $err;
        }
        $pack = self::readCustom();
        $kind = isset($def['words']) ? 'terms' : 'patterns';
        $clean = [
            'id' => (string)$def['id'],
            'class' => (string)$def['class'],
        ];
        if ($kind === 'terms') {
            $clean['words'] = array_values(array_filter(array_map(static fn ($w): string => trim((string)$w), (array)$def['words']), static fn (string $w): bool => $w !== ''));
        } else {
            $clean['regex'] = (string)$def['regex'];
        }
        foreach (['flags', 'mask', 'validator'] as $k) {
            if ((string)($def[$k] ?? '') !== '') {
                $clean[$k] = (string)$def[$k];
            }
        }
        if ($kind === 'patterns' && (string)($def['weight'] ?? 'strong') === 'weak') {
            $clean['weight'] = 'weak';
        }
        foreach (['patterns', 'terms'] as $k) {
            $pack[$k] = array_values(array_filter($pack[$k], static fn ($r): bool => !is_array($r) || (string)($r['id'] ?? '') !== $clean['id']));
        }
        $pack[$kind][] = $clean;

        return self::writeCustom($pack);
    }

    public static function deleteCustomRule(string $id): string
    {
        $pack = self::readCustom();
        foreach (['patterns', 'terms'] as $k) {
            $pack[$k] = array_values(array_filter($pack[$k], static fn ($r): bool => !is_array($r) || (string)($r['id'] ?? '') !== $id));
        }

        return self::writeCustom($pack);
    }

    /** @param array<string,mixed> $pack */
    private static function writeCustom(array $pack): string
    {
        $dir = self::customDir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return 'cannot create ' . $dir;
        }
        $json = json_encode($pack, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $file = $dir . '/' . self::CUSTOM_PACK . '.json';
        if (!is_string($json) || @file_put_contents($file, $json . "\n", LOCK_EX) === false) {
            return 'cannot write ' . $file;
        }
        @chmod($file, 0664);
        self::reset();

        return '';
    }
}
