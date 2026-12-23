<?php
declare(strict_types=1);

/**
 * Baseline of one planning month: coefficients taken from the sums of a history window, plus the budget
 * articles of that month. Ratios come from the sums, not from an average of monthly ratios, so one odd
 * month cannot swing the price of a lead.
 */
final class PlannerBaseline
{
    public const KINDS = ['r12', 'prev'];

    /**
     * @param array<string,float> $manual values typed where a source is missing
     * @return array<string,mixed>
     */
    public static function build(string $ym, int $branchId, string $kind, string $profile, array $manual = []): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
            $ym = BudgetPlan::nextMonth();
        }
        if (!in_array($kind, self::KINDS, true)) {
            $kind = 'r12';
        }
        $cfg = PlannerConfig::values();
        if (!in_array($profile, ['services', 'generic'], true)) {
            $profile = $cfg['profile'];
        }
        if ($profile === 'services' && !ModuleManager::isEnabled('procedures')) {
            $profile = 'generic';
        }
        $months = self::months($kind, $branchId);
        $sum = [
            'ads' => 0.0, 'leads' => 0.0, 'clients_new' => 0.0, 'clients_repeat' => 0.0, 'clients_rebook' => 0.0,
            'services' => 0.0, 'visits' => 0.0, 'programs' => 0.0, 'cash' => 0.0, 'hours' => 0.0, 'timed' => 0.0,
            'shifts' => 0.0, 'visits_new' => 0.0, 'visits_repeat' => 0.0,
        ];
        $loadSum = ['hours' => 0.0, 'timed' => 0.0, 'visits' => 0.0, 'shifts' => 0.0, 'months' => 0];
        $dirs = [];
        $n = 0;
        $used = [];
        foreach ($months as $m) {
            $facts = BudgetIncomeFacts::collectMonth($m, $branchId);
            $met = is_array($facts['metrics'] ?? null) ? $facts['metrics'] : [];
            // A month before the business kept its books here is not a month of zero sales: it would drag every average down.
            if (self::metric($met, 'income_cash', 'amount') <= 0 && self::metric($met, 'services', 'amount') <= 0) {
                continue;
            }
            $used[] = $m;
            $sum['ads'] += self::metric($met, 'ads_spend', 'amount');
            $sum['leads'] += self::metric($met, 'leads', 'count');
            $sum['clients_new'] += self::metric($met, 'clients_new', 'count');
            $sum['clients_repeat'] += self::metric($met, 'clients_repeat', 'count');
            $sum['clients_rebook'] += self::metric($met, 'clients_rebook', 'count');
            $sum['programs'] += self::metric($met, 'programs', 'amount');
            $sum['cash'] += self::metric($met, 'income_cash', 'amount');
            if ($profile === 'services') {
                $sum['services'] += self::metric($met, 'services', 'amount');
                $sum['visits'] += self::metric($met, 'services', 'count');
                $sum['visits_new'] += self::metric($met, 'clients_new', 'visits');
                $sum['visits_repeat'] += self::metric($met, 'clients_repeat', 'visits');
                $by = BudgetIncomeFacts::servicesByDirection($m, $branchId);
                $sum['hours'] += (float)($by['hours'] ?? 0);
                $sum['timed'] += (float)($by['timed'] ?? 0);
                foreach ((array)($by['rows'] ?? []) as $row) {
                    $id = (int)($row['id'] ?? 0);
                    if (!isset($dirs[$id])) {
                        $dirs[$id] = ['id' => $id, 'name' => (string)($row['name'] ?? ('#' . $id)), 'amount' => 0.0, 'count' => 0.0];
                    }
                    $dirs[$id]['amount'] += (float)($row['amount'] ?? 0);
                    $dirs[$id]['count'] += (float)($row['count'] ?? 0);
                }
                $load = BudgetIncomeFacts::staffLoadPct($m, $branchId, $cfg['hours_per_shift']);
                $sum['shifts'] += (float)($load['shifts'] ?? 0);
                // Months with no shifts cannot define capacity. Load uses only the months that have a roster.
                if ((float)($load['shifts'] ?? 0) > 0) {
                    $loadSum['hours'] += (float)($by['hours'] ?? 0);
                    $loadSum['timed'] += (float)($by['timed'] ?? 0);
                    $loadSum['visits'] += (float)($by['count'] ?? 0);
                    $loadSum['shifts'] += (float)$load['shifts'];
                    $loadSum['months']++;
                }
            }
            $n++;
        }
        if ($n < 1) {
            $n = 1;
        }
        if ($used !== []) {
            $months = $used;
        }
        $avg = [];
        foreach ($sum as $k => $v) {
            $avg[$k] = $v / $n;
        }
        foreach ($manual as $k => $v) {
            if (isset($avg[$k]) && is_numeric($v)) {
                $avg[$k] = (float)$v;
            }
        }
        if ($profile === 'generic') {
            // No visit journal: buyers and orders are entered or taken from the client counts when they exist.
            if ($avg['visits'] <= 0) {
                $avg['visits'] = $avg['clients_new'] + $avg['clients_repeat'];
            }
            if ($avg['services'] <= 0) {
                $avg['services'] = $avg['cash'];
            }
        }
        $clients = $avg['clients_new'] + $avg['clients_repeat'];
        $cpl = $avg['leads'] > 0 ? $avg['ads'] / $avg['leads'] : 0.0;
        $conversion = $avg['leads'] > 0 ? $avg['clients_new'] / $avg['leads'] : 0.0;
        $rebookShare = $clients > 0 ? $avg['clients_rebook'] / $clients : 0.0;
        $extra = $avg['clients_rebook'] > 0 ? max(0.0, ($avg['visits'] - $clients) / $avg['clients_rebook']) : 0.0;
        // New and repeat clients come a different number of times: newcomers are examined, regulars come for one visit.
        $even = $clients > 0 ? $avg['visits'] / $clients : 0.0;
        $split = $avg['visits_new'] > 0 && $avg['clients_new'] > 0 && $avg['clients_repeat'] > 0
            && !isset($manual['visits']) && !isset($manual['clients_new']) && !isset($manual['clients_repeat']);
        $perNew = $split ? $avg['visits_new'] / $avg['clients_new'] : $even;
        $perRepeat = $split ? $avg['visits_repeat'] / $avg['clients_repeat'] : $even;
        $visitsOther = $split ? max(0.0, $avg['visits'] - $avg['visits_new'] - $avg['visits_repeat']) : 0.0;
        $checkBase = $profile === 'services' ? $avg['services'] : $avg['cash'];
        $check = $avg['visits'] > 0 ? $checkBase / $avg['visits'] : 0.0;
        $other = $avg['cash'] - $checkBase - $avg['programs'];
        $loadVisits = $loadSum['months'] > 0 ? $loadSum['visits'] / $loadSum['months'] : 0.0;
        $loadHours = $loadSum['months'] > 0 ? $loadSum['hours'] / $loadSum['months'] : 0.0;
        $loadTimed = $loadSum['months'] > 0 ? $loadSum['timed'] / $loadSum['months'] : 0.0;
        $hoursPerVisit = $loadVisits > 0 && $loadTimed >= 0.5 * $loadVisits
            ? $loadHours / $loadVisits
            : 0.0;
        $capacity = ($loadSum['months'] > 0 ? $loadSum['shifts'] / $loadSum['months'] : 0.0) * $cfg['hours_per_shift'];
        // Baseline load is measured on the roster months. The model then scales hours with planned visits,
        // so hours per visit are expressed against the same average visit count the funnel uses.
        if ($hoursPerVisit > 0 && $avg['visits'] > 0 && $loadVisits > 0) {
            $hoursPerVisit = $hoursPerVisit * ($loadVisits / $avg['visits']);
        }
        $load = $capacity > 0 && $hoursPerVisit > 0 ? 100.0 * ($avg['visits'] * $hoursPerVisit) / $capacity : null;

        $directions = [];
        $svcSum = 0.0;
        foreach ($dirs as $d) {
            $svcSum += (float)$d['amount'];
        }
        foreach ($dirs as $d) {
            $directions[] = [
                'id' => (int)$d['id'],
                'name' => (string)$d['name'],
                'amount' => round(((float)$d['amount']) / $n, 2),
                'count' => round(((float)$d['count']) / $n, 2),
                'share' => $svcSum > 0 ? ((float)$d['amount']) / $svcSum : 0.0,
            ];
        }
        usort($directions, static fn(array $a, array $b): int => $b['amount'] <=> $a['amount']);

        $articles = self::linkArticles(self::articles($ym, $branchId, $avg['cash'], $months), [
            'ads' => $avg['ads'], 'cash' => $avg['cash'], 'services' => $checkBase, 'visits' => $avg['visits'],
        ]);

        $base = [
            'v' => PlannerFormulas::VERSION,
            'ym' => $ym,
            'branch_id' => $branchId,
            'profile' => $profile,
            'base_kind' => $kind,
            'months' => $months,
            'months_n' => $n,
            'ads' => round($avg['ads'], 2),
            'leads' => round($avg['leads'], 2),
            'cpl' => round($cpl, 8),
            'clients_new' => round($avg['clients_new'], 2),
            'conversion' => round($conversion, 10),
            'clients_repeat' => round($avg['clients_repeat'], 2),
            'clients_rebook' => round($avg['clients_rebook'], 2),
            'rebook_share' => round($rebookShare, 10),
            'rebook_base' => round($rebookShare, 10),
            'extra_visits' => round($extra, 6),
            'visits_per_new' => round($perNew, 10),
            'visits_per_repeat' => round($perRepeat, 10),
            'visits_other' => round($visitsOther, 6),
            'visits' => round($avg['visits'], 2),
            'avg_check' => round($check, 8),
            'services' => round($checkBase, 2),
            'programs' => round($avg['programs'], 2),
            'other_cash' => round($other, 2),
            'cash' => round($avg['cash'], 2),
            'hours_per_visit' => round($hoursPerVisit, 8),
            'capacity_hours' => round($capacity, 2),
            'load_pct' => $load === null ? null : round($load, 2),
            'hours_reliable' => $hoursPerVisit > 0,
            'directions' => $directions,
            'articles' => $articles,
            'limit_pct' => $cfg['limit_pct'],
            'load_cap_pct' => $cfg['load_cap_pct'],
            'shift_pct' => BudgetSettings::variantShiftPct(),
            'sources' => [
                'leads' => ModuleManager::isEnabled('acquisition'),
                'procedures' => ModuleManager::isEnabled('procedures'),
                'programs' => ModuleManager::isEnabled('certificates'),
                'shifts' => ModuleManager::isEnabled('workweeks'),
            ],
        ];
        $payload = EventBus::emit('planner.model', ['base' => $base, 'profile' => $profile]);
        if (is_array($payload) && is_array($payload['base'] ?? null)) {
            $base = $payload['base'];
        }
        return $base;
    }

    /** @return list<string> */
    public static function months(string $kind, int $branchId): array
    {
        $all = BudgetAnalytics::months('r12', null, $branchId < 0 ? -1 : $branchId);
        if ($kind === 'prev') {
            return $all === [] ? [] : [$all[count($all) - 1]];
        }
        return $all;
    }

    /**
     * @param array<string,array<string,mixed>> $met
     */
    private static function metric(array $met, string $id, string $field): float
    {
        $row = $met[$id] ?? null;
        if (!is_array($row) || empty($row['available'])) {
            return 0.0;
        }
        return (float)($row[$field] ?? 0);
    }

    /**
     * Articles of the month plan when it exists, otherwise the averaged spend of the baseline months.
     *
     * @param list<string> $months
     * @return list<array<string,mixed>>
     */
    private static function articles(string $ym, int $branchId, float $cash, array $months): array
    {
        $planBranch = $branchId < 0 ? 0 : $branchId;
        $plan = BudgetPlan::find($ym, $planBranch);
        $byId = [];
        foreach (BudgetArticlesRepository::listAll(true) as $a) {
            $byId[(int)$a['id']] = $a;
        }
        $avgById = [];
        if ($plan === null) {
            $an = BudgetAnalytics::computeFor($months, 'r12', $planBranch);
            foreach ((array)($an['rows'] ?? []) as $row) {
                $avgById[(int)$row['article_id']] = $row;
            }
        }
        $layout = BudgetSheet::layout('month', array_values($byId));
        $rank = [];
        $i = 0;
        foreach ($layout['sections'] as $s) {
            $rank[(string)$s['key']] = $i++;
        }
        $keys = array_keys($rank);
        $out = [];
        foreach ($byId as $id => $a) {
            if ((string)$a['kind'] === 'rev') {
                continue;
            }
            if ($planBranch > 0 && (string)($a['scope'] ?? 'any') === 'network') {
                continue;
            }
            $line = is_array($plan['lines'][$id] ?? null) ? $plan['lines'][$id] : null;
            $behavior = (string)($a['behavior'] ?? 'var') === 'fixed' ? 'fixed' : 'var';
            if ($line !== null) {
                $mode = (string)($line['mode'] ?? 'pct') === 'amount' ? 'amount' : 'pct';
                $pct = (float)$line['pct'];
                $amount = (float)$line['amount'];
            } elseif (isset($avgById[$id])) {
                $mode = $behavior === 'fixed' ? 'amount' : 'pct';
                $amount = (float)$avgById[$id]['avg'];
                $pct = (float)$avgById[$id]['pct'];
            } else {
                $mode = $behavior === 'fixed' ? 'amount' : 'pct';
                $pct = 0.0;
                $amount = 0.0;
            }
            // The model measures every article on the baseline cash: a variable line keeps its percent,
            // a fixed line keeps its sum. The stored plan percent is of the plan target, which may differ.
            if ($cash > 0 && $behavior !== 'fixed' && $pct > 0) {
                $amount = $cash * $pct / 100.0;
            } elseif ($cash > 0 && $amount > 0) {
                $pct = 100.0 * $amount / $cash;
            } elseif ($cash > 0 && $pct > 0) {
                $amount = $cash * $pct / 100.0;
            }
            $section = BudgetSheet::sectionOf($a, $keys);
            $out[] = [
                'id' => $id,
                'code' => (string)$a['code'],
                'name' => (string)$a['name'],
                'kind' => (string)$a['kind'],
                'section' => $section,
                'section_label' => self::sectionLabel($layout, $section),
                'behavior' => $behavior,
                'ads' => ((int)($a['flag_mkt'] ?? 0) > 0 || (string)$a['kind'] === 'mkt'),
                'owner' => (string)$a['kind'] === 'own',
                'mode' => $mode,
                'pct' => round($pct, 4),
                'amount' => round($amount, 2),
                'sort' => (int)($a['sort'] ?? 0),
                'rank' => (int)($rank[$section] ?? 50),
            ];
        }
        usort($out, static function (array $a, array $b): int {
            if ($a['rank'] !== $b['rank']) {
                return $a['rank'] <=> $b['rank'];
            }
            if ($a['sort'] !== $b['sort']) {
                return $a['sort'] <=> $b['sort'];
            }
            return strcmp((string)$a['name'], (string)$b['name']);
        });
        return $out;
    }

    /**
     * What each article follows (PlannerFormulas `fund_links`) and its rate on the baseline.
     *
     * @param list<array<string,mixed>> $articles
     * @param array{ads:float,cash:float,services:float,visits:float} $drivers
     * @return list<array<string,mixed>>
     */
    public static function linkArticles(array $articles, array $drivers): array
    {
        $adsSum = 0.0;
        $adsN = 0;
        foreach ($articles as $i => $a) {
            $articles[$i]['hold'] = !empty($a['ads']) ? 'ads' : PlannerFormulas::fundHold($a);
            if (!empty($a['ads'])) {
                $adsSum += (float)$a['amount'];
                $adsN++;
            }
        }
        $payroll = array_filter($articles, static fn(array $a): bool => (string)$a['kind'] === 'fot' && $a['hold'] !== 'payroll');
        foreach ($articles as $i => $a) {
            $articles[$i]['ads_share'] = 0.0;
            $articles[$i]['payroll_of'] = [];
            if ($a['hold'] === 'ads') {
                // Several marketing articles share one advertising sum of the funnel.
                $share = $adsSum > 0 ? (float)$a['amount'] / $adsSum : 1.0 / $adsN;
                $articles[$i]['ads_share'] = $share;
                $articles[$i]['amount'] = round($drivers['ads'] * $share, 2);
            } elseif ($a['hold'] === 'payroll') {
                $same = array_filter($payroll, static fn(array $p): bool => $p['section'] === $a['section']);
                $of = $same !== [] ? $same : $payroll;
                $articles[$i]['payroll_of'] = array_values(array_map(static fn(array $p): int => (int)$p['id'], $of));
                $from = (float)array_sum(array_column($of, 'amount'));
                $articles[$i]['rate'] = $from > 0 ? (float)$a['amount'] / $from : 0.0;
                if ($from <= 0) {
                    $articles[$i]['hold'] = 'amount';
                }
            }
            $hold = (string)$articles[$i]['hold'];
            if (isset($drivers[$hold]) && $hold !== 'ads') {
                $articles[$i]['rate'] = $drivers[$hold] > 0 ? (float)$a['amount'] / $drivers[$hold] : 0.0;
            }
            $articles[$i]['rate'] = (float)($articles[$i]['rate'] ?? 0.0);
            $articles[$i]['pct'] = $drivers['cash'] > 0 ? round(100.0 * (float)$articles[$i]['amount'] / $drivers['cash'], 4) : 0.0;
        }
        return $articles;
    }

    /** @param array<string,mixed> $layout */
    private static function sectionLabel(array $layout, string $key): string
    {
        foreach ((array)($layout['sections'] ?? []) as $s) {
            if ((string)($s['key'] ?? '') === $key) {
                return (string)($s['label'] ?? $key);
            }
        }
        return $key;
    }

    /**
     * Fresh scenario state sitting on the baseline.
     *
     * @param array<string,mixed> $base
     * @return array<string,mixed>
     */
    public static function freshState(array $base): array
    {
        $drivers = [];
        foreach (PlannerFormulas::causes() as $c) {
            $drivers[$c] = (float)($base[$c] ?? 0);
        }
        $funds = [];
        foreach ((array)$base['articles'] as $a) {
            $funds[(string)$a['id']] = [
                'hold' => (string)$a['hold'],
                'rate' => (float)$a['rate'],
                'amount' => (float)$a['amount'],
            ];
        }
        $scenario = [
            'drivers' => $drivers,
            'funds' => $funds,
            'locks' => PlannerFormulas::defaultLocks(),
            'weights' => PlannerFormulas::defaultWeights(),
        ];
        return [
            'active' => 'base',
            'scenarios' => [
                'pess' => $scenario,
                'base' => $scenario,
                'opt' => $scenario,
            ],
        ];
    }
}
