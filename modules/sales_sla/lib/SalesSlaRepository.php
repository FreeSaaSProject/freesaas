<?php
declare(strict_types=1);

/**
 * Sales-control KPIs over CRM deals (read-only, no Bitrix). Optional CRM tables are probed:
 * notes / communications / activities missing → the metric degrades instead of failing.
 */
final class SalesSlaRepository
{
    /** Deals sampled for the first-touch metric (guards the correlated subqueries). */
    public const FIRST_TOUCH_LIMIT = 5000;

    public static function ready(): bool
    {
        return Database::tableExists('base_crm_deals') && Database::tableExists('base_crm_stages');
    }

    /**
     * Distinct responsible ids across all deals (filter-selector source; ignores period).
     *
     * @return list<int>
     */
    public static function responsibleIds(): array
    {
        if (!self::ready()) {
            return [];
        }
        $rows = Database::pdo()->query(
            'SELECT DISTINCT responsible_user_id FROM base_crm_deals WHERE responsible_user_id > 0'
        )->fetchAll(PDO::FETCH_COLUMN) ?: [];

        return array_map('intval', $rows);
    }

    /**
     * @param int $userId 0 = whole team
     * @return array<string,mixed>
     */
    public static function report(int $fromTs, int $toTs, int $userId, int $slaHours, int $now): array
    {
        $report = [
            'new_deals' => 0,
            'by_source' => [],
            'first_touch' => self::emptyFirstTouch($slaHours),
            'overdue' => null,
            'conversion' => ['won' => 0, 'lost' => 0, 'open' => 0, 'closed' => 0, 'win_rate_closed' => null, 'win_rate_all' => null],
            'by_pipeline' => [],
        ];
        if (!self::ready() || $toTs <= $fromTs) {
            return $report;
        }
        $pdo = Database::pdo();
        $where = 'd.created_at >= ? AND d.created_at < ?';
        $params = [$fromTs, $toTs];
        if ($userId > 0) {
            $where .= ' AND d.responsible_user_id = ?';
            $params[] = $userId;
        }

        $st = $pdo->prepare("SELECT COUNT(*) FROM base_crm_deals d WHERE $where");
        $st->execute($params);
        $report['new_deals'] = (int)$st->fetchColumn();

        $st = $pdo->prepare(
            "SELECT d.source AS source, COUNT(*) AS cnt FROM base_crm_deals d
             WHERE $where GROUP BY d.source ORDER BY cnt DESC LIMIT 10"
        );
        $st->execute($params);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $report['by_source'][] = ['source' => (string)$r['source'], 'count' => (int)$r['cnt']];
        }

        $report['conversion'] = self::conversion($where, $params, $report['by_pipeline']);
        $report['first_touch'] = self::firstTouch($where, $params, $slaHours, $now);
        $report['overdue'] = self::overdueActivities($userId, $now);

        return $report;
    }

    /** @return array<string,mixed> */
    private static function emptyFirstTouch(int $slaHours): array
    {
        return [
            'sla_hours' => $slaHours,
            'measured' => 0,
            'truncated' => false,
            'touched' => 0,
            'within_sla' => 0,
            'within_pct' => null,
            'avg_hours' => null,
            'median_hours' => null,
            'untouched' => 0,
            'breached_open' => 0,
            'sources' => [],
        ];
    }

    /**
     * @param list<mixed> $params
     * @param list<array<string,mixed>> $byPipeline filled by reference
     * @return array<string,mixed>
     */
    private static function conversion(string $where, array $params, array &$byPipeline): array
    {
        $st = Database::pdo()->prepare(
            "SELECT d.pipeline_id AS pipeline_id, COALESCE(s.semantic, 'P') AS semantic, COUNT(*) AS cnt
             FROM base_crm_deals d
             LEFT JOIN base_crm_stages s ON s.id = d.stage_id
             WHERE $where GROUP BY d.pipeline_id, COALESCE(s.semantic, 'P')"
        );
        $st->execute($params);
        $tot = ['S' => 0, 'F' => 0, 'P' => 0];
        $pipes = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $sem = (string)$r['semantic'];
            $sem = ($sem === 'S' || $sem === 'F') ? $sem : 'P';
            $n = (int)$r['cnt'];
            $pid = (int)$r['pipeline_id'];
            $tot[$sem] += $n;
            $pipes[$pid] ??= ['S' => 0, 'F' => 0, 'P' => 0];
            $pipes[$pid][$sem] += $n;
        }

        $names = [];
        if ($pipes !== [] && Database::tableExists('base_crm_pipelines')) {
            $in = implode(',', array_map('intval', array_keys($pipes)));
            foreach (Database::pdo()->query("SELECT id, name FROM base_crm_pipelines WHERE id IN ($in)")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $names[(int)$r['id']] = (string)$r['name'];
            }
        }
        foreach ($pipes as $pid => $c) {
            $byPipeline[] = [
                'pipeline_id' => $pid,
                'name' => $names[$pid] ?? ('#' . $pid),
                'total' => $c['S'] + $c['F'] + $c['P'],
                'won' => $c['S'],
                'lost' => $c['F'],
                'open' => $c['P'],
                'win_rate_closed' => self::pct($c['S'], $c['S'] + $c['F']),
            ];
        }
        usort($byPipeline, static fn(array $a, array $b): int => $b['total'] <=> $a['total']);

        $closed = $tot['S'] + $tot['F'];
        $all = $closed + $tot['P'];

        return [
            'won' => $tot['S'],
            'lost' => $tot['F'],
            'open' => $tot['P'],
            'closed' => $closed,
            'win_rate_closed' => self::pct($tot['S'], $closed),
            'win_rate_all' => self::pct($tot['S'], $all),
        ];
    }

    /**
     * Hours from deal creation to the first touch: note, outbound communication or completed activity.
     *
     * @param list<mixed> $params
     * @return array<string,mixed>
     */
    private static function firstTouch(string $where, array $params, int $slaHours, int $now): array
    {
        $res = self::emptyFirstTouch($slaHours);
        $parts = [];
        if (Database::tableExists('base_crm_notes')) {
            $parts[] = "(SELECT MIN(n.created_at) FROM base_crm_notes n
                         WHERE n.entity = 'deal' AND n.entity_id = d.id AND n.created_at >= d.created_at)";
        }
        if (Database::tableExists('base_crm_communications')) {
            $parts[] = "(SELECT MIN(c.created_at) FROM base_crm_communications c
                         WHERE c.deal_id = d.id AND c.direction = 'out' AND c.created_at >= d.created_at)";
        }
        if (Database::tableExists('base_crm_activities')) {
            $parts[] = '(SELECT MIN(a.done_at) FROM base_crm_activities a
                         WHERE a.deal_id = d.id AND a.done_at > 0 AND a.done_at >= d.created_at)';
        }
        $cols = '';
        foreach ($parts as $i => $sql) {
            $cols .= ', ' . $sql . ' AS t' . $i;
        }
        $limit = self::FIRST_TOUCH_LIMIT + 1;
        $st = Database::pdo()->prepare(
            "SELECT d.id AS id, d.created_at AS created_at, d.source AS source$cols
             FROM base_crm_deals d WHERE $where ORDER BY d.id DESC LIMIT $limit"
        );
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (count($rows) > self::FIRST_TOUCH_LIMIT) {
            $rows = array_slice($rows, 0, self::FIRST_TOUCH_LIMIT);
            $res['truncated'] = true;
        }

        $slaSec = $slaHours * 3600;
        $hours = [];
        $bySource = [];
        foreach ($rows as $r) {
            $created = (int)$r['created_at'];
            $first = 0;
            foreach (array_keys($parts) as $i) {
                $t = (int)($r['t' . $i] ?? 0);
                if ($t > 0 && ($first === 0 || $t < $first)) {
                    $first = $t;
                }
            }
            $res['measured']++;
            $src = (string)$r['source'];
            $bySource[$src] ??= ['source' => $src, 'measured' => 0, 'within_sla' => 0];
            $bySource[$src]['measured']++;
            if ($first > 0) {
                $res['touched']++;
                $delta = max(0, $first - $created);
                $hours[] = $delta / 3600;
                if ($delta <= $slaSec) {
                    $res['within_sla']++;
                    $bySource[$src]['within_sla']++;
                }
            } else {
                $res['untouched']++;
                if ($now - $created > $slaSec) {
                    $res['breached_open']++;
                }
            }
        }
        if ($hours !== []) {
            sort($hours);
            $res['avg_hours'] = round(array_sum($hours) / count($hours), 1);
            $mid = intdiv(count($hours), 2);
            $res['median_hours'] = round(
                count($hours) % 2 === 1 ? $hours[$mid] : ($hours[$mid - 1] + $hours[$mid]) / 2,
                1
            );
        }
        $res['within_pct'] = self::pct($res['within_sla'], $res['measured']);
        uasort($bySource, static fn(array $a, array $b): int => $b['measured'] <=> $a['measured']);
        $res['sources'] = array_slice(array_values($bySource), 0, 10);

        return $res;
    }

    /** Open activities past their due time (snapshot at $now, not period-bound); null without the table. */
    private static function overdueActivities(int $userId, int $now): ?int
    {
        if (!Database::tableExists('base_crm_activities')) {
            return null;
        }
        $sql = 'SELECT COUNT(*) FROM base_crm_activities WHERE done_at = 0 AND due_at > 0 AND due_at < ?';
        $params = [$now];
        if ($userId > 0) {
            $sql .= ' AND responsible_user_id = ?';
            $params[] = $userId;
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);

        return (int)$st->fetchColumn();
    }

    private static function pct(int $part, int $whole): ?float
    {
        return $whole > 0 ? round($part * 100 / $whole, 1) : null;
    }
}
