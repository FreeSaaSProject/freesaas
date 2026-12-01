<?php
declare(strict_types=1);

/** Settings of the manager bot (cfg/modules/ai_employees_bot.ini, section [ai_employees_bot]). */
final class AiEmpBotConfig
{
    public const SECTION = 'ai_employees_bot';
    public const PURPOSE = 'ai_employees';

    /** @var array<string,string> key => default */
    public const DEFAULTS = [
        'push_approval' => '1',
        'push_help' => '1',
        'push_report' => '0',
        'push_status' => '1',
        'digest_enabled' => '1',
        'digest_at' => '09:00',
        'debug_chat' => '0',
    ];

    public static function get(string $key): string
    {
        $def = self::DEFAULTS[$key] ?? '';
        return trim((string)Config::get(self::SECTION, $key, $def));
    }

    public static function flag(string $key): bool
    {
        return !in_array(strtolower(self::get($key)), ['', '0', 'false', 'off', 'no'], true);
    }

    /** HH:MM, falls back to the default for malformed values. */
    public static function digestAt(): string
    {
        $v = self::get('digest_at');
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $v, $m) === 1) {
            return sprintf('%02d:%s', (int)$m[1], $m[2]);
        }
        return self::DEFAULTS['digest_at'];
    }

    /**
     * Patch-save: only keys present in $in are written.
     *
     * @param array<string,mixed> $in
     */
    public static function save(array $in): void
    {
        foreach (['push_approval', 'push_help', 'push_report', 'push_status', 'digest_enabled', 'debug_chat'] as $k) {
            if (array_key_exists($k, $in)) {
                $v = $in[$k];
                $on = is_string($v)
                    ? !in_array(strtolower(trim($v)), ['', '0', 'false', 'off', 'no'], true)
                    : !empty($v);
                Config::set(self::SECTION, $k, $on ? '1' : '0');
            }
        }
        if (array_key_exists('digest_at', $in)) {
            $v = trim((string)$in['digest_at']);
            if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $v, $m) !== 1) {
                throw new InvalidArgumentException('digest_at must be HH:MM');
            }
            Config::set(self::SECTION, 'digest_at', sprintf('%02d:%s', (int)$m[1], $m[2]));
        }
    }

    /** @return array<string,string> */
    public static function all(): array
    {
        $out = [];
        foreach (array_keys(self::DEFAULTS) as $k) {
            $out[$k] = self::get($k);
        }
        return $out;
    }
}
