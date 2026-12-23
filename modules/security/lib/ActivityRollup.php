<?php
declare(strict_types=1);

/**
 * Aggregates the activity stream of base_journal into eternal base_activity_days + base_activity_daily
 * and prunes raw rows older than raw_ttl_days in bounded batches.
 */
final class ActivityRollup
{
    private const PRUNE_BATCH = 10000;
    private const PRUNE_MAX_BATCHES = 20;

    /** @var array<string,int> ymd => last refreshed unix ts in this process/session */
    private static $freshStamp = [];

    public static function tablesReady(): bool
    {
        return Database::tableExists('base_journal')
            && Database::tableExists('base_journal_detail')
            && Database::tableExists('base_activity_days')
            && Database::tableExists('base_activity_daily')
            && Database::tableExists('base_activity_targets');
    }

    /**
     * Refresh today + yesterday (scheduled every 30m via Cron).
     *
     * @return array{ok:bool,processed:int,message:string}
     */
    public static function cronRollup(): array
    {
        if (!self::tablesReady()) {
            return ['ok' => true, 'processed' => 0, 'message' => 'tables_not_ready'];
        }
        $now = time();
        $yesterday = date('Y-m-d', strtotime('-1 day', $now));
        $today = date('Y-m-d', $now);
        $res = self::rebuildRange($yesterday, $today);
        return [
            'ok' => true,
            'processed' => $res['days_rebuilt'],
            'message' => 'days=' . $res['days_rebuilt'] . ' staff_days=' . $res['staff_days'],
        ];
    }

    /**
     * Nightly maintenance: ensure recent 3 days are rolled up, then prune expired raw log rows.
     *
     * @return array{ok:bool,processed:int,message:string}
     */
    public static function cronPrune(): array
    {
        if (!self::tablesReady()) {
            return ['ok' => true, 'processed' => 0, 'message' => 'tables_not_ready'];
        }
        $now = time();
        $from = date('Y-m-d', strtotime('-3 days', $now));
        $today = date('Y-m-d', $now);
        self::rebuildRange($from, $today);

        $deleted = self::pruneExpired();
        return [
            'ok' => true,
            'processed' => $deleted,
            'message' => 'pruned=' . $deleted . ' ttl_days=' . ActivityConfig::rawTtlDays(),
        ];
    }

    /**
     * Refresh today's aggregates on demand (throttled to 30s in session so UI stays instant).
     */
    public static function ensureTodayFresh(bool $force = false): void
    {
        if (!self::tablesReady()) {
            return;
        }
        if (class_exists('DemoMode', false) && DemoMode::readonly()) {
            return;
        }
        $today = date('Y-m-d');
        $now = time();
        if (!$force) {
            if (isset(self::$freshStamp[$today]) && ($now - self::$freshStamp[$today]) < 30) {
                return;
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                $sessTs = (int)($_SESSION['_activity_rollup_today'][$today] ?? 0);
                if ($sessTs > 0 && ($now - $sessTs) < 30) {
                    self::$freshStamp[$today] = $sessTs;
                    return;
                }
            }
        }
        try {
            self::rebuildDay($today);
            self::$freshStamp[$today] = $now;
            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['_activity_rollup_today'] = [$today => $now];
            }
        } catch (Throwable $e) {
            // Soft: never break read screens on readonly/transient DB state.
        }
    }

    /**
     * Rebuild daily summaries for [fromYmd .. toYmd], clamped so already-pruned history is never wiped.
     *
     * @return array{days_rebuilt:int,staff_days:int,from:string,to:string}
     */
    public static function rebuildRange(string $fromYmd, string $toYmd): array
    {
        if (!self::tablesReady()) {
            return ['days_rebuilt' => 0, 'staff_days' => 0, 'from' => $fromYmd, 'to' => $toYmd];
        }
        $fromTs = strtotime($fromYmd . ' 00:00:00');
        $toTs = strtotime($toYmd . ' 00:00:00');
        if ($fromTs === false || $toTs === false) {
            return ['days_rebuilt' => 0, 'staff_days' => 0, 'from' => $fromYmd, 'to' => $toYmd];
        }
        if ($fromTs > $toTs) {
            [$fromTs, $toTs] = [$toTs, $fromTs];
        }

        // Guard: do not overwrite historical days earlier than oldest retained raw log row.
        $pdo = Database::pdo();
        $minLogTs = (int)$pdo->query(
            "SELECT COALESCE(UNIX_TIMESTAMP(MIN(`created_at`)), 0) FROM `base_journal` WHERE `stream` = 'activity'"
        )->fetchColumn();
        $todayStart = (int)strtotime(date('Y-m-d') . ' 00:00:00');
        if ($minLogTs > 0) {
            $oldestLogDayStart = (int)strtotime(date('Y-m-d', $minLogTs) . ' 00:00:00');
            if ($fromTs < $oldestLogDayStart) {
                $fromTs = $oldestLogDayStart;
            }
        } elseif ($fromTs < $todayStart) {
            $fromTs = $todayStart;
        }

        $daysRebuilt = 0;
        $staffDays = 0;
        for ($cur = $fromTs; $cur <= $toTs; $cur = (int)strtotime('+1 day', $cur)) {
            $ymd = date('Y-m-d', $cur);
            $staffDays += self::rebuildDay($ymd);
            $daysRebuilt++;
        }

        return [
            'days_rebuilt' => $daysRebuilt,
            'staff_days' => $staffDays,
            'from' => date('Y-m-d', $fromTs),
            'to' => date('Y-m-d', $toTs),
        ];
    }

    /**
     * Rebuild one calendar date (YYYY-MM-DD) from the activity stream of base_journal.
     *
     * @return int number of active staff rows written to base_activity_days
     */
    public static function rebuildDay(string $ymd): int
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m)) {
            return 0;
        }
        $y = (int)$m[1];
        $mo = (int)$m[2];
        $d = (int)$m[3];
        $dayStart = (int)mktime(0, 0, 0, $mo, $d, $y);
        $dayEnd = (int)mktime(23, 59, 59, $mo, $d, $y);

        $pdo = Database::pdo();
        $idleGapSec = ActivityConfig::idleGapMin() * 60;
        $clientTargetId = ActivityTargets::findId('clients', 'client');
        $dealTargetId = ActivityTargets::findId('crm', 'deal');

        // 1) Aggregate (ID_USER, ID_TARGET, OP) in SQL
        $stDaily = $pdo->prepare(
            'SELECT j.`user_id` AS `ID_USER`, d.`target_id` AS `ID_TARGET`, d.`op` AS `OP`,
                    SUM(d.`cnt`) AS events_cnt,
                    COUNT(DISTINCT CASE WHEN d.`entity_id` > 0 THEN d.`entity_id` END) AS unique_entities
             FROM `base_journal` j
             INNER JOIN `base_journal_detail` d ON d.`journal_id` = j.`id`
             WHERE j.`stream` = \'activity\'
               AND j.`created_at` >= FROM_UNIXTIME(?) AND j.`created_at` <= FROM_UNIXTIME(?)
             GROUP BY j.`user_id`, d.`target_id`, d.`op`'
        );
        $stDaily->execute([$dayStart, $dayEnd]);
        $dailyRows = $stDaily->fetchAll(PDO::FETCH_ASSOC) ?: [];

        // 2) Stream ordered user events to compute active minutes and exact distinct entities touched
        $stLog = $pdo->prepare(
            'SELECT j.`user_id`, UNIX_TIMESTAMP(j.`created_at`), d.`target_id`, d.`op`, d.`entity_id`, d.`cnt`
             FROM `base_journal` j
             INNER JOIN `base_journal_detail` d ON d.`journal_id` = j.`id`
             WHERE j.`stream` = \'activity\'
               AND j.`created_at` >= FROM_UNIXTIME(?) AND j.`created_at` <= FROM_UNIXTIME(?)
             ORDER BY j.`user_id` ASC, j.`created_at` ASC, j.`id` ASC'
        );
        $stLog->execute([$dayStart, $dayEnd]);

        $userDays = [];
        $curUid = 0;
        $firstTs = 0;
        $lastTs = 0;
        $prevTs = 0;
        $activeSec = 0;
        $totalActions = 0;
        $viewsCnt = 0;
        $createsCnt = 0;
        $updatesCnt = 0;
        $deletesCnt = 0;
        $callsCnt = 0;
        $clientsSet = [];
        $dealsSet = [];
        $entitiesSet = [];

        $flushUser = static function () use (
            &$userDays, &$curUid, &$firstTs, &$lastTs, &$activeSec,
            &$totalActions, &$viewsCnt, &$createsCnt, &$updatesCnt, &$deletesCnt, &$callsCnt,
            &$clientsSet, &$dealsSet, &$entitiesSet
        ): void {
            if ($curUid < 1 || $firstTs < 1) {
                return;
            }
            $spanMin = min(1440, max(0, (int)floor(($lastTs - $firstTs) / 60)));
            $actMin = min(1440, max(1, (int)round($activeSec / 60)));
            if ($actMin > $spanMin + 1) {
                $actMin = $spanMin + 1;
            }
            $userDays[] = [
                'user_id' => $curUid,
                'first_ts' => $firstTs,
                'last_ts' => $lastTs,
                'span_min' => $spanMin,
                'active_min' => $actMin,
                'total_actions' => $totalActions,
                'views_cnt' => $viewsCnt,
                'creates_cnt' => $createsCnt,
                'updates_cnt' => $updatesCnt,
                'deletes_cnt' => $deletesCnt,
                'calls_cnt' => $callsCnt,
                'clients_touched' => count($clientsSet),
                'deals_touched' => count($dealsSet),
                'entities_touched' => count($entitiesSet),
            ];
        };

        while (($r = $stLog->fetch(PDO::FETCH_NUM)) !== false) {
            $uid = (int)$r[0];
            $ts = (int)$r[1];
            $tid = (int)$r[2];
            $op = (int)$r[3];
            $eid = (int)$r[4];
            $cnt = max(1, (int)$r[5]);

            if ($uid < 1) {
                continue;
            }
            if ($uid !== $curUid) {
                $flushUser();
                $curUid = $uid;
                $firstTs = $ts;
                $lastTs = $ts;
                $prevTs = $ts;
                $activeSec = 60;
                $totalActions = 0;
                $viewsCnt = 0;
                $createsCnt = 0;
                $updatesCnt = 0;
                $deletesCnt = 0;
                $callsCnt = 0;
                $clientsSet = [];
                $dealsSet = [];
                $entitiesSet = [];
            } else {
                $gap = max(0, $ts - $prevTs);
                if ($gap <= $idleGapSec) {
                    $activeSec += $gap;
                } else {
                    // New activity burst after an idle break gets a 1-minute baseline
                    $activeSec += 60;
                }
                $prevTs = $ts;
                $lastTs = $ts;
            }

            $totalActions += $cnt;
            if ($op === ActivityTargets::OP_VIEW) {
                $viewsCnt += $cnt;
            } elseif ($op === ActivityTargets::OP_CREATE) {
                $createsCnt += $cnt;
            } elseif ($op === ActivityTargets::OP_DELETE) {
                $deletesCnt += $cnt;
            } elseif ($op === ActivityTargets::OP_CALL_IN || $op === ActivityTargets::OP_CALL_OUT) {
                $callsCnt += $cnt;
            } else {
                $updatesCnt += $cnt;
            }

            if ($eid > 0) {
                $entitiesSet[$tid . ':' . $eid] = true;
                if ($clientTargetId > 0 && $tid === $clientTargetId) {
                    $clientsSet[$eid] = true;
                } elseif ($dealTargetId > 0 && $tid === $dealTargetId) {
                    $dealsSet[$eid] = true;
                }
            }
        }
        $flushUser();

        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM `base_activity_daily` WHERE `YMD` = ?')->execute([$ymd]);
            if ($dailyRows !== []) {
                $insDaily = $pdo->prepare(
                    'INSERT INTO `base_activity_daily`
                        (`YMD`, `ID_USER`, `ID_TARGET`, `OP`, `EVENTS_CNT`, `UNIQUE_ENTITIES`)
                     VALUES (?, ?, ?, ?, ?, ?)'
                );
                foreach ($dailyRows as $dr) {
                    $uid = (int)$dr['ID_USER'];
                    if ($uid < 1) {
                        continue;
                    }
                    $insDaily->execute([
                        $ymd,
                        $uid,
                        (int)$dr['ID_TARGET'],
                        (int)$dr['OP'],
                        (int)$dr['events_cnt'],
                        (int)$dr['unique_entities'],
                    ]);
                }
            }

            $pdo->prepare('DELETE FROM `base_activity_days` WHERE `YMD` = ?')->execute([$ymd]);
            if ($userDays !== []) {
                $insDay = $pdo->prepare(
                    'INSERT INTO `base_activity_days`
                        (`YMD`, `ID_USER`, `FIRST_TS`, `LAST_TS`, `SPAN_MIN`, `ACTIVE_MIN`,
                         `TOTAL_ACTIONS`, `VIEWS_CNT`, `CREATES_CNT`, `UPDATES_CNT`, `DELETES_CNT`,
                         `CALLS_CNT`, `CLIENTS_TOUCHED`, `DEALS_TOUCHED`, `ENTITIES_TOUCHED`)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                foreach ($userDays as $ud) {
                    $insDay->execute([
                        $ymd,
                        $ud['user_id'],
                        $ud['first_ts'],
                        $ud['last_ts'],
                        $ud['span_min'],
                        $ud['active_min'],
                        $ud['total_actions'],
                        $ud['views_cnt'],
                        $ud['creates_cnt'],
                        $ud['updates_cnt'],
                        $ud['deletes_cnt'],
                        $ud['calls_cnt'],
                        $ud['clients_touched'],
                        $ud['deals_touched'],
                        $ud['entities_touched'],
                    ]);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return count($userDays);
    }

    /**
     * Delete raw rows older than raw_ttl_days in bounded batches.
     */
    public static function pruneExpired(?int $ttlDays = null): int
    {
        if (!Database::tableExists('base_journal')) {
            return 0;
        }
        $days = $ttlDays !== null ? max(7, min(365, $ttlDays)) : ActivityConfig::rawTtlDays();

        return JournalStore::purgeStream('activity', $days);
    }
}
