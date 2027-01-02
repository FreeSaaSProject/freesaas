<?php
declare(strict_types=1);

/**
 * Warm-standby isolation: cfg [app] standby=passive|active (empty = primary).
 *
 * passive — sync + health probe only; mute product cron / outbound integrations.
 * active  — promote: jobs that opt in via Cron::register `standby`; still mute
 *           registered outbound channels unless explicitly allowlisted.
 *
 * Product job ids and outbound channel names are registered by modules, not listed here.
 */
final class StandbyMode
{
    /** @var array<string, true> outbound channels muted on active standby unless allowlisted */
    private static $mutedOutbound = [];

    public static function mode(): string
    {
        $m = strtolower(trim((string)Config::get('app', 'standby', '')));
        if ($m === 'passive' || $m === 'active') {
            return $m;
        }
        return '';
    }

    public static function isStandby(): bool
    {
        return self::mode() !== '';
    }

    public static function isPassive(): bool
    {
        return self::mode() === 'passive';
    }

    public static function isActive(): bool
    {
        return self::mode() === 'active';
    }

    /**
     * Mute $channel on active standby unless app.standby_allow_{channel}=1.
     * Call from the owning module bootstrap.
     */
    public static function muteOutbound(string $channel): void
    {
        $channel = strtolower(trim($channel));
        if ($channel === '' || !preg_match('/^[a-z][a-z0-9_]*$/', $channel)) {
            return;
        }
        self::$mutedOutbound[$channel] = true;
    }

    /** Whether a registered Cron job may run in the current mode. */
    public static function allowsCron(string $jobId): bool
    {
        $mode = self::mode();
        if ($mode === '') {
            return true;
        }
        $policy = '';
        if (class_exists('Cron', false)) {
            $jobs = Cron::registered();
            $policy = strtolower(trim((string)($jobs[$jobId]['standby'] ?? '')));
        }
        if ($policy === 'always') {
            return true;
        }
        if ($policy === 'passive' && $mode === 'passive') {
            return true;
        }
        if ($policy === 'active' && $mode === 'active') {
            return true;
        }
        return false;
    }

    /**
     * Soft gate for outbound integrations (bots drain, banks sync, …).
     * Call sites may check before firing.
     */
    public static function allowsOutbound(string $channel = ''): bool
    {
        $mode = self::mode();
        if ($mode === '') {
            return true;
        }
        if ($mode === 'passive') {
            return false;
        }
        $channel = strtolower(trim($channel));
        if ($channel !== '' && isset(self::$mutedOutbound[$channel])) {
            return Config::get('app', 'standby_allow_' . $channel, '0') === '1';
        }
        return true;
    }
}
