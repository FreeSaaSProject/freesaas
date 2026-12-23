<?php
declare(strict_types=1);

/**
 * Read queries for /security/workday summary, /security/workday/day timeline, and agent.ops.
 */
final class ActivityRepository
{
    public static function tablesReady(): bool
    {
        return ActivityRollup::tablesReady();
    }

    public static function normalizeYmd(string $raw, string $fallback): string
    {
        $s = trim($raw);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
            if (checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                return $s;
            }
        }
        return $fallback;
    }

    /**
     * Aggregated per-staff summary over [dateFrom .. dateTo] from base_activity_days.
     *
     * @return array{
     *   date_from:string,
     *   date_to:string,
     *   is_single_day:bool,
     *   totals:array<string,int|float>,
     *   items:list<array<string,mixed>>
     * }
     */
    public static function summaryRange(string $dateFrom, string $dateTo, int $userId = 0): array
    {
        $today = date('Y-m-d');
        $from = self::normalizeYmd($dateFrom, $today);
        $to = self::normalizeYmd($dateTo, $from);
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        if (!self::tablesReady()) {
            return [
                'date_from' => $from,
                'date_to' => $to,
                'is_single_day' => $from === $to,
                'totals' => self::emptyTotals(),
                'items' => [],
            ];
        }

        if ($to >= $today && $from <= $today) {
            ActivityRollup::ensureTodayFresh();
        }

        $where = ['d.`YMD` >= ?', 'd.`YMD` <= ?'];
        $args = [$from, $to];
        if ($userId > 0) {
            $where[] = 'd.`ID_USER` = ?';
            $args[] = $userId;
        }
        $sqlWhere = implode(' AND ', $where);

        $st = Database::pdo()->prepare(
            "SELECT d.`ID_USER` AS user_id,
                    COUNT(*) AS days_cnt,
                    MIN(d.`FIRST_TS`) AS first_ts,
                    MAX(d.`LAST_TS`) AS last_ts,
                    SUM(d.`SPAN_MIN`) AS span_min,
                    SUM(d.`ACTIVE_MIN`) AS active_min,
                    SUM(d.`TOTAL_ACTIONS`) AS total_actions,
                    SUM(d.`VIEWS_CNT`) AS views_cnt,
                    SUM(d.`CREATES_CNT`) AS creates_cnt,
                    SUM(d.`UPDATES_CNT`) AS updates_cnt,
                    SUM(d.`DELETES_CNT`) AS deletes_cnt,
                    SUM(d.`CALLS_CNT`) AS calls_cnt,
                    SUM(d.`CLIENTS_TOUCHED`) AS clients_touched,
                    SUM(d.`DEALS_TOUCHED`) AS deals_touched,
                    SUM(d.`ENTITIES_TOUCHED`) AS entities_touched
             FROM `base_activity_days` d
             WHERE $sqlWhere
             GROUP BY d.`ID_USER`
             ORDER BY active_min DESC, total_actions DESC"
        );
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $uids = [];
        foreach ($rows as $r) {
            $uids[] = (int)$r['user_id'];
        }
        $staffNames = UsersRepository::staffNamesIncluding($uids);

        $items = [];
        $totals = self::emptyTotals();
        foreach ($rows as $r) {
            $uid = (int)$r['user_id'];
            $actMin = (int)$r['active_min'];
            $creates = (int)$r['creates_cnt'];
            $updates = (int)$r['updates_cnt'];
            $calls = (int)$r['calls_cnt'];
            $clients = (int)$r['clients_touched'];
            $deals = (int)$r['deals_touched'];
            $views = (int)$r['views_cnt'];
            $deletes = (int)$r['deletes_cnt'];
            $total = (int)$r['total_actions'];

            $items[] = [
                'user_id' => $uid,
                'user_name' => $staffNames[$uid] ?? ('#' . $uid),
                'days_cnt' => (int)$r['days_cnt'],
                'first_ts' => (int)$r['first_ts'],
                'last_ts' => (int)$r['last_ts'],
                'span_min' => (int)$r['span_min'],
                'active_min' => $actMin,
                'total_actions' => $total,
                'views_cnt' => $views,
                'creates_cnt' => $creates,
                'updates_cnt' => $updates,
                'deletes_cnt' => $deletes,
                'calls_cnt' => $calls,
                'clients_touched' => $clients,
                'deals_touched' => $deals,
                'entities_touched' => (int)$r['entities_touched'],
            ];

            $totals['staff_cnt']++;
            $totals['active_min'] += $actMin;
            $totals['clients_touched'] += $clients;
            $totals['deals_touched'] += $deals;
            $totals['calls_cnt'] += $calls;
            $totals['creates_cnt'] += $creates;
            $totals['updates_cnt'] += $updates;
            $totals['views_cnt'] += $views;
            $totals['total_actions'] += $total;
        }
        $totals['active_hours'] = round(((int)$totals['active_min']) / 60, 1);

        return [
            'date_from' => $from,
            'date_to' => $to,
            'is_single_day' => $from === $to,
            'totals' => $totals,
            'items' => $items,
        ];
    }

    /**
     * Full single-day workday reconstruction for one staff member.
     *
     * @return array{
     *   user_id:int,
     *   user_name:string,
     *   date:string,
     *   day:?array<string,mixed>,
     *   hourly:array<int,int>,
     *   breakdown:list<array<string,mixed>>,
     *   timeline:list<array<string,mixed>>,
     *   raw_retained_days:int
     * }
     */
    public static function dayDetail(int $userId, string $ymd, int $limit = 300): array
    {
        $today = date('Y-m-d');
        $date = self::normalizeYmd($ymd, $today);
        $limit = max(1, min(1000, $limit));
        $names = $userId > 0 ? UsersRepository::staffNamesIncluding([$userId]) : [];
        $userName = $userId > 0 ? ($names[$userId] ?? ('#' . $userId)) : '';

        $hourly = array_fill(0, 24, 0);
        if ($userId < 1 || !self::tablesReady()) {
            return [
                'user_id' => $userId,
                'user_name' => $userName,
                'date' => $date,
                'day' => null,
                'hourly' => $hourly,
                'breakdown' => [],
                'timeline' => [],
                'raw_retained_days' => ActivityConfig::rawTtlDays(),
            ];
        }

        if ($date === $today) {
            ActivityRollup::ensureTodayFresh(true);
        }

        $pdo = Database::pdo();

        // 1) Day summary header
        $stDay = $pdo->prepare(
            'SELECT `FIRST_TS` AS first_ts, `LAST_TS` AS last_ts,
                    `SPAN_MIN` AS span_min, `ACTIVE_MIN` AS active_min,
                    `TOTAL_ACTIONS` AS total_actions, `VIEWS_CNT` AS views_cnt,
                    `CREATES_CNT` AS creates_cnt, `UPDATES_CNT` AS updates_cnt,
                    `DELETES_CNT` AS deletes_cnt, `CALLS_CNT` AS calls_cnt,
                    `CLIENTS_TOUCHED` AS clients_touched, `DEALS_TOUCHED` AS deals_touched,
                    `ENTITIES_TOUCHED` AS entities_touched
             FROM `base_activity_days`
             WHERE `YMD` = ? AND `ID_USER` = ?
             LIMIT 1'
        );
        $stDay->execute([$date, $userId]);
        $dayRow = $stDay->fetch(PDO::FETCH_ASSOC);
        $day = null;
        if (is_array($dayRow)) {
            $day = [];
            foreach ($dayRow as $k => $v) {
                $day[$k] = (int)$v;
            }
        }

        // 2) Breakdown by target + op from base_activity_daily
        $targets = ActivityTargets::allById();
        $stBr = $pdo->prepare(
            'SELECT `ID_TARGET` AS target_id, `OP` AS op,
                    `EVENTS_CNT` AS events_cnt, `UNIQUE_ENTITIES` AS unique_entities
             FROM `base_activity_daily`
             WHERE `YMD` = ? AND `ID_USER` = ?
             ORDER BY `EVENTS_CNT` DESC, `ID_TARGET` ASC, `OP` ASC'
        );
        $stBr->execute([$date, $userId]);
        $breakdown = [];
        foreach ($stBr->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $tid = (int)$r['target_id'];
            $op = (int)$r['op'];
            $tMeta = $targets[$tid] ?? ['module' => 'core', 'entity' => 'record'];
            $breakdown[] = [
                'target_id' => $tid,
                'module' => $tMeta['module'],
                'module_label' => ActivityTargets::moduleLabel($tMeta['module']),
                'entity' => $tMeta['entity'],
                'entity_label' => ActivityTargets::entityLabel($tMeta['entity']),
                'op' => $op,
                'op_code' => ActivityTargets::opCode($op),
                'op_label' => ActivityTargets::opLabel($op),
                'events_cnt' => (int)$r['events_cnt'],
                'unique_entities' => (int)$r['unique_entities'],
            ];
        }

        // 3) Hourly distribution + chronological raw timeline (when within TTL)
        $parts = explode('-', $date);
        $dayStart = (int)mktime(0, 0, 0, (int)$parts[1], (int)$parts[2], (int)$parts[0]);
        $dayEnd = (int)mktime(23, 59, 59, (int)$parts[1], (int)$parts[2], (int)$parts[0]);

        $stAllTs = $pdo->prepare(
            'SELECT UNIX_TIMESTAMP(j.`created_at`) AS `TS`, d.`cnt` AS `CNT`
             FROM `base_journal` j
             INNER JOIN `base_journal_detail` d ON d.`journal_id` = j.`id`
             WHERE j.`stream` = \'activity\' AND j.`user_id` = ?
               AND j.`created_at` >= FROM_UNIXTIME(?) AND j.`created_at` <= FROM_UNIXTIME(?)'
        );
        $stAllTs->execute([$userId, $dayStart, $dayEnd]);
        while (($hr = $stAllTs->fetch(PDO::FETCH_NUM)) !== false) {
            $h = (int)date('G', (int)$hr[0]);
            $hourly[$h] = ($hourly[$h] ?? 0) + max(1, (int)$hr[1]);
        }

        $stTl = $pdo->prepare(
            'SELECT j.`id` AS id, UNIX_TIMESTAMP(j.`created_at`) AS ts, d.`target_id` AS target_id,
                    d.`op` AS op, d.`entity_id` AS entity_id, d.`cnt` AS cnt, d.`channel` AS channel
             FROM `base_journal` j
             INNER JOIN `base_journal_detail` d ON d.`journal_id` = j.`id`
             WHERE j.`stream` = \'activity\' AND j.`user_id` = ?
               AND j.`created_at` >= FROM_UNIXTIME(?) AND j.`created_at` <= FROM_UNIXTIME(?)
             ORDER BY j.`created_at` ASC, j.`id` ASC
             LIMIT ' . $limit
        );
        $stTl->execute([$userId, $dayStart, $dayEnd]);

        $timeline = [];
        $prevTs = 0;
        foreach ($stTl->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $ts = (int)$r['ts'];
            $tid = (int)$r['target_id'];
            $op = (int)$r['op'];
            $eid = (int)$r['entity_id'];
            $ch = (int)$r['channel'];
            $tMeta = $targets[$tid] ?? ['module' => 'core', 'entity' => 'record'];
            $gapSec = $prevTs > 0 ? max(0, $ts - $prevTs) : 0;
            $prevTs = $ts;

            $timeline[] = [
                'id' => (int)$r['id'],
                'ts' => $ts,
                'time' => date('H:i:s', $ts),
                'gap_sec' => $gapSec,
                'module' => $tMeta['module'],
                'module_label' => ActivityTargets::moduleLabel($tMeta['module']),
                'entity' => $tMeta['entity'],
                'entity_label' => ActivityTargets::entityLabel($tMeta['entity']),
                'op' => $op,
                'op_code' => ActivityTargets::opCode($op),
                'op_label' => ActivityTargets::opLabel($op),
                'entity_id' => $eid,
                'url' => ActivityTargets::entityUrl($tMeta['module'], $tMeta['entity'], $eid),
                'cnt' => (int)$r['cnt'],
                'channel' => $ch,
                'channel_code' => ActivityTargets::channelCode($ch),
                'channel_label' => ActivityTargets::channelLabel($ch),
            ];
        }

        return [
            'user_id' => $userId,
            'user_name' => $userName,
            'date' => $date,
            'day' => $day,
            'hourly' => $hourly,
            'breakdown' => $breakdown,
            'timeline' => $timeline,
            'raw_retained_days' => ActivityConfig::rawTtlDays(),
        ];
    }

    /** @return array<string,int|float> */
    private static function emptyTotals(): array
    {
        return [
            'staff_cnt' => 0,
            'active_min' => 0,
            'active_hours' => 0.0,
            'clients_touched' => 0,
            'deals_touched' => 0,
            'calls_cnt' => 0,
            'creates_cnt' => 0,
            'updates_cnt' => 0,
            'views_cnt' => 0,
            'total_actions' => 0,
        ];
    }
}
