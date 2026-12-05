<?php
declare(strict_types=1);

/**
 * Registry of income-planning metrics. Built-in metrics live here; owner modules (or an industry profile) add or
 * relabel metrics through `budget.income.metrics`. A metric:
 *   id            neutral id (`services`, `clients_new`, …) or a line family (`staff:*`, `sg:*`, `good:*`, `cat:*`)
 *   label_key     i18n key of the label
 *   kind          money | funnel | ops | bridge | staff | sg | good | cat
 *   has_amount / has_count   what the plan and the fact carry
 *   derived       plan is rebuilt from the specialist × service lines, never edited directly
 *   editable      may be edited as one cell (default: plannable and not derived)
 *   plannable     has a plan line at all (bridge metrics are fact-only)
 *   branch_scoped the fact can be split by branch; otherwise a branch shows no fact (network level only)
 *   module        owner module; `active` = the owner is enabled (an inactive metric keeps its saved plan)
 *   collector     callable(array $ctx): array{available:bool,amount:float,count:float,...} (families: list of rows)
 *   link          callable(string $metricId, string $from, string $to, int $branchId): string
 *   pattern       families only: regex of the line ids
 *   requires      derived metrics: ids the plan is computed from; `a|b` = either one is enough. When none of them is
 *                 planned (see below) the derived metric is hidden as well
 *
 * Which metrics are planned is configurable (settings `income_metrics_off`, `income_staff_detail`,
 * `income_goods_detail`; all overridable by `budget.settings.resolve`). A switched-off metric is hidden from the
 * catalog, the plan matrix, the facts collector and the agent payload; its stored plan lines stay in the database
 * (see BudgetIncomePlansRepository) and come back when it is switched on again.
 */
final class BudgetIncomeMetrics
{
    /** Why a metric is not planned: switched off by the user / by the detail mode / a source it needs is off. */
    public const OFF = 'off';
    public const OFF_MODE = 'mode';
    public const OFF_REQUIRES = 'requires';

    /** @var list<array<string,mixed>>|null registry as the owners declared it (normalized) */
    private static ?array $registry = null;

    /** @var list<array<string,mixed>>|null registry with the planning flags of the current settings */
    private static ?array $view = null;

    /** @var array<string,array<string,mixed>>|null every entry by id */
    private static ?array $byIdAll = null;

    /** @var array<string,string> registry id => '' (planned) | off reason */
    private static array $reasons = [];

    /** @var array{off:array<string,bool>,staff:string,goods:string}|null */
    private static ?array $settings = null;

    /** Drop the memoized registry and settings (tests, after a settings save or enabling a module). */
    public static function flush(): void
    {
        self::$registry = null;
        self::$view = null;
        self::$byIdAll = null;
        self::$reasons = [];
        self::$settings = null;
    }

    /**
     * Every registered metric and line family that is planned, in display order. With `$withDisabled` also the
     * switched-off ones (flag `enabled`, reason `off_reason`: off|mode|requires).
     *
     * @return list<array{id:string,label_key:string,kind:string,has_count:bool,has_amount:bool,derived:bool,
     *   editable:bool,plannable:bool,branch_scoped:bool,module:string,active:bool,collector:?callable,link:?callable,
     *   pattern:string,family:bool,requires:list<string>,enabled:bool,off_reason:string}>
     */
    public static function all(bool $withDisabled = false): array
    {
        $view = self::view();
        if ($withDisabled) {
            return $view;
        }
        return array_values(array_filter($view, static fn(array $m): bool => $m['enabled']));
    }

    /**
     * Plain metrics (no line families) that are planned, in display order.
     *
     * @return list<array<string,mixed>>
     */
    public static function catalog(bool $withDisabled = false): array
    {
        $out = [];
        foreach (self::all($withDisabled) as $m) {
            if (!$m['family']) {
                $out[] = $m;
            }
        }
        return $out;
    }

    /** @return list<array<string,mixed>> line families (`staff:*`, `sg:*`, …) that are planned */
    public static function families(bool $withDisabled = false): array
    {
        $out = [];
        foreach (self::all($withDisabled) as $m) {
            if ($m['family']) {
                $out[] = $m;
            }
        }
        return $out;
    }

    /** @return array<string,array<string,mixed>> planned plain metrics and families by id (`sg:*` for a family) */
    public static function byId(): array
    {
        $out = [];
        foreach (self::all() as $m) {
            $out[$m['id']] = $m;
        }
        return $out;
    }

    /** @return list<string> ids of every registered metric and family (also the switched-off ones) */
    public static function knownIds(): array
    {
        return array_map(static fn(array $m): string => (string)$m['id'], self::registry());
    }

    /**
     * Metric of a line id: the plain metric, or the family whose pattern matches (`sg:5:12` → `sg:*`). Also finds
     * switched-off metrics (check `enabled`); `staff:*` carries the flags of the current `income_staff_detail`.
     */
    public static function match(string $metricId): ?array
    {
        $metricId = trim($metricId);
        if ($metricId === '') {
            return null;
        }
        if (self::$byIdAll === null) {
            self::$byIdAll = [];
            foreach (self::view() as $m) {
                self::$byIdAll[$m['id']] = $m;
            }
        }
        $by = self::$byIdAll;
        // Exact id: plain metric (`services`) or the family key itself (`staff:*` / `sg:*` / …).
        // Families used to be skipped here, so isEnabled('staff:*') always returned false and the
        // income view hid the whole specialist block even when weekMatrix had rows.
        if (isset($by[$metricId])) {
            return $by[$metricId];
        }
        foreach ($by as $f) {
            if ($f['family'] && $f['pattern'] !== '' && @preg_match($f['pattern'], $metricId) === 1) {
                return $f;
            }
        }
        return null;
    }

    /** A known metric / line id that is planned (not switched off, its sources are planned). */
    public static function isEnabled(string $metricId): bool
    {
        $m = self::match($metricId);
        return $m !== null && $m['enabled'];
    }

    /** A known metric / line id that is switched off: its stored lines are hidden. Unknown ids are not «off». */
    public static function isOff(string $metricId): bool
    {
        $m = self::match($metricId);
        return $m !== null && !$m['enabled'];
    }

    public static function isDerived(string $metricId): bool
    {
        $m = self::match($metricId);
        return $m !== null && $m['derived'];
    }

    public static function isEditable(string $metricId): bool
    {
        $m = self::match($metricId);
        return $m !== null && $m['enabled'] && $m['editable'];
    }

    /** A line id that may be stored in a plan (known, plannable, planned). */
    public static function isPlannable(string $metricId): bool
    {
        $m = self::match($metricId);
        return $m !== null && $m['plannable'] && $m['enabled'];
    }

    /** `by_service` (specialist × service lines) or `total` (one amount per specialist, `staff:*` is edited). */
    public static function staffDetail(): string
    {
        return self::settings()['staff'];
    }

    /** `on` or `off` (hides `good:*` and `cat:*`). */
    public static function goodsDetail(): string
    {
        return self::settings()['goods'];
    }

    /**
     * JSON-safe catalog of the planned metrics for agents and views: callables replaced by flags, label resolved.
     *
     * @return list<array{id:string,label_key:string,label:string,kind:string,has_count:bool,has_amount:bool,derived:bool,
     *   editable:bool,plannable:bool,branch_scoped:bool,module:string,active:bool,family:bool,pattern:string,
     *   requires:list<string>,enabled:bool,off_reason:string,has_collector:bool,has_link:bool}>
     */
    public static function describe(bool $withDisabled = false): array
    {
        $out = [];
        foreach (self::all($withDisabled) as $m) {
            $row = $m;
            unset($row['collector'], $row['link']);
            $row['label'] = t($m['label_key']);
            $row['has_collector'] = $m['collector'] !== null;
            $row['has_link'] = $m['link'] !== null;
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Metrics that are not planned right now, so agents see what is hidden and why.
     *
     * @return list<array{id:string,label:string,reason:string}> reason: off (switched off) | mode (income_staff_detail /
     *   income_goods_detail) | requires (a source of the derived metric is off)
     */
    public static function disabledList(): array
    {
        $out = [];
        foreach (self::all(true) as $m) {
            if (!$m['enabled']) {
                $out[] = ['id' => (string)$m['id'], 'label' => t($m['label_key']), 'reason' => (string)$m['off_reason']];
            }
        }
        return $out;
    }

    /** @return list<array<string,mixed>> normalized registry, as declared (no settings applied) */
    private static function registry(): array
    {
        if (self::$registry !== null) {
            return self::$registry;
        }
        $payload = EventBus::emit('budget.income.metrics', ['metrics' => self::builtins()]);
        $raw = is_array($payload) && is_array($payload['metrics'] ?? null) ? $payload['metrics'] : self::builtins();
        $out = [];
        $seen = [];
        foreach ($raw as $m) {
            $n = is_array($m) ? self::normalize($m) : null;
            if ($n === null) {
                continue;
            }
            if (isset($seen[$n['id']])) {
                $out[$seen[$n['id']]] = $n;
                continue;
            }
            $seen[$n['id']] = count($out);
            $out[] = $n;
        }
        self::$registry = $out;
        return $out;
    }

    /** @return list<array<string,mixed>> registry + planning flags (enabled, off_reason, effective derived/editable) */
    private static function view(): array
    {
        if (self::$view !== null) {
            return self::$view;
        }
        $out = [];
        foreach (self::registry() as $m) {
            $reason = self::offReason((string)$m['id']);
            $m['enabled'] = $reason === '';
            $m['off_reason'] = $reason;
            if ($m['id'] === 'staff:*' && self::settings()['staff'] === 'total') {
                // no specialist × service lines: the per-specialist amount is the source of the totals
                $m['derived'] = false;
                $m['editable'] = $m['plannable'];
            }
            $out[] = $m;
        }
        self::$view = $out;
        return $out;
    }

    /** @return array{off:array<string,bool>,staff:string,goods:string} */
    private static function settings(): array
    {
        if (self::$settings === null) {
            $off = [];
            foreach (BudgetSettings::incomeMetricsOff() as $id) {
                $off[$id] = true;
            }
            self::$settings = [
                'off' => $off,
                'staff' => BudgetSettings::incomeStaffDetail() === 'total' ? 'total' : 'by_service',
                'goods' => BudgetSettings::incomeGoodsDetail() === 'off' ? 'off' : 'on',
            ];
        }
        return self::$settings;
    }

    /**
     * '' when the registry entry `$id` is planned, else why not. Dependencies (`requires`) are resolved
     * recursively; a cycle counts as «not planned».
     *
     * @param array<string,bool> $path
     */
    private static function offReason(string $id, array $path = []): string
    {
        if (isset(self::$reasons[$id])) {
            return self::$reasons[$id];
        }
        if (isset($path[$id])) {
            return self::OFF_REQUIRES;
        }
        $entry = null;
        foreach (self::registry() as $m) {
            if ($m['id'] === $id) {
                $entry = $m;
                break;
            }
        }
        if ($entry === null) {
            return self::OFF_REQUIRES;
        }
        $st = self::settings();
        $reason = '';
        if (isset($st['off'][$id])) {
            $reason = self::OFF;
        } elseif ($id === 'sg:*' && $st['staff'] === 'total') {
            $reason = self::OFF_MODE;
        } elseif ($st['goods'] === 'off' && ($id === 'good:*' || $id === 'cat:*')) {
            $reason = self::OFF_MODE;
        } elseif (!($id === 'staff:*' && $st['staff'] === 'total')) {
            $path[$id] = true;
            foreach ($entry['requires'] as $req) {
                $ok = false;
                foreach (explode('|', (string)$req) as $alt) {
                    if (self::offReason(trim($alt), $path) === '') {
                        $ok = true;
                        break;
                    }
                }
                if (!$ok) {
                    $reason = self::OFF_REQUIRES;
                    break;
                }
            }
        }
        self::$reasons[$id] = $reason;
        return $reason;
    }

    /**
     * @param array<string,mixed> $m
     * @return array<string,mixed>|null
     */
    private static function normalize(array $m): ?array
    {
        $id = trim((string)($m['id'] ?? ''));
        if ($id === '' || strlen($id) > 64) {
            return null;
        }
        $family = str_ends_with($id, ':*');
        $pattern = $family ? (string)($m['pattern'] ?? '') : '';
        if ($family && $pattern === '') {
            $pattern = '/^' . preg_quote(substr($id, 0, -1), '/') . '\d+(?::\d+)*$/';
        }
        $labelKey = (string)($m['label_key'] ?? $m['label'] ?? ('budget.income.metric.' . $id));
        $derived = !empty($m['derived']);
        $plannable = !array_key_exists('plannable', $m) || !empty($m['plannable']);
        $module = (string)($m['module'] ?? 'budget');
        $collector = $m['collector'] ?? null;
        $link = $m['link'] ?? null;
        $requires = [];
        $reqRaw = $m['requires'] ?? [];
        foreach (is_array($reqRaw) ? $reqRaw : [$reqRaw] as $req) {
            $req = trim(is_scalar($req) ? (string)$req : '');
            if ($req !== '' && $req !== $id) {
                $requires[] = $req;
            }
        }
        return [
            'requires' => $requires,
            'id' => $id,
            'label_key' => $labelKey,
            'kind' => (string)($m['kind'] ?? ($family ? substr($id, 0, -2) : 'money')),
            'has_count' => !empty($m['has_count']),
            'has_amount' => !array_key_exists('has_amount', $m) || !empty($m['has_amount']),
            'derived' => $derived,
            'editable' => array_key_exists('editable', $m) ? !empty($m['editable']) : ($plannable && !$derived),
            'plannable' => $plannable,
            'branch_scoped' => !array_key_exists('branch_scoped', $m) || !empty($m['branch_scoped']),
            'module' => $module,
            'active' => $module === 'budget' || $module === 'core' || ModuleManager::isEnabled($module),
            'collector' => is_callable($collector) ? $collector : null,
            'link' => is_callable($link) ? $link : null,
            'pattern' => $pattern,
            'family' => $family,
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function builtins(): array
    {
        $f = BudgetIncomeFacts::class;
        $procedures = static function (string $metricId, string $from, string $to, int $branchId): string {
            return BudgetFactLinks::procedures($from, $to);
        };
        $certificates = static function (string $metricId, string $from, string $to, int $branchId): string {
            return BudgetFactLinks::certificates($from, $to, $metricId === 'programs' ? 'issue' : '');
        };
        $metric = static function (string $id, string $kind, bool $count, bool $amount, string $module, string $collector, ?callable $link, array $extra = []) use ($f): array {
            return $extra + [
                'id' => $id,
                'label_key' => 'budget.income.metric.' . $id,
                'kind' => $kind,
                'has_count' => $count,
                'has_amount' => $amount,
                'module' => $module,
                'collector' => [$f, $collector],
                'link' => $link,
            ];
        };
        return [
            $metric('ads_spend', 'money', false, true, 'ledger', 'adsSpend', static function (string $metricId, string $from, string $to, int $branchId): string {
                $types = BudgetFactLinks::adsTypeIds();
                return $types === [] ? '' : BudgetFactLinks::ledger($types, -1, $from, $to);
            }),
            $metric('leads', 'funnel', true, false, 'acquisition', 'leads', static function (string $metricId, string $from, string $to, int $branchId): string {
                return BudgetFactLinks::calls($from, $to);
            }),
            $metric('income_cash', 'money', false, true, 'ledger', 'incomeCash', static function (string $metricId, string $from, string $to, int $branchId): string {
                return BudgetFactLinks::sheetCell('revenue', [], $from, $to);
            }),
            // the plan of these is rebuilt from the specialist × service lines (or, in `total` mode, the specialist rows)
            $metric('services', 'ops', true, true, 'procedures', 'services', $procedures, ['derived' => true, 'requires' => ['sg:*|staff:*']]),
            $metric('clients_new', 'funnel', true, false, 'procedures', 'clientsNew', $procedures),
            $metric('clients_rebook', 'funnel', true, false, 'procedures', 'clientsRebook', $procedures),
            $metric('clients_repeat', 'funnel', true, false, 'procedures', 'clientsRepeat', $procedures),
            $metric('programs', 'money', true, true, 'certificates', 'programs', $certificates, ['branch_scoped' => false]),
            $metric('cabinets_load', 'ops', true, false, 'calendar', 'cabinetsLoad', null),
            $metric('staff_load', 'ops', true, true, 'procedures', 'staffLoad', $procedures, ['derived' => true, 'requires' => ['sg:*|staff:*']]),
            $metric('revenue_by_dir', 'money', false, true, 'procedures', 'revenueByDir', $procedures, ['derived' => true, 'requires' => ['sg:*|staff:*']]),
            $metric('avg_check', 'money', false, true, 'procedures', 'avgCheck', $procedures, ['derived' => true, 'requires' => ['sg:*|staff:*']]),
            $metric('certificates_net', 'bridge', false, true, 'certificates', 'certificatesNet', $certificates, [
                'plannable' => false, 'branch_scoped' => false,
            ]),
            $metric('bonuses_net', 'bridge', false, true, 'bonuses', 'bonusesNet', null, [
                'plannable' => false, 'branch_scoped' => false,
            ]),
            [
                'id' => 'staff:*',
                'label_key' => 'budget.income.family.staff',
                'kind' => 'staff',
                'has_count' => true,
                'has_amount' => true,
                'derived' => true,
                'requires' => ['sg:*'],
                'module' => 'procedures',
                'pattern' => '/^staff:\d+$/',
                'collector' => [$f, 'staffBreakdown'],
                'link' => static function (string $metricId, string $from, string $to, int $branchId): string {
                    return preg_match('/^staff:(\d+)$/', $metricId, $m) ? BudgetFactLinks::procedures($from, $to, (int)$m[1]) : '';
                },
            ],
            [
                'id' => 'sg:*',
                'label_key' => 'budget.income.family.sg',
                'kind' => 'sg',
                'has_count' => true,
                'has_amount' => true,
                'derived' => false,
                'editable' => true,
                'module' => 'procedures',
                'pattern' => '/^sg:\d+:\d+$/',
                'collector' => [$f, 'staffGoodsBreakdown'],
                'link' => static function (string $metricId, string $from, string $to, int $branchId): string {
                    return preg_match('/^sg:(\d+):(\d+)$/', $metricId, $m)
                        ? BudgetFactLinks::procedures($from, $to, (int)$m[1], (int)$m[2])
                        : '';
                },
            ],
            [
                'id' => 'good:*',
                'label_key' => 'budget.income.family.good',
                'kind' => 'good',
                'has_count' => true,
                'has_amount' => true,
                'derived' => true,
                'requires' => ['sg:*'],
                'module' => 'procedures',
                'pattern' => '/^good:\d+$/',
                'collector' => null,
                'link' => static function (string $metricId, string $from, string $to, int $branchId): string {
                    return preg_match('/^good:(\d+)$/', $metricId, $m) ? BudgetFactLinks::procedures($from, $to, 0, (int)$m[1]) : '';
                },
            ],
            [
                'id' => 'cat:*',
                'label_key' => 'budget.income.family.cat',
                'kind' => 'cat',
                'has_count' => true,
                'has_amount' => true,
                'derived' => false,
                'editable' => false,
                'module' => 'budget',
                'pattern' => '/^cat:\d+$/',
                'collector' => null,
                'link' => null,
            ],
        ];
    }
}
