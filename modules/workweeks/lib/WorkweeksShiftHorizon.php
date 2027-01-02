<?php
declare(strict_types=1);

/**
 * Per-staff shift planning horizon + notify / notices when days lack workweeks rows.
 */
final class WorkweeksShiftHorizon
{
    public static function register(): void
    {
        EventBus::on('core.user_edit.sections', [self::class, 'onUserEditSections']);
        EventBus::on('core.user_edit.save', [self::class, 'onUserEditSave']);
        EventBus::on('notify.catalog', [self::class, 'onNotifyCatalog']);
        EventBus::on('core.notices.collect', [self::class, 'onNotices']);
        Cron::register('workweeks.shift_horizon_scan', [
            'module' => 'workweeks',
            'label' => 'workweeks.cron.shift_horizon',
            'every' => 1440,
            'handler' => static function (): array {
                $n = self::scanAndNotify();
                return [
                    'ok' => true,
                    'processed' => $n,
                    'message' => 'gaps_emitted=' . $n,
                ];
            },
        ]);
    }

    public static function defaultHorizonDays(): int
    {
        return max(0, min(90, (int)Config::get('workweeks', 'default_shift_plan_horizon_days', 0)));
    }

    public static function horizonForUser(array $userRow): int
    {
        if (Database::columnExists('base_users', 'SHIFT_PLAN_HORIZON_DAYS')) {
            $v = (int)($userRow['SHIFT_PLAN_HORIZON_DAYS'] ?? $userRow['shift_plan_horizon_days'] ?? 0);
            if ($v > 0) {
                return min(90, $v);
            }
        }
        return self::defaultHorizonDays();
    }

    /**
     * @return list<int> unix midnights missing a shift
     */
    public static function missingDays(int $userId, int $horizonDays): array
    {
        if ($userId <= 0 || $horizonDays <= 0 || !Database::tableExists('base_workweeks')) {
            return [];
        }
        $from = (int)mktime(0, 0, 0);
        $to = $from + $horizonDays * 86400;
        $have = [];
        $st = Database::pdo()->prepare(
            'SELECT DT FROM base_workweeks WHERE ID_OPERATOR = ? AND DT >= ? AND DT < ?'
        );
        $st->execute([$userId, $from, $to]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $dt) {
            $have[(int)$dt] = true;
        }
        $missing = [];
        for ($ts = $from; $ts < $to; $ts += 86400) {
            if (!isset($have[$ts])) {
                $missing[] = $ts;
            }
        }
        return $missing;
    }

    public static function scanAndNotify(): int
    {
        if (!ModuleManager::isEnabled('notify') && !class_exists('EventBus', false)) {
            return 0;
        }
        $emitted = 0;
        foreach (UsersRepository::listEnabledStaff() as $u) {
            $uid = (int)$u['id'];
            $full = UsersRepository::find($uid) ?: $u;
            $horizon = self::horizonForUser($full);
            if ($horizon <= 0) {
                continue;
            }
            $missing = self::missingDays($uid, $horizon);
            if ($missing === []) {
                continue;
            }
            $name = trim((string)($u['name'] ?? '')) !== ''
                ? (string)$u['name']
                : (string)($u['login'] ?? ('#' . $uid));
            $first = $missing[0];
            $ctx = [
                'staff_id' => $uid,
                'staff_name' => $name,
                'horizon' => $horizon,
                'missing_count' => count($missing),
                'first_missing' => date('Y-m-d', $first),
                'link' => '/workweeks?date_from=' . date('Y-m-d', $first),
            ];
            try {
                EventBus::emit('notify.event', [
                    'event' => 'workweeks.shift_horizon_gap',
                    'ctx' => $ctx,
                    'subjects' => self::assignerSubjects(),
                    'entity' => 'workweek_horizon',
                    'entity_id' => $uid,
                    'anchor_ts' => $first,
                    'dedupe_suffix' => 'h' . $horizon . 'd' . date('Ymd'),
                ]);
                $emitted++;
            } catch (Throwable $e) {
                error_log('[workweeks.shift_horizon] ' . $e->getMessage());
            }
        }
        return $emitted;
    }

    /**
     * @return array<string,mixed>
     */
    private static function assignerSubjects(): array
    {
        // Notify engine resolves role/capability recipients via rule config;
        // empty subjects → rule default audience. Pass a marker operator for templates.
        return [];
    }

    /**
     * @param mixed $payload
     * @return array<string,mixed>
     */
    public static function onNotifyCatalog($payload): array
    {
        $payload = is_array($payload) ? $payload : [];
        $payload['events'][] = [
            'id' => 'workweeks.shift_horizon_gap',
            'module' => 'workweeks',
            'label' => 'workweeks.notify.event.shift_horizon',
            'entity' => 'workweek_horizon',
            'fields' => [
                ['id' => 'missing_count', 'type' => 'number', 'op' => ['gte'], 'label' => 'workweeks.notify.field.missing_count'],
            ],
            'vars' => ['staff_name', 'horizon', 'missing_count', 'first_missing', 'link'],
            'subjects' => ['operator'],
            'anchor' => 'first_missing',
            'outcomes' => [],
            'default_template' => 'workweeks.notify.shift_horizon_body',
        ];
        return $payload;
    }

    /**
     * @param mixed $notices
     * @return list<array<string,mixed>>
     */
    public static function onNotices($notices): array
    {
        if (!is_array($notices)) {
            $notices = [];
        }
        if (!Auth::check()) {
            return $notices;
        }
        if (!Auth::can('workweeks.edit') && !Auth::capability('EVT_ASSIGN')) {
            return $notices;
        }
        $gaps = 0;
        $sample = '';
        foreach (UsersRepository::listEnabledStaff() as $u) {
            $uid = (int)$u['id'];
            $full = UsersRepository::find($uid) ?: $u;
            $horizon = self::horizonForUser($full);
            if ($horizon <= 0) {
                continue;
            }
            $missing = self::missingDays($uid, $horizon);
            if ($missing === []) {
                continue;
            }
            $gaps++;
            if ($sample === '') {
                $sample = trim((string)($u['name'] ?? $u['login'] ?? ('#' . $uid)));
            }
            if ($gaps >= 5) {
                break;
            }
        }
        if ($gaps < 1) {
            return $notices;
        }
        $notices[] = [
            'short' => t('workweeks.notice.shift_horizon_short', ['n' => (string)$gaps]),
            'href' => '/workweeks',
            'title' => t('workweeks.notice.shift_horizon', [
                'n' => (string)$gaps,
                'name' => $sample,
            ]),
            'tone' => 'warn',
        ];
        return $notices;
    }

    /**
     * @param mixed $payload
     * @return array<string,mixed>
     */
    public static function onUserEditSections($payload): array
    {
        $payload = is_array($payload) ? $payload : [];
        $row = is_array($payload['user'] ?? null)
            ? $payload['user']
            : (is_array($payload['row'] ?? null) ? $payload['row'] : []);
        $val = 0;
        if (Database::columnExists('base_users', 'SHIFT_PLAN_HORIZON_DAYS')) {
            $val = (int)($row['SHIFT_PLAN_HORIZON_DAYS'] ?? 0);
        }
        ob_start();
        ?>
        <label><?= te('workweeks.user.shift_horizon') ?>
          <input type="number" name="SHIFT_PLAN_HORIZON_DAYS" min="0" max="90" step="1" value="<?= $val ?>">
          <span class="muted"><?= te('workweeks.user.shift_horizon_help') ?></span>
        </label>
        <?php
        $payload['html'] = (string)($payload['html'] ?? '') . (string)ob_get_clean();
        return $payload;
    }

    /**
     * @param mixed $payload
     * @return array<string,mixed>
     */
    public static function onUserEditSave($payload): array
    {
        $payload = is_array($payload) ? $payload : [];
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
        if (Database::columnExists('base_users', 'SHIFT_PLAN_HORIZON_DAYS')) {
            $data['SHIFT_PLAN_HORIZON_DAYS'] = max(0, min(90, (int)($post['SHIFT_PLAN_HORIZON_DAYS'] ?? 0)));
        }
        $payload['data'] = $data;
        return $payload;
    }
}
