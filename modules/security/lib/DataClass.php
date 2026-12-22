<?php
declare(strict_types=1);

/**
 * Data classes and the content scanner.
 *
 * Classes (no ordering — policies name the ones they care about):
 *   public, internal, personal (contacts, ids), health (special category), biometric (voice, face, images —
 *   possible), financial (card numbers), secret (tokens, keys, passwords).
 *
 * What is recognised comes from data, not from code:
 *   1. field names declared by modules (`module.json` → `data`, see DataMap): a value under a key such as
 *      `tel` or `passport_number` in structured payloads (tool results, JSON) is classified by the key —
 *      independent of language and of how the value is written;
 *   2. rule packs (JSON, see DataPatterns) for free text: shipped per country/language plus the
 *      instance's own packs, editable on /security/patterns.
 * The scanner never stores or returns matched values: callers get class => count. It is a safety net
 * against accidental leaks, not protection against someone who tries to evade it; absence of a match does
 * not mean absence of data.
 */
final class DataClass
{
    public const PUBLIC = 'public';
    public const INTERNAL = 'internal';
    public const PERSONAL = 'personal';
    public const HEALTH = 'health';
    public const BIOMETRIC = 'biometric';
    public const FINANCIAL = 'financial';
    public const SECRET = 'secret';

    /** @var list<string> */
    public const ALL = [
        self::PUBLIC, self::INTERNAL, self::PERSONAL, self::HEALTH,
        self::BIOMETRIC, self::FINANCIAL, self::SECRET,
    ];

    /** Classes a replacement token can stand in for (health text cannot be masked reliably). */
    public const MASKABLE = [self::PERSONAL, self::FINANCIAL, self::SECRET];

    /** Weak marker rules of one class needed together before the class is reported. */
    private const WEAK_THRESHOLD = 2;

    /** Longest JSON string that is parsed to look at its keys. */
    private const MAX_JSON = 400000;

    public static function isValid(string $class): bool
    {
        return in_array($class, self::ALL, true);
    }

    /** Class of a stored field, from the data declared by modules (see DataMap). */
    public static function fieldClass(string $entity, string $field): string
    {
        return DataMap::fieldClass($entity, $field);
    }

    /**
     * Scan text with the enabled rule packs. Returns class => number of findings (public is never reported).
     * Findings of one rule are removed before the next rule runs, so one value is counted once.
     *
     * @return array<string,int>
     */
    public static function detect(string $text): array
    {
        $out = [];
        if ($text === '') {
            return $out;
        }
        $work = $text;
        $weak = [];
        foreach (DataPatterns::rules() as $r) {
            if ($r['weak']) {
                if (!isset($weak[$r['class']][$r['key']]) && @preg_match($r['re'], $text) === 1) {
                    $weak[$r['class']][$r['key']] = true;
                }
                continue;
            }
            $n = self::consume($r, $work, null);
            if ($n > 0) {
                $out[$r['class']] = ($out[$r['class']] ?? 0) + $n;
            }
        }
        foreach ($weak as $class => $hits) {
            if (count($hits) >= self::WEAK_THRESHOLD && !isset($out[$class])) {
                $out[$class] = count($hits);
            }
        }

        return $out;
    }

    /**
     * Count matches of a rule in $work and blank them out (or replace by `$replace`).
     *
     * @param array<string,mixed> $rule
     */
    private static function consume(array $rule, string &$work, ?string $replace): int
    {
        $n = 0;
        $validator = (string)$rule['validator'];
        $new = @preg_replace_callback(
            $rule['re'],
            static function (array $m) use (&$n, $validator, $replace): string {
                if ($validator === 'luhn' && !self::luhn($m[0])) {
                    return $m[0];
                }
                $n++;

                return $replace ?? ' ';
            },
            $work
        );
        if (is_string($new)) {
            $work = $new;
        }

        return $n;
    }

    /**
     * Scan strings and keys inside an arbitrary structure. Values under keys declared by modules count by
     * key; JSON text (tool results) is parsed to see its keys; media parts (images, audio) count as possible
     * biometric data. `$skipKeys` are request keys that never carry user content.
     *
     * @param mixed $value
     * @param list<string> $skipKeys
     * @return array<string,int>
     */
    public static function detectDeep($value, array $skipKeys = [], int $maxBytes = 2000000): array
    {
        $found = [];
        $budget = $maxBytes;
        self::walk($value, $skipKeys, $budget, static function (string $kind, string $text, string $class = '') use (&$found): void {
            if ($kind === 'media') {
                $found[self::BIOMETRIC] = ($found[self::BIOMETRIC] ?? 0) + 1;

                return;
            }
            if ($kind === 'key') {
                $found[$class] = ($found[$class] ?? 0) + 1;

                return;
            }
            foreach (self::detect($text) as $c => $n) {
                $found[$c] = ($found[$c] ?? 0) + $n;
            }
        });

        return $found;
    }

    /**
     * Replace maskable findings in text. Health text is left untouched (not maskable).
     *
     * @param list<string>|null $classes limit to these classes (default: all maskable)
     * @return array{text:string,counts:array<string,int>}
     */
    public static function mask(string $text, ?array $classes = null): array
    {
        $classes = $classes ?? self::MASKABLE;
        $counts = [];
        foreach (DataPatterns::rules() as $r) {
            if ($r['weak'] || $r['mask'] === '' || !in_array($r['class'], $classes, true)) {
                continue;
            }
            $n = self::consume($r, $text, (string)$r['mask']);
            if ($n > 0) {
                $counts[$r['class']] = ($counts[$r['class']] ?? 0) + $n;
            }
        }

        return ['text' => $text, 'counts' => $counts];
    }

    /**
     * Apply mask() to every string inside a structure. Values under declared keys are replaced by `[…]`
     * when their class is among `$classes` and can be masked.
     *
     * @param mixed $value
     * @param list<string> $skipKeys
     * @return array{value:mixed,counts:array<string,int>}
     */
    public static function maskDeep($value, array $skipKeys = [], ?array $classes = null): array
    {
        $classes = $classes ?? self::MASKABLE;
        $counts = [];
        $apply = static function ($v, ?string $key = null) use (&$apply, &$counts, $skipKeys, $classes) {
            if ($key !== null && is_scalar($v) && $v !== '' && $v !== false) {
                $kc = DataMap::keyClass($key);
                if ($kc !== '' && in_array($kc, $classes, true) && in_array($kc, self::MASKABLE, true)) {
                    $counts[$kc] = ($counts[$kc] ?? 0) + 1;

                    return '[hidden]';
                }
            }
            if (is_string($v)) {
                $decoded = self::decodeJson($v);
                if ($decoded !== null) {
                    $enc = json_encode($apply($decoded), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    if (is_string($enc)) {
                        $v = $enc;
                    }
                }
                $r = self::mask($v, $classes);
                foreach ($r['counts'] as $c => $n) {
                    $counts[$c] = ($counts[$c] ?? 0) + $n;
                }

                return $r['text'];
            }
            if (is_array($v)) {
                $out = [];
                foreach ($v as $k => $item) {
                    if (is_string($k) && in_array($k, $skipKeys, true)) {
                        $out[$k] = $item;
                    } else {
                        $out[$k] = $apply($item, is_string($k) ? $k : $key);
                    }
                }

                return $out;
            }

            return $v;
        };

        return ['value' => $apply($value), 'counts' => $counts];
    }

    /** @return array<mixed>|null decoded object/array when the string is JSON worth looking into */
    private static function decodeJson(string $s): ?array
    {
        $t = ltrim($s);
        if ($t === '' || ($t[0] !== '{' && $t[0] !== '[') || strlen($t) > self::MAX_JSON) {
            return null;
        }
        $d = json_decode($t, true, 16);

        return is_array($d) ? $d : null;
    }

    /** @param mixed $v */
    private static function walk($v, array $skipKeys, int &$budget, callable $on, ?string $key = null): void
    {
        if ($budget <= 0) {
            return;
        }
        if (is_string($v)) {
            if ($key !== null && in_array($key, $skipKeys, true)) {
                return;
            }
            $budget -= strlen($v);
            $on('text', $v);
            $decoded = self::decodeJson($v);
            if ($decoded !== null) {
                self::walk($decoded, $skipKeys, $budget, $on, null);
            }

            return;
        }
        if (!is_array($v)) {
            if (is_scalar($v) && $key !== null && $v !== '' && $v !== false && $v !== 0) {
                self::keyHit($key, $on);
            }

            return;
        }
        $type = isset($v['type']) && is_string($v['type']) ? $v['type'] : '';
        if (in_array($type, ['image_url', 'input_audio', 'input_image', 'video_url', 'audio_url'], true)) {
            $on('media', $type);

            return;
        }
        foreach ($v as $k => $item) {
            $nextKey = is_string($k) ? $k : $key;
            if (is_string($k) && in_array($k, $skipKeys, true)) {
                continue;
            }
            if (is_string($item) && is_string($k) && $item !== '') {
                self::keyHit($k, $on);
            }
            self::walk($item, $skipKeys, $budget, $on, $nextKey);
        }
    }

    /** A non-empty value sits under a key that a module declared as sensitive. */
    private static function keyHit(string $key, callable $on): void
    {
        $c = DataMap::keyClass($key);
        if ($c !== '') {
            $on('key', $key, $c);
        }
    }

    private static function luhn(string $candidate): bool
    {
        $digits = preg_replace('/\D/', '', $candidate) ?? '';
        $len = strlen($digits);
        if ($len < 13 || $len > 19 || preg_match('/^(\d)\1+$/', $digits) === 1) {
            return false;
        }
        $sum = 0;
        $alt = false;
        for ($i = $len - 1; $i >= 0; $i--) {
            $d = (int)$digits[$i];
            if ($alt) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
            $alt = !$alt;
        }

        return $sum % 10 === 0;
    }
}
