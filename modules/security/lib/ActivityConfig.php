<?php
declare(strict_types=1);

/**
 * Workday journal settings in cfg/modules/security.ini ([security] section) + DB footprint probe.
 */
final class ActivityConfig
{
    public const SECTION = 'security';

    public const DEFAULT_RAW_TTL_DAYS = 90;
    public const DEFAULT_VIEW_DEDUP_SEC = 600;
    public const DEFAULT_IDLE_GAP_MIN = 15;
    public const DEFAULT_TRACK_VIEWS = 1;

    public const TABLES = [
        'base_journal',
        'base_journal_detail',
        'base_activity_targets',
        'base_activity_days',
        'base_activity_daily',
    ];

    /** Copy former [activity] keys into [security] when the new keys are still empty. */
    public static function adoptLegacy(): void
    {
        foreach (['raw_ttl_days', 'view_dedup_sec', 'idle_gap_min', 'track_views'] as $key) {
            $cur = Config::get(self::SECTION, $key, null);
            if ($cur !== null && trim((string)$cur) !== '') {
                continue;
            }
            $old = Config::get('activity', $key, null);
            if ($old === null || trim((string)$old) === '') {
                continue;
            }
            try {
                Config::set(self::SECTION, $key, (string)$old);
            } catch (Throwable $e) {
                // Config may be read-only during checks.
            }
        }
    }

    public static function rawTtlDays(): int
    {
        $v = (int)Config::get(self::SECTION, 'raw_ttl_days', self::DEFAULT_RAW_TTL_DAYS);
        return ($v >= 7 && $v <= 365) ? $v : self::DEFAULT_RAW_TTL_DAYS;
    }

    public static function viewDedupSec(): int
    {
        $v = (int)Config::get(self::SECTION, 'view_dedup_sec', self::DEFAULT_VIEW_DEDUP_SEC);
        return ($v >= 60 && $v <= 3600) ? $v : self::DEFAULT_VIEW_DEDUP_SEC;
    }

    public static function idleGapMin(): int
    {
        $v = (int)Config::get(self::SECTION, 'idle_gap_min', self::DEFAULT_IDLE_GAP_MIN);
        return ($v >= 5 && $v <= 60) ? $v : self::DEFAULT_IDLE_GAP_MIN;
    }

    public static function trackViews(): bool
    {
        $raw = strtolower(trim((string)Config::get(self::SECTION, 'track_views', (string)self::DEFAULT_TRACK_VIEWS)));
        return $raw === '1' || $raw === 'true' || $raw === 'yes' || $raw === 'on';
    }

    /** @return array{raw_ttl_days:int,view_dedup_sec:int,idle_gap_min:int,track_views:int} */
    public static function formValues(): array
    {
        return [
            'raw_ttl_days' => self::rawTtlDays(),
            'view_dedup_sec' => self::viewDedupSec(),
            'idle_gap_min' => self::idleGapMin(),
            'track_views' => self::trackViews() ? 1 : 0,
        ];
    }

    /**
     * @param array<string,mixed> $post
     * @throws InvalidArgumentException
     */
    public static function saveFromPost(array $post): void
    {
        $write = [];

        if (array_key_exists('raw_ttl_days', $post)) {
            $ttl = (int)$post['raw_ttl_days'];
            if ($ttl < 7 || $ttl > 365) {
                throw new InvalidArgumentException(t('activity.settings.err.ttl'));
            }
            $write['raw_ttl_days'] = (string)$ttl;
        }

        if (array_key_exists('view_dedup_sec', $post)) {
            $dedup = (int)$post['view_dedup_sec'];
            if ($dedup < 60 || $dedup > 3600) {
                throw new InvalidArgumentException(t('activity.settings.err.dedup'));
            }
            $write['view_dedup_sec'] = (string)$dedup;
        }

        if (array_key_exists('idle_gap_min', $post)) {
            $idle = (int)$post['idle_gap_min'];
            if ($idle < 5 || $idle > 60) {
                throw new InvalidArgumentException(t('activity.settings.err.idle'));
            }
            $write['idle_gap_min'] = (string)$idle;
        }

        if (array_key_exists('track_views', $post)) {
            $tv = (string)$post['track_views'];
            $on = ($tv === '1' || strtolower($tv) === 'true' || strtolower($tv) === 'on');
            $write['track_views'] = $on ? '1' : '0';
        } elseif (!empty($post['_from_html_form'])) {
            $write['track_views'] = '0';
        }

        foreach ($write as $k => $v) {
            Config::set(self::SECTION, $k, $v);
        }
    }

    /**
     * @return list<array{table:string,exists:bool,rows:int,size_bytes:int,size_mb:float}>
     */
    public static function tableStats(): array
    {
        $out = [];
        $metaByTable = [];
        try {
            $pdo = Database::pdo();
            $in = implode(',', array_fill(0, count(self::TABLES), '?'));
            $st = $pdo->prepare(
                "SELECT TABLE_NAME AS tbl,
                        COALESCE(TABLE_ROWS, 0) AS est_rows,
                        COALESCE(DATA_LENGTH, 0) + COALESCE(INDEX_LENGTH, 0) AS bytes
                 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($in)"
            );
            $st->execute(self::TABLES);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $metaByTable[(string)$r['tbl']] = [
                    'est_rows' => (int)$r['est_rows'],
                    'bytes' => (int)$r['bytes'],
                ];
            }
        } catch (Throwable $e) {
            $metaByTable = [];
        }

        foreach (self::TABLES as $tbl) {
            $exists = isset($metaByTable[$tbl]) || Database::tableExists($tbl);
            $rows = 0;
            $bytes = isset($metaByTable[$tbl]) ? $metaByTable[$tbl]['bytes'] : 0;
            if ($exists) {
                try {
                    // Exact count on small tables; use exact count on log when est_rows < 200k
                    $est = isset($metaByTable[$tbl]) ? $metaByTable[$tbl]['est_rows'] : 0;
                    if (($tbl !== 'base_journal' && $tbl !== 'base_journal_detail') || $est < 200000) {
                        $rows = (int)Database::pdo()->query('SELECT COUNT(*) FROM `' . $tbl . '`')->fetchColumn();
                    } else {
                        $rows = $est;
                    }
                } catch (Throwable $e) {
                    $rows = isset($metaByTable[$tbl]) ? $metaByTable[$tbl]['est_rows'] : 0;
                }
            }
            $out[] = [
                'table' => $tbl,
                'exists' => $exists,
                'rows' => $rows,
                'size_bytes' => $bytes,
                'size_mb' => round($bytes / 1048576, 2),
            ];
        }
        return $out;
    }
}
