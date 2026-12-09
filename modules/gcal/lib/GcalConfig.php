<?php
declare(strict_types=1);

final class GcalConfig
{
    public static function enabled(): bool
    {
        return (int)Config::get('gcal', 'enabled', 0) === 1;
    }

    public static function clientId(): string
    {
        return trim((string)Config::get('gcal', 'client_id', ''));
    }

    public static function clientSecret(): string
    {
        return trim((string)Config::get('gcal', 'client_secret', ''));
    }

    public static function redirectUri(): string
    {
        $u = trim((string)Config::get('gcal', 'redirect_uri', ''));
        if ($u !== '') {
            return $u;
        }
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        return $scheme . '://' . $host . '/gcal/oauth';
    }

    public static function workdayStart(): string
    {
        $v = trim((string)Config::get('gcal', 'workday_start', '09:00'));
        return preg_match('/^\d{1,2}:\d{2}$/', $v) ? $v : '09:00';
    }

    public static function workdayEnd(): string
    {
        $v = trim((string)Config::get('gcal', 'workday_end', '18:00'));
        return preg_match('/^\d{1,2}:\d{2}$/', $v) ? $v : '18:00';
    }

    public static function webhookSecret(): string
    {
        return trim((string)Config::get('gcal', 'webhook_secret', ''));
    }

    public static function taskTimesEnabled(): bool
    {
        return (int)Config::get('gcal', 'task_times_enabled', 0) === 1;
    }

    public static function syncTasks(): bool
    {
        return (int)Config::get('gcal', 'sync_tasks', 1) === 1;
    }

    public static function syncEvents(): bool
    {
        return (int)Config::get('gcal', 'sync_events', 1) === 1;
    }

    public static function syncOrders(): bool
    {
        return (int)Config::get('gcal', 'sync_orders', 1) === 1;
    }

    public static function exportAvailability(): bool
    {
        return (int)Config::get('gcal', 'export_availability', 0) === 1;
    }

    public static function availabilityHorizonDays(): int
    {
        $n = (int)Config::get('gcal', 'availability_horizon_days', 14);
        return max(1, min(90, $n));
    }

    public static function instanceId(): string
    {
        $id = trim((string)Config::get('gcal', 'instance_id', ''));
        if ($id !== '') {
            return $id;
        }
        $id = bin2hex(random_bytes(16));
        Config::set('gcal', 'instance_id', $id);
        return $id;
    }

    public static function ensureInstanceId(): string
    {
        return self::instanceId();
    }

    public static function appConfigured(): bool
    {
        return self::clientId() !== '' && self::clientSecret() !== '';
    }

    /** Staff has OAuth + active calendar ready for timed-task UI / sync. */
    public static function staffCalendarReady(int $userId): bool
    {
        if ($userId <= 0 || !self::enabled() || !self::appConfigured()) {
            return false;
        }
        if (!class_exists('GcalSyncRepository', false)) {
            return false;
        }
        $tok = GcalSyncRepository::getToken($userId);
        if ($tok === null) {
            return false;
        }
        return trim((string)($tok['REFRESH_TOKEN'] ?? '')) !== ''
            && trim((string)($tok['ACTIVE_CALENDAR_ID'] ?? '')) !== '';
    }

    /**
     * Show timed-task fields when feature on and editor or a responsible has GCal.
     * Curator alone does not unlock the UI — the assignee calendar is what syncs.
     *
     * @param list<int> $respIds USERS_RESP ids
     */
    public static function showTaskTimeFields(int $editorId, array $respIds = []): bool
    {
        if (!self::taskTimesEnabled()) {
            return false;
        }
        if (self::staffCalendarReady($editorId)) {
            return true;
        }
        foreach ($respIds as $rid) {
            $rid = (int)$rid;
            if ($rid > 0 && self::staffCalendarReady($rid)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array{optional:list<int>,required:list<int>,forbidden:list<int>}
     */
    public static function statusPolicyGroups(): array
    {
        static $cache = null;
        if (is_array($cache)) {
            return $cache;
        }
        $out = ['optional' => [], 'required' => [], 'forbidden' => []];
        if (!Database::tableExists('base_news_statuses')) {
            $cache = $out;
            return $out;
        }
        try {
            $st = Database::pdo()->query('SELECT ID, DEADLINE_POLICY FROM base_news_statuses');
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $id = (int)$r['ID'];
                if ($id <= 0) {
                    continue;
                }
                $p = trim((string)($r['DEADLINE_POLICY'] ?? 'optional'));
                if (!isset($out[$p])) {
                    $p = 'optional';
                }
                $out[$p][] = $id;
            }
        } catch (Throwable $e) {
            // column missing on older DBs
        }
        $cache = $out;
        return $out;
    }

    /** @return list<int> */
    public static function activeStatusIds(): array
    {
        $g = self::statusPolicyGroups();
        $a = array_merge($g['optional'], $g['required']);
        return $a !== [] ? array_values(array_unique($a)) : [1, 4, 6];
    }

    /** @return list<int> */
    public static function terminalStatusIds(): array
    {
        $f = self::statusPolicyGroups()['forbidden'];
        return $f !== [] ? array_values(array_unique($f)) : [99, 5];
    }

    public static function isTerminalStatus(int $status): bool
    {
        return in_array($status, self::terminalStatusIds(), true);
    }

    public static function isSyncedStatus(int $status): bool
    {
        return in_array($status, self::activeStatusIds(), true)
            || in_array($status, self::terminalStatusIds(), true);
    }
}
