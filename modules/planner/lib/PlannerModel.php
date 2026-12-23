<?php
declare(strict_types=1);

/**
 * Runs the model described by PlannerFormulas: forward calculation, moving one row, goal seek.
 * planner.js is the same runner in the browser; modules/planner/tests/parity.js compares both on moved scenarios.
 *
 * A lock holds a row against the model, not against the hand: the row a person moves always moves, unless every
 * row that could give way is locked.
 */
final class PlannerModel
{
    /**
     * @param array<string,mixed> $base
     * @param array<string,mixed> $scenario
     * @return array<string,mixed>
     */
    public static function evaluate(array $base, array $scenario): array
    {
        $env = self::compute($base, $scenario['drivers'] ?? []);
        $calc = self::funds($base, $scenario, $env);
        $def = PlannerFormulas::compiled();
        $values = [];
        foreach (array_merge(array_keys($def['causes']), array_keys($def['calc'])) as $id) {
            $values[$id] = $env[$id] === null ? null : round((float)$env[$id], in_array($id, ['conversion', 'rebook_share', 'rebook_index'], true) ? 6 : 2);
        }
        $values['owner'] = round($calc['owner'], 2);
        $values['profit'] = round($calc['profit'], 2);
        $directions = [];
        foreach ((array)($base['directions'] ?? []) as $dir) {
            $directions[] = [
                'id' => (int)$dir['id'],
                'name' => (string)$dir['name'],
                'amount' => round((float)$env['services'] * (float)$dir['share'], 2),
                'base_amount' => (float)$dir['amount'],
                'share' => (float)$dir['share'],
            ];
        }
        $cap = (float)($base['load_cap_pct'] ?? 90);
        return [
            'drivers' => array_intersect_key($env, $def['causes']),
            'values' => $values,
            'funds' => $calc['rows'],
            'directions' => $directions,
            'load_cap_pct' => $cap,
            'over_load' => $env['load_pct'] !== null && $env['load_pct'] > $cap + 0.05,
        ];
    }

    /**
     * Move one row. `fund:<article id>` and `owner` take rubles.
     *
     * @param array<string,mixed> $base
     * @param array<string,mixed> $scenario
     * @return array{scenario:array<string,mixed>,result:array<string,mixed>,note:string,ok:bool}
     */
    public static function drag(array $base, array $scenario, string $row, float $value): array
    {
        $scenario = self::normalize($base, $scenario);
        if ($row === 'owner') {
            return self::dragOwner($base, $scenario, $value);
        }
        if (str_starts_with($row, 'fund:')) {
            return self::dragFund($base, $scenario, (int)substr($row, 5), $value);
        }
        $def = PlannerFormulas::compiled();
        if (!isset($def['causes'][$row]) && !self::inRelation($row)) {
            return self::solve($base, $scenario, $row, $value);
        }
        $current = (float)(self::compute($base, $scenario['drivers'])[$row] ?? 0);
        $pushed = self::push($base, $scenario['drivers'], $scenario['locks'], $row, self::clamp($base, $row, $value, $current));
        if ($pushed['blocked'] !== null) {
            return self::answer($base, $scenario, t('planner.note.blocked', [
                'row' => t('planner.row.' . $row),
                'locks' => implode(', ', array_map(static fn(string $r): string => t('planner.row.' . $r), $pushed['blocked'])),
            ]), false);
        }
        $scenario['drivers'] = $pushed['drivers'];
        return self::answer($base, $scenario, '', true);
    }

    /**
     * Cash of the pessimistic / optimistic scenario: shift the baseline cash and solve with the current locks.
     *
     * @param array<string,mixed> $base
     * @param array<string,mixed> $scenario
     * @return array{scenario:array<string,mixed>,result:array<string,mixed>,note:string,ok:bool}
     */
    public static function fitCash(array $base, array $scenario, float $factor): array
    {
        return self::solve($base, self::normalize($base, $scenario), 'cash', (float)$base['cash'] * $factor);
    }

    /**
     * @param array<string,mixed> $base
     * @param array<string,mixed> $scenario
     * @return array<string,mixed>
     */
    public static function normalize(array $base, array $scenario): array
    {
        $src = PlannerBaseline::freshState($base)['scenarios']['base'];
        foreach (['drivers', 'weights'] as $part) {
            $in = is_array($scenario[$part] ?? null) ? $scenario[$part] : [];
            foreach (array_keys($src[$part]) as $c) {
                if (isset($in[$c]) && is_numeric($in[$c])) {
                    $src[$part][$c] = max(0.0, (float)$in[$c]);
                }
            }
        }
        $locks = is_array($scenario['locks'] ?? null) ? $scenario['locks'] : [];
        foreach (array_keys($src['locks']) as $k) {
            if (array_key_exists($k, $locks)) {
                $src['locks'][$k] = !empty($locks[$k]);
            }
        }
        $funds = is_array($scenario['funds'] ?? null) ? $scenario['funds'] : [];
        foreach ((array)$base['articles'] as $a) {
            $id = (string)$a['id'];
            $in = $funds[$id] ?? null;
            if (!is_array($in) || !empty($a['ads'])) {
                continue;
            }
            $hold = (string)($in['hold'] ?? '');
            if (in_array($hold, PlannerFormulas::HOLDS, true) && ($hold !== 'payroll' || ($a['payroll_of'] ?? []) !== [])) {
                if ($hold !== $src['funds'][$id]['hold'] && (float)($base[$hold] ?? 0) > 0) {
                    $src['funds'][$id]['rate'] = (float)$a['amount'] / (float)$base[$hold];
                }
                $src['funds'][$id]['hold'] = $hold;
            }
            foreach (['rate', 'amount'] as $k) {
                if (isset($in[$k]) && is_numeric($in[$k])) {
                    $src['funds'][$id][$k] = max(0.0, (float)$in[$k]);
                }
            }
        }
        return $src;
    }

    /**
     * Lock sets the screen offers: the named causes are released, the other causes are locked,
     * results are free to follow.
     *
     * @return array<string,array{locks:array<string,bool>,weights:array<string,float>}>
     */
    public static function presets(): array
    {
        $out = [];
        foreach (PlannerFormulas::compiled()['presets'] as $name => $free) {
            $locks = PlannerFormulas::defaultLocks();
            foreach (PlannerFormulas::causes() as $c) {
                $locks[$c] = !in_array($c, $free, true);
            }
            $out[$name] = ['locks' => $locks, 'weights' => PlannerFormulas::defaultWeights()];
        }
        return $out;
    }

    /**
     * Unrounded causes and results over the baseline numbers.
     *
     * @param array<string,mixed> $base
     * @param array<string,mixed> $drivers
     * @return array<string,mixed>
     */
    private static function compute(array $base, array $drivers): array
    {
        $def = PlannerFormulas::compiled();
        $env = $base;
        foreach ($def['causes'] as $id => $c) {
            $env[$id] = max(0.0, (float)($drivers[$id] ?? $base[$id] ?? 0));
        }
        foreach ($def['calc'] as $id => $node) {
            foreach ((array)($node['requires'] ?? []) as $need) {
                if ((float)($env[$need] ?? 0) <= 0) {
                    $env[$id] = null;
                    continue 2;
                }
            }
            $env[$id] = PlannerFormulas::run($node['rpn'], $env) ?? 0.0;
        }
        return $env;
    }

    /**
     * Articles: the sum itself, or a rate of what the article follows. Contributions follow the payroll articles
     * of their section, so they are counted after them.
     *
     * @param array<string,mixed> $base
     * @param array<string,mixed> $scenario
     * @param array<string,mixed> $env
     * @return array{rows:list<array<string,mixed>>,owner:float,profit:float}
     */
    private static function funds(array $base, array $scenario, array $env): array
    {
        $amounts = [];
        $holds = [];
        $articles = (array)($base['articles'] ?? []);
        foreach ([false, true] as $second) {
            foreach ($articles as $a) {
                $id = (string)$a['id'];
                $f = $scenario['funds'][$id] ?? $a;
                $hold = !empty($a['ads']) ? 'ads' : (string)$f['hold'];
                if (($hold === 'payroll') !== $second) {
                    continue;
                }
                $holds[$id] = $hold;
                if ($hold === 'ads') {
                    $amounts[$id] = (float)$env['ads'] * (float)$a['ads_share'];
                } elseif ($hold === 'amount') {
                    $amounts[$id] = (float)$f['amount'];
                } else {
                    $amounts[$id] = (float)$f['rate'] * self::follows($a, $hold, $env, $amounts);
                }
            }
        }
        $cash = (float)$env['cash'];
        $rows = [];
        $cost = 0.0;
        $owner = 0.0;
        foreach ($articles as $a) {
            $id = (string)$a['id'];
            $amount = round($amounts[$id], 2);
            $cost += $amount;
            $owner += !empty($a['owner']) ? $amount : 0.0;
            $rows[] = [
                'id' => (int)$a['id'],
                'name' => (string)$a['name'],
                'section' => (string)$a['section'],
                'section_label' => (string)($a['section_label'] ?? ''),
                'ads' => !empty($a['ads']),
                'owner' => !empty($a['owner']),
                'payroll' => ($a['payroll_of'] ?? []) !== [],
                'hold' => $holds[$id],
                'pct' => $cash > 0 ? round(100.0 * $amount / $cash, 2) : 0.0,
                'amount' => $amount,
                'base_amount' => (float)$a['amount'],
            ];
        }
        return ['rows' => $rows, 'owner' => $owner, 'profit' => $cash - $cost];
    }

    /**
     * @param array<string,mixed> $article
     * @param array<string,mixed> $env
     * @param array<string,float> $amounts
     */
    private static function follows(array $article, string $hold, array $env, array $amounts): float
    {
        if ($hold !== 'payroll') {
            return (float)($env[$hold] ?? 0);
        }
        $sum = 0.0;
        foreach ((array)($article['payroll_of'] ?? []) as $id) {
            $sum += $amounts[(string)$id] ?? 0.0;
        }
        return $sum;
    }

    /**
     * Set a row and let the relations it belongs to give way, step by step. `blocked` names the locked rows
     * that would have to move.
     *
     * @param array<string,mixed> $base
     * @param array<string,float> $drivers
     * @param array<string,bool> $locks
     * @return array{drivers:array<string,float>,blocked:list<string>|null}
     */
    private static function push(array $base, array $drivers, array $locks, string $row, float $value): array
    {
        $def = PlannerFormulas::compiled();
        $env = self::compute($base, $drivers);
        $env[$row] = $value;
        $next = $drivers;
        if (isset($def['causes'][$row])) {
            $next[$row] = $value;
        }
        $moved = [$row => true];
        $used = [];
        $queue = [$row];
        while ($queue !== []) {
            $var = array_shift($queue);
            foreach ($def['relations'] as $name => $rel) {
                if (isset($used[$name]) || !isset($rel['yield'][$var])) {
                    continue;
                }
                $used[$name] = true;
                $gave = false;
                foreach ($rel['yield'][$var] as $g) {
                    if (!empty($locks[$g]) || isset($moved[$g])) {
                        continue;
                    }
                    $v = PlannerFormulas::run($rel['rpn'][$g], $env);
                    if ($v === null || (isset($def['causes'][$g]['max']) && $v > (float)$def['causes'][$g]['max'] + 1e-9)) {
                        continue;
                    }
                    $env[$g] = $v;
                    $moved[$g] = true;
                    if (isset($def['causes'][$g])) {
                        $next[$g] = $v;
                    }
                    $queue[] = $g;
                    $gave = true;
                    break;
                }
                if (!$gave) {
                    return ['drivers' => $drivers, 'blocked' => array_values($rel['yield'][$var])];
                }
            }
        }
        return ['drivers' => $next, 'blocked' => null];
    }

    private static function inRelation(string $row): bool
    {
        foreach (PlannerFormulas::compiled()['relations'] as $rel) {
            if (isset($rel['yield'][$row])) {
                return true;
            }
        }
        return false;
    }

    /**
     * A typed value may leave the slider corridor. Only the physical ceiling stays (a share cannot pass 100%).
     *
     * @param array<string,mixed> $base
     */
    private static function clamp(array $base, string $row, float $value, float $current): float
    {
        unset($base, $current);
        $value = max(0.0, $value);
        $max = PlannerFormulas::compiled()['causes'][$row]['max'] ?? null;
        return $max !== null ? min((float)$max, $value) : $value;
    }

    /**
     * @param array<string,mixed> $base
     * @param array<string,mixed> $scenario
     * @return array{scenario:array<string,mixed>,result:array<string,mixed>,note:string,ok:bool}
     */
    private static function answer(array $base, array $scenario, string $note, bool $ok): array
    {
        $result = self::evaluate($base, $scenario);
        if ($note === '' && $result['over_load']) {
            $note = self::capNote($base, $result);
            $ok = false;
        }
        return ['scenario' => $scenario, 'result' => $result, 'note' => $note, 'ok' => $ok];
    }

    /**
     * @param array<string,mixed> $base
     * @param array<string,mixed> $result
     */
    private static function capNote(array $base, array $result): string
    {
        return t('planner.note.load_cap', [
            'pct' => (string)round((float)$result['values']['load_pct']),
            'cap' => (string)round((float)$base['load_cap_pct']),
        ]);
    }

    /**
     * @param array<string,mixed> $base
     * @param array<string,mixed> $scenario
     * @return array{scenario:array<string,mixed>,result:array<string,mixed>,note:string,ok:bool}
     */
    private static function dragFund(array $base, array $scenario, int $articleId, float $value): array
    {
        $value = max(0.0, $value);
        foreach ((array)$base['articles'] as $a) {
            if ((int)$a['id'] !== $articleId) {
                continue;
            }
            if (!empty($a['ads'])) {
                return self::drag($base, $scenario, 'ads', (float)$a['ads_share'] > 0 ? $value / (float)$a['ads_share'] : 0.0);
            }
            if (!empty($a['owner'])) {
                $before = self::evaluate($base, $scenario);
                $now = 0.0;
                foreach ($before['funds'] as $f) {
                    $now = $f['id'] === $articleId ? $f['amount'] : $now;
                }
                return self::dragOwner($base, $scenario, (float)$before['values']['owner'] - $now + $value, $articleId);
            }
            $id = (string)$articleId;
            $hold = $scenario['funds'][$id]['hold'];
            if ($hold !== 'amount') {
                $amounts = [];
                foreach (self::evaluate($base, $scenario)['funds'] as $f) {
                    $amounts[(string)$f['id']] = (float)$f['amount'];
                }
                $from = self::follows($a, $hold, self::compute($base, $scenario['drivers']), $amounts);
                if ($from > 0) {
                    $scenario['funds'][$id]['rate'] = $value / $from;
                }
            }
            $scenario['funds'][$id]['amount'] = $value;
            return self::answer($base, $scenario, '', true);
        }
        return self::answer($base, $scenario, t('planner.note.unknown'), false);
    }

    /**
     * Payouts to the owners. The sum is pinned; while the profit is locked the funnel is moved so that the
     * profit stays, otherwise the payout is taken from the profit.
     *
     * @param array<string,mixed> $base
     * @param array<string,mixed> $scenario
     * @return array{scenario:array<string,mixed>,result:array<string,mixed>,note:string,ok:bool}
     */
    private static function dragOwner(array $base, array $scenario, float $total, int $onlyId = 0): array
    {
        $before = self::evaluate($base, $scenario);
        $rows = array_values(array_filter($before['funds'], static fn(array $f): bool => $f['owner']));
        if ($rows === []) {
            return self::answer($base, $scenario, t('planner.note.unknown'), false);
        }
        $sum = (float)$before['values']['owner'];
        $total = max(0.0, $total);
        foreach ($rows as $f) {
            $id = (string)$f['id'];
            if ($onlyId > 0) {
                $amount = $f['id'] === $onlyId ? $total - ($sum - $f['amount']) : $f['amount'];
            } else {
                $amount = $sum > 0 ? $total * $f['amount'] / $sum : $total / count($rows);
            }
            $scenario['funds'][$id]['hold'] = 'amount';
            $scenario['funds'][$id]['amount'] = max(0.0, $amount);
        }
        if (empty($scenario['locks']['profit'])) {
            return self::answer($base, $scenario, '', true);
        }
        return self::solve($base, $scenario, 'profit', (float)$before['values']['profit']);
    }

    /**
     * Goal seek: one shared step of the free causes, each by its weight. A cause takes part only when it is not
     * held by a lock and when its growth helps the goal, so leads that cost more than they bring are never
     * used to raise the profit.
     *
     * @param array<string,mixed> $base
     * @param array<string,mixed> $scenario
     * @return array{scenario:array<string,mixed>,result:array<string,mixed>,note:string,ok:bool}
     */
    private static function solve(array $base, array $scenario, string $row, float $target): array
    {
        $def = PlannerFormulas::compiled();
        $metric = static function (array $drivers) use ($base, $scenario, $row): ?float {
            $env = self::compute($base, $drivers);
            if ($row === 'profit') {
                return self::funds($base, $scenario, $env)['profit'];
            }
            return isset($env[$row]) ? (float)$env[$row] : null;
        };
        $origin = $scenario['drivers'];
        $start = isset($def['calc'][$row]) || $row === 'profit' ? $metric($origin) : null;
        if ($start === null) {
            return self::answer($base, $scenario, t('planner.note.unknown'), false);
        }

        $free = [];
        $open = 0;
        $loss = null;
        foreach ($def['causes'] as $c => $node) {
            $w = (float)($scenario['weights'][$c] ?? 0);
            $now = (float)$origin[$c];
            if (!empty($scenario['locks'][$c]) || $w <= 0 || $now <= 0) {
                continue;
            }
            $sign = (int)$node['sign'];
            $probe = self::push($base, $origin, $scenario['locks'], $c, $now * (1.0 + $sign * 0.001));
            if ($probe['blocked'] !== null) {
                continue;
            }
            $open++;
            $gain = (float)$metric($probe['drivers']) - $start;
            if ($gain > 1e-7) {
                $free[$c] = $w * $sign;
            } elseif ($c === 'leads' && $gain < 0) {
                $loss = $gain / ($now * 0.001);
            }
        }
        if ($free === []) {
            if ($loss !== null) {
                $cpl = (float)$origin['cpl'];
                return self::answer($base, $scenario, t('planner.note.lead_loss', [
                    'price' => (string)round($cpl),
                    'margin' => (string)round($cpl + $loss),
                ]), false);
            }
            return self::answer($base, $scenario, t($open > 0 ? 'planner.note.no_lever' : 'planner.note.all_locked'), false);
        }

        $apply = static function (float $t) use ($base, $scenario, $origin, $free): array {
            $next = $origin;
            foreach ($free as $c => $w) {
                $now = (float)$next[$c];
                $pushed = self::push($base, $next, $scenario['locks'], $c, self::clamp($base, $c, $now * (1.0 + $t * $w), $now));
                $next = $pushed['drivers'];
            }
            return $next;
        };
        // Start inside the slider corridor, then double until the goal is crossed or the causes stop moving.
        $reach = (((float)($base['limit_pct'] ?? 30)) / 100.0) * 2.0 / min(array_map('abs', $free)) + 0.1;
        $dir = $target >= $start ? 1.0 : -1.0;
        $end = (float)$metric($apply($dir * $reach));
        for ($i = 0; $i < 16 && ($target - $end) * $dir > 0.0; $i++) {
            $reach *= 2.0;
            $next = (float)$metric($apply($dir * $reach));
            if (abs($next - $end) < 1e-6) {
                $end = $next;
                break;
            }
            $end = $next;
        }
        $find = static function (callable $value, float $goal) use ($apply, $reach, $dir): float {
            if (($goal - (float)$value($apply($dir * $reach))) * $dir >= 0) {
                return $dir * $reach;
            }
            $lo = 0.0;
            $hi = $reach;
            for ($i = 0; $i < 50; $i++) {
                $mid = ($lo + $hi) / 2.0;
                if (($goal - (float)$value($apply($dir * $mid))) * $dir > 0) {
                    $lo = $mid;
                } else {
                    $hi = $mid;
                }
            }
            return $dir * ($lo + $hi) / 2.0;
        };
        $t = $find($metric, $target);
        $note = '';
        $load = static fn(array $drivers): ?float => self::compute($base, $drivers)['load_pct'];
        $cap = (float)($base['load_cap_pct'] ?? 90);
        if ($dir > 0 && (float)($load($apply($t)) ?? 0) > $cap + 0.05) {
            $note = t('planner.note.load_cap', ['pct' => (string)round((float)$load($apply($t))), 'cap' => (string)round($cap)]);
            $t = (float)$load($origin) >= $cap ? 0.0 : $find($load, $cap);
        }
        $scenario['drivers'] = $apply($t);
        $got = (float)$metric($scenario['drivers']);
        $ok = abs($got - $target) <= max(0.01, abs($target) * 0.0005);
        if (!$ok && $note === '') {
            $stuck = array_map(static fn(string $c): string => t('planner.row.' . $c), array_keys($free));
            $note = t('planner.note.unreachable', [
                'row' => t('planner.row.' . $row),
                'value' => number_format($got, 0, '.', ' '),
                'limit' => implode(', ', $stuck),
            ]);
        }
        return self::answer($base, $scenario, $note, $ok);
    }
}
