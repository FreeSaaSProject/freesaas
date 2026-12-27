<?php
declare(strict_types=1);

/**
 * Formula and link constructor of the planner: the only place where the model is described.
 *
 *  - `causes`    what a person or a goal seek moves (default lock, weight in a goal seek, sign, ceiling);
 *  - `calc`      results, in calculation order, as text formulas over causes, earlier results and baseline numbers;
 *  - `relations` equations that can be solved for any of their members. `yield` says who gives way when a row
 *                is moved: the first member of the list that is not locked;
 *  - `fund_links` ordered rules «which article follows what»; the first match wins.
 *
 * Formulas are compiled here to postfix tokens. PHP (PlannerModel) and the browser (planner.js) run the same
 * tokens, so a formula is changed once. Other modules may change the definition through EventBus `planner.formulas`.
 */
final class PlannerFormulas
{
    /** Bump when the meaning of a saved draft changes: older drafts are rebuilt from history. */
    public const VERSION = 2;

    /** What an article may follow. `amount` keeps the sum. */
    public const HOLDS = ['amount', 'cash', 'services', 'visits', 'payroll'];

    /** @var array<string,mixed>|null */
    private static ?array $compiled = null;

    /** @return array<string,mixed> */
    public static function definition(): array
    {
        return [
            'causes' => [
                'cpl' => ['lock' => true, 'weight' => 0.5, 'sign' => -1, 'good' => 'down'],
                'leads' => ['lock' => false, 'weight' => 1.0, 'sign' => 1, 'good' => 'up'],
                'conversion' => ['lock' => true, 'weight' => 0.5, 'sign' => 1, 'good' => 'up', 'max' => 1.0],
                'clients_repeat' => ['lock' => false, 'weight' => 1.0, 'sign' => 1, 'good' => 'up'],
                'rebook_share' => ['lock' => false, 'weight' => 1.0, 'sign' => 1, 'good' => 'up', 'max' => 1.0],
                'avg_check' => ['lock' => true, 'weight' => 0.5, 'sign' => 1, 'good' => 'up'],
                'programs' => ['lock' => true, 'weight' => 0.5, 'sign' => 1, 'good' => 'up'],
            ],
            'calc' => [
                'ads' => ['formula' => 'leads * cpl', 'good' => 'down'],
                'clients_new' => ['formula' => 'leads * conversion', 'good' => 'up'],
                'clients' => ['formula' => 'clients_new + clients_repeat', 'good' => 'up'],
                'clients_rebook' => ['formula' => 'clients * rebook_share', 'good' => 'up'],
                'rebook_index' => ['formula' => '(1 + rebook_share * extra_visits) / (1 + rebook_base * extra_visits)', 'good' => 'up'],
                'visits_new' => ['formula' => 'clients_new * visits_per_new * rebook_index', 'good' => 'up'],
                'visits_repeat' => ['formula' => 'clients_repeat * visits_per_repeat * rebook_index', 'good' => 'up'],
                'visits' => ['formula' => 'visits_new + visits_repeat + visits_other', 'good' => 'up'],
                'services' => ['formula' => 'visits * avg_check', 'good' => 'up'],
                'cash' => ['formula' => 'services + programs + other_cash', 'good' => 'up'],
                'load_pct' => [
                    'formula' => '100 * visits * hours_per_visit / capacity_hours',
                    'requires' => ['hours_per_visit', 'capacity_hours'],
                    'good' => 'up',
                ],
            ],
            'relations' => [
                'advertising' => [
                    'solve' => ['ads' => 'leads * cpl', 'leads' => 'ads / cpl', 'cpl' => 'ads / leads'],
                    'yield' => [
                        'cpl' => ['leads', 'ads'],
                        'leads' => ['ads', 'cpl'],
                        'ads' => ['leads', 'cpl'],
                    ],
                ],
                'newcomers' => [
                    'solve' => ['clients_new' => 'leads * conversion', 'leads' => 'clients_new / conversion', 'conversion' => 'clients_new / leads'],
                    'yield' => [
                        'leads' => ['clients_new', 'conversion'],
                        'conversion' => ['clients_new', 'leads'],
                        'clients_new' => ['leads', 'conversion'],
                    ],
                ],
                'rebooking' => [
                    'solve' => ['clients_rebook' => 'clients * rebook_share', 'rebook_share' => 'clients_rebook / clients'],
                    'yield' => [
                        'rebook_share' => ['clients_rebook'],
                        'clients_rebook' => ['rebook_share'],
                    ],
                ],
            ],
            // Locks of results: only the members of a relation can be held. Profit is held while payouts are moved.
            'result_locks' => ['ads' => false, 'clients_new' => false, 'profit' => true],
            'fund_links' => [
                ['kind' => 'fot', 'match' => '/' . I18n::wordsRe('planner.words.insurance') . '|^INS/iu', 'hold' => 'payroll'],
                ['kind' => 'fot', 'behavior' => 'var', 'hold' => 'services'],
                ['behavior' => 'var', 'match' => '/' . I18n::wordsRe('planner.words.materials') . '/iu', 'hold' => 'visits'],
                ['behavior' => 'fixed', 'hold' => 'amount'],
                ['hold' => 'cash'],
            ],
            'presets' => [
                'leads' => ['leads'],
                'retention' => ['clients_repeat', 'rebook_share'],
                'price' => ['avg_check'],
                'mixed' => ['leads', 'clients_repeat', 'rebook_share', 'conversion', 'avg_check'],
            ],
        ];
    }

    /**
     * Definition with every formula turned into postfix tokens (`['n', 100]`, `['v', 'leads']`, `['o', '*']`).
     *
     * @return array<string,mixed>
     */
    public static function compiled(): array
    {
        if (self::$compiled !== null) {
            return self::$compiled;
        }
        $def = self::definition();
        $payload = EventBus::emit('planner.formulas', ['definition' => $def]);
        if (is_array($payload) && is_array($payload['definition'] ?? null)) {
            $def = $payload['definition'];
        }
        foreach ($def['calc'] as $id => $node) {
            $def['calc'][$id]['rpn'] = self::compile((string)$node['formula']);
        }
        foreach ($def['relations'] as $name => $rel) {
            foreach ($rel['solve'] as $var => $formula) {
                $def['relations'][$name]['rpn'][$var] = self::compile((string)$formula);
            }
        }
        $def['v'] = self::VERSION;
        return self::$compiled = $def;
    }

    /** @return list<string> */
    public static function causes(): array
    {
        return array_keys(self::compiled()['causes']);
    }

    /** @return array<string,bool> */
    public static function defaultLocks(): array
    {
        $def = self::compiled();
        $out = [];
        foreach ($def['causes'] as $id => $c) {
            $out[$id] = !empty($c['lock']);
        }
        foreach ($def['result_locks'] as $id => $on) {
            $out[$id] = (bool)$on;
        }
        return $out;
    }

    /** @return array<string,float> */
    public static function defaultWeights(): array
    {
        return array_map(static fn(array $c): float => (float)$c['weight'], self::compiled()['causes']);
    }

    /**
     * What an article follows, by the first matching rule.
     *
     * @param array{kind:string,behavior:string,code:string,name:string} $article
     */
    public static function fundHold(array $article): string
    {
        foreach (self::compiled()['fund_links'] as $rule) {
            if (isset($rule['kind']) && $rule['kind'] !== $article['kind']) {
                continue;
            }
            if (isset($rule['behavior']) && $rule['behavior'] !== $article['behavior']) {
                continue;
            }
            if (isset($rule['match']) && !preg_match($rule['match'], $article['code']) && !preg_match($rule['match'], $article['name'])) {
                continue;
            }
            return (string)$rule['hold'];
        }
        return 'cash';
    }

    /**
     * Shunting-yard: + - * / and brackets.
     *
     * @return list<array{0:string,1:string|float}>
     */
    public static function compile(string $formula): array
    {
        if (preg_replace('~\s+|\d+(?:\.\d+)?|[a-z_][a-z0-9_]*|[-+*/()]~i', '', $formula) !== '') {
            throw new InvalidArgumentException('planner formula: ' . $formula);
        }
        preg_match_all('~\d+(?:\.\d+)?|[a-z_][a-z0-9_]*|[-+*/()]~i', $formula, $m);
        $prec = ['+' => 1, '-' => 1, '*' => 2, '/' => 2];
        $out = [];
        $ops = [];
        foreach ($m[0] as $tok) {
            if (isset($prec[$tok])) {
                while ($ops !== [] && end($ops) !== '(' && $prec[end($ops)] >= $prec[$tok]) {
                    $out[] = ['o', array_pop($ops)];
                }
                $ops[] = $tok;
            } elseif ($tok === '(') {
                $ops[] = $tok;
            } elseif ($tok === ')') {
                while ($ops !== [] && end($ops) !== '(') {
                    $out[] = ['o', array_pop($ops)];
                }
                if (array_pop($ops) !== '(') {
                    throw new InvalidArgumentException('planner formula brackets: ' . $formula);
                }
            } else {
                $out[] = is_numeric($tok) ? ['n', (float)$tok] : ['v', $tok];
            }
        }
        while ($ops !== []) {
            $op = array_pop($ops);
            if ($op === '(') {
                throw new InvalidArgumentException('planner formula brackets: ' . $formula);
            }
            $out[] = ['o', $op];
        }
        return $out;
    }

    /**
     * @param list<array{0:string,1:string|float}> $rpn
     * @param array<string,mixed> $env
     */
    public static function run(array $rpn, array $env): ?float
    {
        $stack = [];
        foreach ($rpn as [$kind, $v]) {
            if ($kind === 'n') {
                $stack[] = (float)$v;
                continue;
            }
            if ($kind === 'v') {
                $x = $env[$v] ?? 0.0;
                $stack[] = is_numeric($x) ? (float)$x : 0.0;
                continue;
            }
            $b = array_pop($stack);
            $a = array_pop($stack);
            if ($a === null || $b === null || ($v === '/' && $b == 0.0)) {
                return null;
            }
            $stack[] = $v === '+' ? $a + $b : ($v === '-' ? $a - $b : ($v === '*' ? $a * $b : $a / $b));
        }
        return count($stack) === 1 ? $stack[0] : null;
    }
}
