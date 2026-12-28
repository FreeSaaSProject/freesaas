<?php
declare(strict_types=1);

require_once __DIR__ . '/ClinicDemoCosmoPack.php';

/**
 * Static model of the synthetic clinic «Harmony» / «Клиника Гармония».
 *
 * Data only — no DB access. Locale packs via pack()/setLocale().
 * Date windows are relative to DemoMode::now() (or wall clock).
 */
final class ClinicDemoPlan
{
    public const SEED = 20261108;
    public const PASSWORD = 'Harmony2026!';

    public const SHIFT_FROM_HOUR = 9;
    public const SHIFT_TO_HOUR = 18;
    public const SHIFT_MINUTES = 540;

    /** Mon..Sat, Sunday closed. */
    public const OPEN_WEEKDAYS = [1, 2, 3, 4, 5, 6];

    public const SLOTS_PER_SHIFT = [
        't_a' => 13, 't_b' => 11, 'cardio' => 10, 'neuro' => 10,
        'uzi' => 12, 'cosmo' => 10, 'dentist' => 10, 'nurse1' => 8, 'nurse2' => 8,
    ];

    /** Clinical-window patient pool (each patient comes 1–7 times); sized for the full SLOTS_PER_SHIFT load. */
    public const CLINICAL_POOL = 2200;

    /** Extra slots per shift in the boost month (mid history window). */
    public const OCTOBER_BOOST = ['cardio' => 2, 'uzi' => 1];

    /** Price indexation from boost-month start. */
    public const OCTOBER_PRICE_FACTOR = 1.08;

    /** Monthly revenue seasonality (1 = average month): summer dip, autumn/winter peak. */
    public const SEASON = [
        1 => 0.86, 2 => 0.92, 3 => 1.02, 4 => 1.03, 5 => 0.96, 6 => 0.90,
        7 => 0.84, 8 => 0.88, 9 => 1.00, 10 => 1.06, 11 => 1.08, 12 => 1.12,
    ];

    /** Revenue weight per ISO weekday (Sunday closed), same shape as the clinical slot curve. */
    public const DAY_WEIGHT = [1 => 1.12, 2 => 1.08, 3 => 1.00, 4 => 0.95, 5 => 0.90, 6 => 0.72];

    /** Pre-history run-rate in January relative to the first clinical month (the clinic grows into it). */
    public const PREHISTORY_RAMP = 0.85;

    /** Specialist commission share of revenue in the pre-history ledger (nurse salaries on top). */
    public const PREHISTORY_COMMISSION = 0.27;

    /** Advertising per lead, ₽ (range by month) and the share of leads who come. */
    public const LEAD_PRICE = [1530, 1680];
    public const LEAD_CONVERSION = [0.60, 0.68];

    /** Cash left in the desk after the weekly deposit, ₽. */
    public const CASH_FLOAT = 30000;

    /** Owner's money on the bank account before the first January payments, ₽. */
    public const OPENING_CAPITAL = 900000;

    /** Visits a new patient makes in the first month: count => weight (examination, tests, follow-up). */
    public const NEWCOMER_VISITS = [1 => 15, 2 => 40, 3 => 32, 4 => 13];

    /** Fallback month revenue target when no history exists yet. */
    public const DEFAULT_TARGET_REVENUE = 3600000.0;

    /** @deprecated use org() — kept for call sites during port */
    public const ORG = 'Клиника Гармония';
    /** @deprecated use historyFrom() */
    public const HISTORY_FROM = '2026-09-01';
    /** @deprecated use historyTo() */
    public const HISTORY_TO = '2026-11-08';
    /** @deprecated use bookingTo() */
    public const BOOKING_TO = '2026-11-18';
    /** @deprecated use scheduledTo() */
    public const SCHEDULED_TO = '2026-11-10';

    private static string $locale = 'ru';
    /** @var array<string,mixed>|null */
    private static ?array $packCache = null;
    private static ?int $anchorOverride = null;

    /** Seed against a fixed "now" (e.g. a client meeting day) without freezing the demo clock. */
    public static function setAnchor(?int $ts): void
    {
        self::$anchorOverride = $ts !== null && $ts > 0 ? $ts : null;
    }

    public static function hasAnchor(): bool
    {
        return self::$anchorOverride !== null;
    }

    /** "Y-m-d H:i[:s]" or unix timestamp in app timezone; null when empty or invalid. */
    public static function parseAnchor(string $raw): ?int
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (ctype_digit($raw)) {
            return (int)$raw > 0 ? (int)$raw : null;
        }
        $ts = strtotime($raw);
        return $ts !== false && $ts > 0 ? $ts : null;
    }

    public static function setLocale(string $locale): void
    {
        $locale = strtolower(trim($locale));
        self::$locale = $locale === 'en' ? 'en' : 'ru';
        self::$packCache = null;
    }

    public static function locale(): string
    {
        return self::$locale;
    }

    public static function org(): string
    {
        return (string)(self::pack()['org'] ?? self::ORG);
    }

    /** Anchor "today" for the clinic narrative (DemoMode::now when available). */
    public static function anchorTs(): int
    {
        if (self::$anchorOverride !== null) {
            return self::$anchorOverride;
        }
        if (class_exists('DemoMode', false)) {
            return DemoMode::now();
        }
        return time();
    }

    /** Last completed history day = day before anchor. */
    public static function historyTo(): string
    {
        return date('Y-m-d', self::anchorTs() - 86400);
    }

    /** History start ≈ 69 days before historyTo (same span as original Sep1–Nov8). */
    public static function historyFrom(): string
    {
        $to = (int)strtotime(self::historyTo() . ' 00:00:00');
        return date('Y-m-d', $to - 68 * 86400);
    }

    /** Pre-history start: January 1 of the anchor year when it precedes historyFrom (else historyFrom). */
    public static function preHistoryFrom(): string
    {
        $jan = date('Y', self::anchorTs()) . '-01-01';
        return $jan < self::historyFrom() ? $jan : self::historyFrom();
    }

    /** Ledger chart (accounts, move types, opening capital) predates every seeded move. */
    public static function ledgerOpenTs(): int
    {
        return (int)strtotime(self::preHistoryFrom() . ' 00:00:00') - 12 * 86400;
    }

    /** Season ratio between two calendar months (Y-m). */
    public static function seasonRatio(string $ym, string $baseYm): float
    {
        $m = (int)substr($ym, 5, 2);
        $b = (int)substr($baseYm, 5, 2);
        $base = (float)(self::SEASON[$b] ?? 1.0);
        return $base > 0 ? (float)(self::SEASON[$m] ?? 1.0) / $base : 1.0;
    }

    /**
     * Budget / staff plan months: January–December of the anchor year, plus January of the next year
     * when the anchor is already in December (so the stand has a plan for the coming month).
     *
     * @return list<string> YYYY-MM
     */
    public static function planMonths(): array
    {
        $now = self::anchorTs();
        $year = (int)date('Y', $now);
        $out = [];
        for ($m = 1; $m <= 12; $m++) {
            $out[] = sprintf('%04d-%02d', $year, $m);
        }
        if ((int)date('n', $now) === 12) {
            $out[] = sprintf('%04d-01', $year + 1);
        }
        return $out;
    }

    /** Planned month revenue: the base month scaled by seasonality (rounded to 10k). */
    public static function budgetTargetRevenue(string $ym, string $baseYm, float $baseRevenue): float
    {
        if ($baseRevenue <= 0 || $baseYm === '') {
            $baseYm = date('Y', self::anchorTs()) . '-09';
            $baseRevenue = self::DEFAULT_TARGET_REVENUE;
        }
        return round($baseRevenue * self::seasonRatio($ym, $baseYm) / 10000) * 10000;
    }

    /** Forward bookings end = anchor + 10 days. */
    public static function bookingTo(): string
    {
        return date('Y-m-d', self::anchorTs() + 10 * 86400);
    }

    /** Scheduled-but-not-delivered end = anchor + 1 day. */
    public static function scheduledTo(): string
    {
        return date('Y-m-d', self::anchorTs() + 86400);
    }

    /** First day of forward bookings = day after historyTo. */
    public static function forwardFrom(): string
    {
        $to = (int)strtotime(self::historyTo() . ' 00:00:00');
        return date('Y-m-d', $to + 86400);
    }

    /** Y-m of mid history window (price boost / season). */
    public static function boostMonth(): string
    {
        $from = (int)strtotime(self::historyFrom() . ' 00:00:00');
        $to = (int)strtotime(self::historyTo() . ' 00:00:00');
        $mid = (int)(($from + $to) / 2);
        return date('Y-m', $mid);
    }

    public static function boostMonthStart(): string
    {
        return self::boostMonth() . '-01';
    }

    /** Three calendar months covering history (first → last). */
    public static function financeMonths(): array
    {
        $from = (int)strtotime(self::historyFrom() . ' 00:00:00');
        $to = (int)strtotime(self::historyTo() . ' 00:00:00');
        $m1 = date('Y-m', $from);
        $m2 = self::boostMonth();
        $m3 = date('Y-m', $to);
        $out = [$m1];
        if ($m2 !== $m1) {
            $out[] = $m2;
        }
        if ($m3 !== $m2 && $m3 !== $m1) {
            $out[] = $m3;
        }
        return $out;
    }

    /**
     * @return array<string,mixed>
     */
    public static function pack(?string $locale = null): array
    {
        if ($locale !== null) {
            self::setLocale($locale);
        }
        if (self::$packCache !== null) {
            return self::$packCache;
        }
        self::$packCache = self::$locale === 'en' ? self::packEn() : self::packRu();
        return self::$packCache;
    }

    /** @return array<string,array<string,mixed>> */
    public static function roles(): array
    {
        return (array)(self::pack()['roles'] ?? []);
    }

    /** @return list<array<string,string>> */
    public static function staff(): array
    {
        return array_values((array)(self::pack()['staff'] ?? []));
    }

    /** @return list<array{name:string,descr:string,limit_min:int,limit_max:int}> */
    public static function cabinets(): array
    {
        return array_values((array)(self::pack()['cabinets'] ?? []));
    }

    /** @return array<string,string> */
    public static function procedureTypes(): array
    {
        return (array)(self::pack()['procedure_types'] ?? []);
    }

    /** @return list<array<string,mixed>> */
    public static function services(): array
    {
        return array_values((array)(self::pack()['services'] ?? []));
    }

    /** @return array<string,string> */
    public static function specialtyLabel(): array
    {
        return (array)(self::pack()['specialty_labels'] ?? []);
    }

    /** @return array<string,mixed> */
    public static function copy(): array
    {
        return (array)(self::pack()['copy'] ?? []);
    }

    public static function copyStr(string $key, array $vars = []): string
    {
        $tpl = (string)(self::copy()[$key] ?? $key);
        foreach ($vars as $k => $v) {
            $tpl = str_replace('{' . $k . '}', (string)$v, $tpl);
        }
        return $tpl;
    }

    /** @return array<string,list<int>> */
    public static function roster(): array
    {
        return [
            't_a' => [1, 2, 3, 4],
            't_b' => [1, 2, 3, 4, 5],
            'cardio' => [1, 2, 3, 4, 5],
            'neuro' => [2, 3, 4, 5, 6],
            'uzi' => [1, 2, 3, 4, 5],
            'cosmo' => [1, 2, 4, 5, 6],
            'dentist' => [1, 2, 3, 4, 5],
            'nurse1' => [1, 2, 3, 4, 5, 6],
            'nurse2' => [1, 3, 4, 5, 6],
            'admin1' => [1, 2, 3, 4, 5, 6],
            'admin2' => [2, 3, 4, 5, 6],
            'admin3' => [1, 3, 4, 5, 6],
        ];
    }

    /** @return array<string,array<string,float>> */
    public static function rates(): array
    {
        return [
            't_a' => ['consult_th' => 0.35, 'func' => 0.10],
            't_b' => ['consult_th' => 0.35, 'func' => 0.10],
            'cardio' => ['consult_cd' => 0.30, 'func' => 0.20, 'uzi' => 0.15],
            'neuro' => ['consult_nr' => 0.32, 'physio' => 0.20],
            'uzi' => ['uzi' => 0.30],
            'cosmo' => ['cosmo' => 0.30],
            'dentist' => ['dentistry' => 0.30],
            'nurse1' => ['nurse' => 0.15, 'physio' => 0.10, 'lab' => 0.10],
            'nurse2' => ['nurse' => 0.15, 'physio' => 0.10, 'lab' => 0.10],
        ];
    }

    /**
     * Second rates profile from boost month (payroll raise). Same shape as rates();
     * fractions are higher so ABCD month views show a visible pay shift.
     *
     * @return array<string,array<string,float>>
     */
    public static function ratesBoost(): array
    {
        return [
            't_a' => ['consult_th' => 0.38, 'func' => 0.12],
            't_b' => ['consult_th' => 0.38, 'func' => 0.12],
            'cardio' => ['consult_cd' => 0.33, 'func' => 0.22, 'uzi' => 0.18],
            'neuro' => ['consult_nr' => 0.35, 'physio' => 0.22],
            'uzi' => ['uzi' => 0.34],
            'cosmo' => ['cosmo' => 0.34],
            'dentist' => ['dentistry' => 0.34],
            'nurse1' => ['nurse' => 0.18, 'physio' => 0.12, 'lab' => 0.12],
            'nurse2' => ['nurse' => 0.18, 'physio' => 0.12, 'lab' => 0.12],
        ];
    }

    /**
     * Desk registration commission (content_terminal) for reception admins — flat fraction
     * applied to procedure SUMM where ID_ADMIN = that staff. Kept in the 5–10% band.
     *
     * @return array<string,float> staff key => rate
     */
    public static function adminTerminalRates(): array
    {
        return [
            'admin1' => 0.08,
            'admin2' => 0.07,
            'admin3' => 0.05,
        ];
    }

    /**
     * Promo channels for the acquisition stage; `weight` = share of first-touch clients.
     *
     * @return list<array{name:string,description:string,weight:int}>
     */
    public static function acquisitionSources(): array
    {
        if (self::locale() === 'en') {
            return [
                ['name' => 'Website / online booking', 'description' => 'Storefront, MCP', 'weight' => 22],
                ['name' => 'Avito / aggregators', 'description' => '', 'weight' => 10],
                ['name' => 'Yandex / context ads', 'description' => '', 'weight' => 20],
                ['name' => 'Referral', 'description' => '', 'weight' => 18],
                ['name' => '2GIS / maps', 'description' => '', 'weight' => 9],
                ['name' => 'Instagram / social', 'description' => '', 'weight' => 12],
                ['name' => 'Cold call', 'description' => '', 'weight' => 3],
                ['name' => 'Unknown', 'description' => 'Catch-all', 'weight' => 6],
            ];
        }
        return [
            ['name' => 'Сайт / онлайн-запись', 'description' => 'Витрина, MCP', 'weight' => 22],
            ['name' => 'Авито / агрегаторы', 'description' => '', 'weight' => 10],
            ['name' => 'Яндекс / контекст', 'description' => '', 'weight' => 20],
            ['name' => 'Рекомендация', 'description' => '', 'weight' => 18],
            ['name' => '2ГИС / карты', 'description' => '', 'weight' => 9],
            ['name' => 'Instagram / соцсети', 'description' => '', 'weight' => 12],
            ['name' => 'Холодный обзвон', 'description' => '', 'weight' => 3],
            ['name' => 'Неизвестно', 'description' => 'catch-all', 'weight' => 6],
        ];
    }

    /**
     * Which promo source (index in acquisitionSources()) an ads vendor move is attributed to (ROMI).
     *
     * @return array<string,int> needle in the move description => source index
     */
    public static function adsVendorSources(): array
    {
        return ['Яндекс' => 2, 'социальн' => 5];
    }

    /**
     * Staff month plans for performers (differentiated), every month of the anchor year.
     * With budget enabled the plan sum is replaced from the income plan (SOURCE=budget); norm and tiers stay.
     *
     * @return list<array<string,mixed>>
     */
    public static function staffPlans(): array
    {
        $rows = [];
        $defs = [
            't_a' => [920000, 2800, "500000:5\n800000:8"],
            't_b' => [780000, 2600, "450000:5\n700000:8"],
            'cardio' => [650000, 3200, "400000:5\n600000:8"],
            'neuro' => [520000, 3000, "350000:5\n550000:8"],
            'uzi' => [480000, 2700, "300000:5\n500000:8"],
            'cosmo' => [710000, 3500, "450000:5\n700000:10"],
            'dentist' => [680000, 3200, "400000:5\n650000:8"],
        ];
        foreach (self::planMonths() as $ym) {
            $m = (int)substr($ym, 5, 2);
            $factor = (float)(self::SEASON[$m] ?? 1.0);
            foreach ($defs as $key => $d) {
                $rows[] = [
                    'staff' => $key,
                    'period_ym' => $ym,
                    'plan_sum' => round($d[0] * $factor / 10000) * 10000,
                    'norm_rub_hour' => $d[1],
                    'bonus_tiers' => $d[2],
                    'note' => self::org(),
                ];
            }
        }
        return $rows;
    }

    /**
     * Budget articles on the demo move types (keys of ClinicDemoMoney::ensureTypes). Plan lines: `pct` of the
     * month target revenue for variable articles, fixed `amount` ₽/month for fixed and below-the-line ones
     * (`fin` = finance() expense key that overrides the amount in the clinical months). The same profile drives
     * the pre-history expense moves, so plan and fact stay comparable.
     *
     * @return array<string,array{type:string,kind:string,section:string,behavior:string,mode:string,pct:float,amount:float,fin:string}>
     */
    public static function budgetArticles(): array
    {
        $a = static function (string $type, string $kind, string $section, string $mode, float $value, string $fin = ''): array {
            return [
                'type' => $type,
                'kind' => $kind,
                'section' => $section,
                'behavior' => $section === 'variable' || $section === 'revenue' ? 'var' : 'fixed',
                'mode' => $mode,
                'pct' => $mode === 'pct' ? $value : 0.0,
                'amount' => $mode === 'amount' ? $value : 0.0,
                'fin' => $fin,
            ];
        };
        return [
            'REVENUE' => $a('revenue', 'rev', 'revenue', 'pct', 0.0),
            'ADS' => $a('ads', 'mkt', 'variable', 'pct', 10.0),
            'PAYROLL_SPEC' => $a('salary_doc', 'fot', 'variable', 'pct', 31.0),
            'SUPPLIES' => $a('supplies', 'opex', 'variable', 'pct', 4.0),
            'PAYROLL_ADMIN' => $a('salary_aup', 'fot', 'fixed', 'amount', 450000.0),
            'RENT' => $a('rent', 'opex', 'fixed', 'amount', 320000.0, 'rent'),
            'IT' => $a('it', 'opex', 'fixed', 'amount', 50000.0, 'it'),
            'TRAINING' => $a('hr', 'opex', 'fixed', 'amount', 35000.0, 'hr'),
            'OTHER' => $a('other', 'opex', 'fixed', 'amount', 120000.0, 'other'),
            'EQUIPMENT' => $a('equipment', 'capex', 'below', 'amount', 100000.0, 'equipment'),
            'OWNER' => $a('owner_draw', 'own', 'below', 'amount', 280000.0, 'owner_draw'),
        ];
    }

    /** @return array<string,array<string,int>> */
    public static function serviceMix(): array
    {
        return [
            't_a' => ['th_primary' => 45, 'th_repeat' => 55],
            't_b' => ['th_primary' => 45, 'th_repeat' => 55],
            'cardio' => ['cd_primary' => 30, 'cd_repeat' => 35, 'ecg_text' => 15, 'holter' => 8, 'abpm' => 12],
            'neuro' => ['nr_primary' => 35, 'nr_repeat' => 45, 'physio' => 20],
            'uzi' => ['us_abd' => 30, 'us_thyroid' => 22, 'us_echo' => 22, 'us_kidney' => 14, 'us_vessels' => 12],
            'cosmo' => ['cs_consult' => 20, 'cs_biorev' => 20, 'cs_meso' => 18, 'cs_botox' => 16,
                'cs_lips' => 8, 'cs_peel' => 10, 'cs_review' => 8],
            'dentist' => ['de_consult' => 22, 'de_hygiene' => 20, 'de_caries' => 28, 'de_extract' => 12,
                'de_xray' => 10, 'de_review' => 8],
            'nurse1' => ['blood' => 25, 'lab_cbc' => 20, 'lab_biochem' => 15, 'inj_im' => 20, 'iv_drip' => 10, 'nurse_consult' => 10],
            'nurse2' => ['blood' => 20, 'lab_cbc' => 15, 'lab_biochem' => 15, 'inj_im' => 20, 'iv_drip' => 15, 'bandage' => 10, 'nurse_consult' => 5],
        ];
    }

    /** @return array<string,array<string,float>> */
    public static function addOns(): array
    {
        return [
            't_a' => ['ecg' => 0.15],
            't_b' => ['ecg' => 0.12],
            'cardio' => ['ecg' => 0.25],
            'neuro' => [],
            'uzi' => [],
            'cosmo' => [],
            'dentist' => ['de_xray' => 0.35],
            'nurse1' => [],
            'nurse2' => [],
        ];
    }

    /** @return array<string,mixed> */
    public static function finance(): array
    {
        $months = self::financeMonths();
        $m1 = $months[0] ?? date('Y-m');
        $m2 = $months[1] ?? $m1;
        $m3 = $months[2] ?? $m2;
        return [
            'expenses' => [
                $m1 => [
                    'rent' => 320000, 'ads' => 380000, 'supplies' => 160000,
                    'equipment' => 0, 'admin_payroll' => 440000, 'doctor_payroll' => 1150000,
                    'it' => 50000, 'hr' => 35000, 'other' => 110000, 'owner_draw' => 250000,
                ],
                $m2 => [
                    'rent' => 320000, 'ads' => 590000, 'supplies' => 250000,
                    'equipment' => 160000, 'admin_payroll' => 452000, 'doctor_payroll' => 1600000,
                    'it' => 50000, 'hr' => 35000, 'other' => 130000, 'owner_draw' => 330000,
                ],
                $m3 => [
                    'rent' => 320000, 'ads' => 330000, 'supplies' => 110000,
                    'equipment' => 0, 'admin_payroll' => 452000, 'doctor_payroll' => 1450000,
                    'it' => 50000, 'hr' => 35000, 'other' => 60000, 'owner_draw' => 280000,
                ],
            ],
            'receivable_share' => [$m1 => 0.04, $m2 => 0.13, $m3 => 0.10],
            'salaries' => [
                $m1 => ['director' => 150000, 'manager' => 110000, 'admin1' => 60000,
                    'admin2' => 60000, 'admin3' => 60000, 'nurse1' => 60000, 'nurse2' => 60000],
                $m2 => ['director' => 154000, 'manager' => 113000, 'admin1' => 62000,
                    'admin2' => 62000, 'admin3' => 61000, 'nurse1' => 62000, 'nurse2' => 62000],
                $m3 => ['director' => 154000, 'manager' => 113000, 'admin1' => 62000,
                    'admin2' => 62000, 'admin3' => 61000, 'nurse1' => 62000, 'nurse2' => 62000],
            ],
        ];
    }

    /** @return list<int> */
    public static function rosterDays(string $key): array
    {
        $r = self::roster();
        return $r[$key] ?? [];
    }

    /** @return list<string> */
    public static function performers(): array
    {
        return ['t_a', 't_b', 'cardio', 'neuro', 'uzi', 'cosmo', 'dentist', 'nurse1', 'nurse2'];
    }

    /**
     * Ledger revenue bucket for a procedure-type key: general / lab / dentistry.
     * Used when posting DPS so department funds accrue from the matching income type.
     */
    public static function revenueBucket(string $typeKey): string
    {
        if ($typeKey === 'lab') {
            return 'revenue_lab';
        }
        if ($typeKey === 'dentistry') {
            return 'revenue_dent';
        }
        return 'revenue';
    }

    /**
     * Pre-history daily revenue split across ledger buckets (sums to 1.0).
     *
     * @return array{revenue:float,revenue_lab:float,revenue_dent:float}
     */
    public static function prehistoryRevenueMix(): array
    {
        return ['revenue' => 0.80, 'revenue_lab' => 0.08, 'revenue_dent' => 0.12];
    }

    /**
     * Consumable catalog rows (is_material=1). Soft: needs catalog + units (+ norms for links).
     *
     * @return list<array{code:string,name:string,category:string,price:float,unit:string,stock_min:int,stock_max:int}>
     */
    public static function materials(): array
    {
        return array_values((array)(self::pack()['materials'] ?? []));
    }

    /**
     * Default consumption: service code => list of [material code, qty].
     *
     * @return array<string,list<array{0:string,1:float}>>
     */
    public static function materialNorms(): array
    {
        return [
            'de_consult' => [['mat_gloves', 1.0], ['mat_wipes', 2.0]],
            'de_caries' => [['mat_anesthetic', 1.0], ['mat_composite', 1.0], ['mat_gloves', 2.0]],
            'de_extract' => [['mat_anesthetic', 1.0], ['mat_gloves', 2.0]],
            'de_hygiene' => [['mat_polish', 1.0], ['mat_gloves', 2.0]],
            'de_xray' => [['mat_xray_sleeve', 1.0], ['mat_gloves', 1.0]],
            'de_review' => [['mat_gloves', 1.0], ['mat_wipes', 1.0]],
            'blood' => [['mat_vacutainer', 1.0], ['mat_gloves', 1.0]],
            'lab_cbc' => [['mat_vacutainer', 1.0]],
            'lab_biochem' => [['mat_vacutainer', 2.0]],
            'inj_im' => [['mat_syringe', 1.0], ['mat_gloves', 1.0]],
            'iv_drip' => [['mat_syringe', 1.0], ['mat_gloves', 2.0]],
            'bandage' => [['mat_gloves', 2.0]],
            // Cosmetology: cheap disposables + expensive injectables (fillers / toxin / ampoules).
            'cs_biorev' => [['mat_inj_biorev', 1.0], ['mat_syringe', 1.0], ['mat_gloves', 2.0], ['mat_wipes', 4.0]],
            'cs_meso' => [['mat_inj_meso', 1.0], ['mat_syringe', 1.0], ['mat_gloves', 2.0], ['mat_wipes', 4.0]],
            'cs_botox' => [['mat_inj_toxin', 1.0], ['mat_syringe', 1.0], ['mat_gloves', 2.0], ['mat_wipes', 3.0]],
            'cs_lips' => [['mat_inj_filler', 1.0], ['mat_syringe', 1.0], ['mat_gloves', 2.0], ['mat_wipes', 4.0]],
            'cs_peel' => [['mat_peel_kit', 1.0], ['mat_wipes', 6.0], ['mat_gloves', 2.0]],
            'cs_consult' => [['mat_gloves', 1.0], ['mat_wipes', 2.0]],
            'cs_review' => [['mat_gloves', 1.0], ['mat_wipes', 1.0]],
            'us_abd' => [['mat_gel', 1.0], ['mat_wipes', 2.0]],
            'us_thyroid' => [['mat_gel', 1.0], ['mat_wipes', 2.0]],
            'us_echo' => [['mat_gel', 1.0], ['mat_wipes', 2.0]],
            'us_kidney' => [['mat_gel', 1.0], ['mat_wipes', 2.0]],
            'us_vessels' => [['mat_gel', 1.0], ['mat_wipes', 2.0]],
            'ecg' => [['mat_wipes', 2.0]],
            'ecg_text' => [['mat_wipes', 2.0]],
        ];
    }

    /**
     * Debit (accumulating) revenue funds: key => labels + accrual % of matching ledger type.
     *
     * @return array<string,array{name:string,rule:string,percent:float,base:string}>
     */
    public static function revenueFunds(): array
    {
        $L = self::moneyLabels();
        return [
            'lab' => [
                'name' => (string)($L['fund_lab'] ?? 'Laboratory'),
                'rule' => (string)($L['fund_lab_rule'] ?? 'Laboratory revenue'),
                'percent' => 100.0,
                'base' => 'revenue_lab',
            ],
            'dent' => [
                'name' => (string)($L['fund_dent'] ?? 'Dentistry'),
                'rule' => (string)($L['fund_dent_rule'] ?? 'Dentistry revenue'),
                'percent' => 100.0,
                'base' => 'revenue_dent',
            ],
        ];
    }

    /** @return array{surnames:list<string>,male:list<string>,female:list<string>} */
    public static function namePools(): array
    {
        $p = self::pack();
        return [
            'surnames' => array_values((array)($p['name_surnames'] ?? [])),
            'male' => array_values((array)($p['name_male'] ?? [])),
            'female' => array_values((array)($p['name_female'] ?? [])),
        ];
    }

    /** @return array<string,mixed> */
    public static function docsPack(): array
    {
        return (array)(self::pack()['docs'] ?? []);
    }

    /** @return array<string,mixed> */
    public static function audioPack(): array
    {
        return (array)(self::pack()['audio'] ?? []);
    }

    /** @return array<string,mixed> cosmetology history samples + showcase visits */
    public static function cosmoPack(): array
    {
        return (array)(self::pack()['cosmo'] ?? []);
    }

    /** @return array<string,mixed> articles / tickets / messages for the home feed */
    public static function feedPack(): array
    {
        return (array)(self::pack()['feed'] ?? []);
    }

    /** @return array<string,mixed> */
    public static function moneyLabels(): array
    {
        return (array)(self::pack()['money'] ?? []);
    }

    /**
     * Docs module organization requisites ({org.*} in print templates).
     *
     * @return array<string,string>
     */
    public static function docsOrg(): array
    {
        $out = [];
        foreach ((array)(self::pack()['docs_org'] ?? []) as $k => $v) {
            $out[(string)$k] = (string)$v;
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private static function packRu(): array
    {
        return [
            'org' => 'Клиника Гармония',
            'roles' => [
                'director' => [
                    'name' => 'Директор клиники',
                    'flags' => ['SUPERADMIN_ACCESS' => 1, 'CAN_BE_ASSIGNED' => 0, 'SHOW_IN_LOADS' => 0,
                        'CONTROL_ACCESS' => 1, 'SHOW_ADMINISTRATOR_DATA' => 1, 'CAN_SEE_SUM_OTHERS' => 1,
                        'SHOW_NEWS' => 1, 'SHOW_LOAD_LEVEL' => 1],
                ],
                'manager' => [
                    'name' => 'Управляющий',
                    'flags' => ['SUPERADMIN_ACCESS' => 0, 'CONTROL_ACCESS' => 1, 'CAN_BE_ASSIGNED' => 0,
                        'SHOW_IN_LOADS' => 0, 'SHOW_ADMINISTRATOR_DATA' => 1, 'CAN_SEE_SUM_OTHERS' => 1,
                        'SHOW_NEWS' => 1, 'SHOW_LOAD_LEVEL' => 1, 'EVT_ASSIGN' => 1,
                        'EVT_MODIFY' => 1, 'EVT_CREATE_NEW' => 1, 'EVT_DELETE' => 1,
                        'EVT_MONEY_DATA' => 1, 'EVT_DOC_LINKS' => 1],
                ],
                'admin' => [
                    'name' => 'Администратор',
                    'flags' => ['SUPERADMIN_ACCESS' => 0, 'CONTROL_ACCESS' => 0, 'CAN_BE_ASSIGNED' => 0,
                        'SHOW_IN_LOADS' => 0, 'SHOW_ADMINISTRATOR_DATA' => 1, 'CAN_SEE_SUM_OTHERS' => 0,
                        'SHOW_NEWS' => 1, 'EVT_ASSIGN' => 1, 'EVT_MODIFY' => 1, 'EVT_CREATE_NEW' => 1,
                        'EVT_DELETE' => 1, 'EVT_MONEY_DATA' => 1, 'CLIENT_BASE' => 1,
                        'EVT_CONTACT_DATA' => 1, 'EVT_DOC_LINKS' => 1],
                ],
                'doctor' => [
                    'name' => 'Врач',
                    'flags' => ['SUPERADMIN_ACCESS' => 0, 'CAN_BE_ASSIGNED' => 1, 'SHOW_IN_LOADS' => 1,
                        'IS_DOCTOR' => 1, 'SHOW_NEWS' => 1, 'EVT_ASSIGN_MY' => 1, 'EVT_MODIFY' => 1,
                        'EVT_MY_ONLY' => 1, 'EVT_MONEY_DATA' => 1, 'CLIENT_BASE' => 1,
                        'EVT_CONTACT_DATA' => 1, 'SHOW_MEDINFO' => 1, 'EVT_DOC_LINKS' => 1],
                ],
                'nurse' => [
                    'name' => 'Медицинская сестра',
                    'flags' => ['SUPERADMIN_ACCESS' => 0, 'CAN_BE_ASSIGNED' => 1, 'SHOW_IN_LOADS' => 1,
                        'IS_DOCTOR' => 0, 'SHOW_NEWS' => 1, 'EVT_ASSIGN_MY' => 1, 'EVT_MODIFY' => 1,
                        'EVT_MY_ONLY' => 1, 'CLIENT_BASE' => 1, 'SHOW_MEDINFO' => 1],
                ],
            ],
            'staff' => self::staffSkeleton([
                'director' => ['Соколова Анна Викторовна', ''],
                'manager' => ['Кравцов Дмитрий Сергеевич', ''],
                'admin1' => ['Лебедева Ольга Игоревна', ''],
                'admin2' => ['Морозова Екатерина Павловна', ''],
                'admin3' => ['Зайцева Наталья Андреевна', ''],
                't_a' => ['Волкова Ирина Михайловна', 'Терапевт'],
                't_b' => ['Никитин Павел Олегович', 'Терапевт'],
                'cardio' => ['Громова Светлана Юрьевна', 'Кардиолог'],
                'neuro' => ['Орлов Максим Денисович', 'Невролог'],
                'uzi' => ['Белова Марина Сергеевна', 'Врач УЗИ'],
                'cosmo' => ['Романова Алина Сергеевна', 'Врач-косметолог'],
                'dentist' => ['Савельев Игорь Николаевич', 'Стоматолог'],
                'nurse1' => ['Тихонова Вера Алексеевна', 'Медсестра'],
                'nurse2' => ['Кузьмина Дарья Романовна', 'Медсестра'],
            ]),
            'cabinets' => [
                ['name' => '101 · Терапия', 'descr' => 'Кабинет терапевта', 'limit_min' => 15, 'limit_max' => 60],
                ['name' => '102 · Кардиология', 'descr' => 'Кабинет кардиолога с ЭКГ', 'limit_min' => 15, 'limit_max' => 60],
                ['name' => '103 · Неврология', 'descr' => 'Кабинет невролога', 'limit_min' => 15, 'limit_max' => 60],
                ['name' => '201 · УЗИ', 'descr' => 'Кабинет ультразвуковой диагностики', 'limit_min' => 20, 'limit_max' => 60],
                ['name' => '202 · Процедурный', 'descr' => 'Капельницы, инъекции, перевязки', 'limit_min' => 10, 'limit_max' => 90],
                ['name' => '203 · Косметология', 'descr' => 'Кабинет врача-косметолога', 'limit_min' => 20, 'limit_max' => 90],
                ['name' => '301 · Стоматология', 'descr' => 'Кабинет врача-стоматолога', 'limit_min' => 20, 'limit_max' => 90],
            ],
            'procedure_types' => [
                'consult_th' => 'Консультация терапевта',
                'consult_cd' => 'Консультация кардиолога',
                'consult_nr' => 'Консультация невролога',
                'uzi' => 'УЗИ-диагностика',
                'func' => 'Функциональная диагностика',
                'nurse' => 'Процедуры и манипуляции',
                'physio' => 'Физиотерапия',
                'cosmo' => 'Косметология',
                'dentistry' => 'Стоматология',
                'lab' => 'Лабораторная диагностика',
            ],
            'specialty_labels' => [
                't_a' => 'терапевт', 't_b' => 'терапевт', 'cardio' => 'кардиолог',
                'neuro' => 'невролог', 'uzi' => 'врач УЗИ', 'cosmo' => 'врач-косметолог',
                'dentist' => 'стоматолог',
                'nurse1' => 'медсестра', 'nurse2' => 'медсестра',
            ],
            'services' => self::servicesSkeleton([
                'th_primary' => ['Первичная консультация терапевта', 'Консультации врачей'],
                'th_repeat' => ['Повторная консультация терапевта', 'Консультации врачей'],
                'cd_primary' => ['Первичная консультация кардиолога', 'Консультации врачей'],
                'cd_repeat' => ['Повторная консультация кардиолога', 'Консультации врачей'],
                'nr_primary' => ['Первичная консультация невролога', 'Консультации врачей'],
                'nr_repeat' => ['Повторная консультация невролога', 'Консультации врачей'],
                'ecg' => ['ЭКГ', 'Функциональная диагностика'],
                'ecg_text' => ['ЭКГ с расшифровкой врача', 'Функциональная диагностика'],
                'holter' => ['Холтеровское мониторирование ЭКГ (24 ч)', 'Функциональная диагностика'],
                'abpm' => ['Суточное мониторирование АД', 'Функциональная диагностика'],
                'us_abd' => ['УЗИ органов брюшной полости', 'Ультразвуковая диагностика'],
                'us_thyroid' => ['УЗИ щитовидной железы', 'Ультразвуковая диагностика'],
                'us_echo' => ['Эхокардиография (ЭхоКГ)', 'Ультразвуковая диагностика'],
                'us_kidney' => ['УЗИ почек и мочевого пузыря', 'Ультразвуковая диагностика'],
                'us_vessels' => ['УЗИ сосудов шеи', 'Ультразвуковая диагностика'],
                'iv_drip' => ['Внутривенная капельница', 'Процедуры и манипуляции'],
                'inj_im' => ['Внутримышечная инъекция', 'Процедуры и манипуляции'],
                'blood' => ['Забор венозной крови', 'Лабораторная диагностика'],
                'lab_cbc' => ['Общий анализ крови (ОАК)', 'Лабораторная диагностика'],
                'lab_biochem' => ['Биохимический анализ крови', 'Лабораторная диагностика'],
                'bandage' => ['Перевязка', 'Процедуры и манипуляции'],
                'physio' => ['Магнитотерапия', 'Процедуры и манипуляции'],
                'nurse_consult' => ['Консультация медицинской сестры', 'Процедуры и манипуляции'],
                'cs_consult' => ['Консультация врача-косметолога', 'Косметология'],
                'cs_biorev' => ['Биоревитализация лица', 'Косметология'],
                'cs_meso' => ['Мезотерапия лица', 'Косметология'],
                'cs_botox' => ['Ботулинотерапия (лоб и межбровье)', 'Косметология'],
                'cs_lips' => ['Контурная пластика губ', 'Косметология'],
                'cs_peel' => ['Химический пилинг (срединный)', 'Косметология'],
                'cs_review' => ['Контрольный осмотр косметолога', 'Косметология'],
                'de_consult' => ['Первичная консультация стоматолога', 'Стоматология'],
                'de_hygiene' => ['Профессиональная гигиена полости рта', 'Стоматология'],
                'de_caries' => ['Лечение кариеса (1 поверхность)', 'Стоматология'],
                'de_extract' => ['Удаление зуба простое', 'Стоматология'],
                'de_xray' => ['Прицельный снимок зуба', 'Стоматология'],
                'de_review' => ['Контрольный осмотр стоматолога', 'Стоматология'],
            ]),
            'materials' => [
                ['code' => 'mat_anesthetic', 'name' => 'Анестетик карпульный (артикаин)', 'category' => 'Расходники стоматологии',
                    'price' => 180.0, 'unit' => 'шт', 'stock_min' => 20, 'stock_max' => 200],
                ['code' => 'mat_composite', 'name' => 'Композит пломбировочный', 'category' => 'Расходники стоматологии',
                    'price' => 450.0, 'unit' => 'уп', 'stock_min' => 10, 'stock_max' => 80],
                ['code' => 'mat_polish', 'name' => 'Паста полировочная', 'category' => 'Расходники стоматологии',
                    'price' => 320.0, 'unit' => 'туба', 'stock_min' => 5, 'stock_max' => 40],
                ['code' => 'mat_vacutainer', 'name' => 'Пробирка вакуумная', 'category' => 'Расходники лаборатории',
                    'price' => 25.0, 'unit' => 'шт', 'stock_min' => 100, 'stock_max' => 1000],
                ['code' => 'mat_syringe', 'name' => 'Шприц одноразовый 2 мл', 'category' => 'Расходники процедурного',
                    'price' => 12.0, 'unit' => 'шт', 'stock_min' => 50, 'stock_max' => 500],
                ['code' => 'mat_gloves', 'name' => 'Перчатки смотровые (пара)', 'category' => 'Расходники процедурного',
                    'price' => 8.0, 'unit' => 'пара', 'stock_min' => 100, 'stock_max' => 1000],
                ['code' => 'mat_wipes', 'name' => 'Салфетка спиртовая', 'category' => 'Расходники процедурного',
                    'price' => 3.0, 'unit' => 'шт', 'stock_min' => 200, 'stock_max' => 2000],
                ['code' => 'mat_gel', 'name' => 'Гель для УЗИ', 'category' => 'Расходники процедурного',
                    'price' => 90.0, 'unit' => 'туба', 'stock_min' => 10, 'stock_max' => 80],
                ['code' => 'mat_xray_sleeve', 'name' => 'Чехол для рентген-датчика', 'category' => 'Расходники стоматологии',
                    'price' => 45.0, 'unit' => 'шт', 'stock_min' => 50, 'stock_max' => 400],
                ['code' => 'mat_inj_filler', 'name' => 'Филлер ГК 1 мл (шприц)', 'category' => 'Инъекционные препараты',
                    'price' => 7800.0, 'unit' => 'шт', 'stock_min' => 5, 'stock_max' => 40],
                ['code' => 'mat_inj_toxin', 'name' => 'Нейротоксин (флакон)', 'category' => 'Инъекционные препараты',
                    'price' => 9200.0, 'unit' => 'шт', 'stock_min' => 3, 'stock_max' => 25],
                ['code' => 'mat_inj_biorev', 'name' => 'Препарат биоревитализации (ампула)', 'category' => 'Инъекционные препараты',
                    'price' => 4100.0, 'unit' => 'шт', 'stock_min' => 5, 'stock_max' => 40],
                ['code' => 'mat_inj_meso', 'name' => 'Мезококтейль (флакон)', 'category' => 'Инъекционные препараты',
                    'price' => 2600.0, 'unit' => 'шт', 'stock_min' => 5, 'stock_max' => 40],
                ['code' => 'mat_peel_kit', 'name' => 'Набор для срединного пилинга', 'category' => 'Инъекционные препараты',
                    'price' => 1800.0, 'unit' => 'наб', 'stock_min' => 5, 'stock_max' => 30],
            ],
            'copy' => [
                'catalog_descr' => 'Синтетический демо-каталог «{org}»',
                'rates_descr' => 'Ставки «{org}» с {from}',
                'rates_boost_descr' => 'Ставки «{org}» с {from} (пересмотр)',
                'acquisition_call_request' => 'Запись / вопрос по услугам клиники',
                'opening_visit' => 'Перенос истории: визит прошлого года',
                'booking_descr' => 'Предварительная запись: {service}',
                'order_comment' => 'Заявка с сайта клиники (демо)',
                'patient_fallback' => 'Пациент',
                'specialist_fallback' => 'специалист',
            ],
            'money' => self::moneyRu(),
            'docs' => self::docsRu(),
            'docs_org' => self::docsOrgRu(),
            'audio' => self::audioRu(),
            'feed' => self::feedRu(),
            'cosmo' => ClinicDemoCosmoPack::ru(),
            'name_surnames' => ['Иванов', 'Петров', 'Смирнов', 'Кузнецов', 'Попов', 'Васильев', 'Соколов', 'Михайлов',
                'Новиков', 'Фёдоров', 'Морозов', 'Волков', 'Алексеев', 'Лебедев', 'Семёнов', 'Егоров',
                'Павлов', 'Козлов', 'Степанов', 'Николаев', 'Орлов', 'Андреев', 'Макаров', 'Никитин',
                'Захаров', 'Зайцев', 'Соловьёв', 'Борисов', 'Яковлев', 'Григорьев', 'Романов', 'Воробьёв',
                'Сергеев', 'Кузьмин', 'Фролов', 'Александров', 'Дмитриев', 'Королёв', 'Гусев', 'Киселёв',
                'Ильин', 'Максимов', 'Поляков', 'Сорокин', 'Виноградов', 'Ковалёв', 'Белов', 'Медведев',
                'Антонов', 'Тарасов', 'Жуков', 'Баранов', 'Филиппов', 'Комаров', 'Давыдов', 'Беляев'],
            'name_male' => ['Александр', 'Алексей', 'Андрей', 'Антон', 'Артём', 'Борис', 'Вадим', 'Валентин',
                'Валерий', 'Василий', 'Виктор', 'Виталий', 'Владимир', 'Владислав', 'Дмитрий', 'Евгений',
                'Иван', 'Игорь', 'Илья', 'Кирилл', 'Максим', 'Михаил', 'Никита', 'Николай', 'Олег', 'Павел',
                'Пётр', 'Роман', 'Сергей', 'Юрий'],
            'name_female' => ['Александра', 'Анна', 'Валентина', 'Валерия', 'Вера', 'Виктория', 'Дарья',
                'Екатерина', 'Елена', 'Елизавета', 'Ирина', 'Ксения', 'Марина', 'Мария', 'Наталья',
                'Ольга', 'Полина', 'Светлана', 'София', 'Татьяна', 'Юлия'],
        ];
    }

    /** @return array<string,mixed> */
    private static function packEn(): array
    {
        return [
            'org' => 'Harmony Clinic',
            'roles' => [
                'director' => [
                    'name' => 'Clinic director',
                    'flags' => ['SUPERADMIN_ACCESS' => 1, 'CAN_BE_ASSIGNED' => 0, 'SHOW_IN_LOADS' => 0,
                        'CONTROL_ACCESS' => 1, 'SHOW_ADMINISTRATOR_DATA' => 1, 'CAN_SEE_SUM_OTHERS' => 1,
                        'SHOW_NEWS' => 1, 'SHOW_LOAD_LEVEL' => 1],
                ],
                'manager' => [
                    'name' => 'Manager',
                    'flags' => ['SUPERADMIN_ACCESS' => 0, 'CONTROL_ACCESS' => 1, 'CAN_BE_ASSIGNED' => 0,
                        'SHOW_IN_LOADS' => 0, 'SHOW_ADMINISTRATOR_DATA' => 1, 'CAN_SEE_SUM_OTHERS' => 1,
                        'SHOW_NEWS' => 1, 'SHOW_LOAD_LEVEL' => 1, 'EVT_ASSIGN' => 1,
                        'EVT_MODIFY' => 1, 'EVT_CREATE_NEW' => 1, 'EVT_DELETE' => 1],
                ],
                'admin' => [
                    'name' => 'Administrator',
                    'flags' => ['SUPERADMIN_ACCESS' => 0, 'CONTROL_ACCESS' => 0, 'CAN_BE_ASSIGNED' => 0,
                        'SHOW_IN_LOADS' => 0, 'SHOW_ADMINISTRATOR_DATA' => 1, 'CAN_SEE_SUM_OTHERS' => 0,
                        'SHOW_NEWS' => 1, 'EVT_ASSIGN' => 1, 'EVT_MODIFY' => 1, 'EVT_CREATE_NEW' => 1,
                        'EVT_DELETE' => 1, 'EVT_MONEY_DATA' => 1, 'CLIENT_BASE' => 1,
                        'EVT_CONTACT_DATA' => 1, 'EVT_DOC_LINKS' => 1],
                ],
                'doctor' => [
                    'name' => 'Doctor',
                    'flags' => ['SUPERADMIN_ACCESS' => 0, 'CAN_BE_ASSIGNED' => 1, 'SHOW_IN_LOADS' => 1,
                        'IS_DOCTOR' => 1, 'SHOW_NEWS' => 1, 'EVT_ASSIGN_MY' => 1, 'EVT_MODIFY' => 1,
                        'EVT_MY_ONLY' => 1, 'EVT_MONEY_DATA' => 1, 'CLIENT_BASE' => 1,
                        'EVT_CONTACT_DATA' => 1, 'SHOW_MEDINFO' => 1, 'EVT_DOC_LINKS' => 1],
                ],
                'nurse' => [
                    'name' => 'Nurse',
                    'flags' => ['SUPERADMIN_ACCESS' => 0, 'CAN_BE_ASSIGNED' => 1, 'SHOW_IN_LOADS' => 1,
                        'IS_DOCTOR' => 0, 'SHOW_NEWS' => 1, 'EVT_ASSIGN_MY' => 1, 'EVT_MODIFY' => 1,
                        'EVT_MY_ONLY' => 1, 'CLIENT_BASE' => 1, 'SHOW_MEDINFO' => 1],
                ],
            ],
            'staff' => self::staffSkeleton([
                'director' => ['Anna Sokolova', ''],
                'manager' => ['Dmitry Kravtsov', ''],
                'admin1' => ['Olga Lebedeva', ''],
                'admin2' => ['Ekaterina Morozova', ''],
                'admin3' => ['Natalia Zaytseva', ''],
                't_a' => ['Irina Volkova', 'GP'],
                't_b' => ['Pavel Nikitin', 'GP'],
                'cardio' => ['Svetlana Gromova', 'Cardiologist'],
                'neuro' => ['Maxim Orlov', 'Neurologist'],
                'uzi' => ['Marina Belova', 'Ultrasound'],
                'cosmo' => ['Alina Romanova', 'Cosmetologist'],
                'dentist' => ['Igor Savelyev', 'Dentist'],
                'nurse1' => ['Vera Tikhonova', 'Nurse'],
                'nurse2' => ['Daria Kuzmina', 'Nurse'],
            ]),
            'cabinets' => [
                ['name' => '101 · GP', 'descr' => 'General practice room', 'limit_min' => 15, 'limit_max' => 60],
                ['name' => '102 · Cardiology', 'descr' => 'Cardiology room with ECG', 'limit_min' => 15, 'limit_max' => 60],
                ['name' => '103 · Neurology', 'descr' => 'Neurology room', 'limit_min' => 15, 'limit_max' => 60],
                ['name' => '201 · Ultrasound', 'descr' => 'Ultrasound diagnostics', 'limit_min' => 20, 'limit_max' => 60],
                ['name' => '202 · Procedures', 'descr' => 'IV drips, injections, dressings', 'limit_min' => 10, 'limit_max' => 90],
                ['name' => '203 · Cosmetology', 'descr' => 'Cosmetologist room', 'limit_min' => 20, 'limit_max' => 90],
                ['name' => '301 · Dentistry', 'descr' => 'Dentist room', 'limit_min' => 20, 'limit_max' => 90],
            ],
            'procedure_types' => [
                'consult_th' => 'GP consultation',
                'consult_cd' => 'Cardiology consultation',
                'consult_nr' => 'Neurology consultation',
                'uzi' => 'Ultrasound diagnostics',
                'func' => 'Functional diagnostics',
                'nurse' => 'Procedures and nursing',
                'physio' => 'Physiotherapy',
                'cosmo' => 'Cosmetology',
                'dentistry' => 'Dentistry',
                'lab' => 'Laboratory diagnostics',
            ],
            'specialty_labels' => [
                't_a' => 'GP', 't_b' => 'GP', 'cardio' => 'cardiologist',
                'neuro' => 'neurologist', 'uzi' => 'ultrasound doctor', 'cosmo' => 'cosmetologist',
                'dentist' => 'dentist',
                'nurse1' => 'nurse', 'nurse2' => 'nurse',
            ],
            'services' => self::servicesSkeleton([
                'th_primary' => ['Initial GP consultation', 'Doctor consultations'],
                'th_repeat' => ['Follow-up GP consultation', 'Doctor consultations'],
                'cd_primary' => ['Initial cardiology consultation', 'Doctor consultations'],
                'cd_repeat' => ['Follow-up cardiology consultation', 'Doctor consultations'],
                'nr_primary' => ['Initial neurology consultation', 'Doctor consultations'],
                'nr_repeat' => ['Follow-up neurology consultation', 'Doctor consultations'],
                'ecg' => ['ECG', 'Functional diagnostics'],
                'ecg_text' => ['ECG with physician interpretation', 'Functional diagnostics'],
                'holter' => ['Holter ECG monitoring (24 h)', 'Functional diagnostics'],
                'abpm' => ['24-hour blood pressure monitoring', 'Functional diagnostics'],
                'us_abd' => ['Abdominal ultrasound', 'Ultrasound diagnostics'],
                'us_thyroid' => ['Thyroid ultrasound', 'Ultrasound diagnostics'],
                'us_echo' => ['Echocardiography', 'Ultrasound diagnostics'],
                'us_kidney' => ['Kidney and bladder ultrasound', 'Ultrasound diagnostics'],
                'us_vessels' => ['Neck vessels ultrasound', 'Ultrasound diagnostics'],
                'iv_drip' => ['IV drip', 'Procedures and nursing'],
                'inj_im' => ['Intramuscular injection', 'Procedures and nursing'],
                'blood' => ['Venous blood draw', 'Laboratory diagnostics'],
                'lab_cbc' => ['Complete blood count (CBC)', 'Laboratory diagnostics'],
                'lab_biochem' => ['Blood chemistry panel', 'Laboratory diagnostics'],
                'bandage' => ['Dressing', 'Procedures and nursing'],
                'physio' => ['Magnetotherapy', 'Procedures and nursing'],
                'nurse_consult' => ['Nurse consultation', 'Procedures and nursing'],
                'cs_consult' => ['Cosmetologist consultation', 'Cosmetology'],
                'cs_biorev' => ['Facial biorevitalization', 'Cosmetology'],
                'cs_meso' => ['Facial mesotherapy', 'Cosmetology'],
                'cs_botox' => ['Botulinum therapy (forehead and glabella)', 'Cosmetology'],
                'cs_lips' => ['Lip contouring', 'Cosmetology'],
                'cs_peel' => ['Chemical peel (medium)', 'Cosmetology'],
                'cs_review' => ['Cosmetology follow-up', 'Cosmetology'],
                'de_consult' => ['Initial dental consultation', 'Dentistry'],
                'de_hygiene' => ['Professional dental hygiene', 'Dentistry'],
                'de_caries' => ['Caries treatment (1 surface)', 'Dentistry'],
                'de_extract' => ['Simple tooth extraction', 'Dentistry'],
                'de_xray' => ['Periapical dental X-ray', 'Dentistry'],
                'de_review' => ['Dental follow-up', 'Dentistry'],
            ]),
            'materials' => [
                ['code' => 'mat_anesthetic', 'name' => 'Carpule anesthetic (articaine)', 'category' => 'Dental consumables',
                    'price' => 180.0, 'unit' => 'pcs', 'stock_min' => 20, 'stock_max' => 200],
                ['code' => 'mat_composite', 'name' => 'Composite filling material', 'category' => 'Dental consumables',
                    'price' => 450.0, 'unit' => 'pack', 'stock_min' => 10, 'stock_max' => 80],
                ['code' => 'mat_polish', 'name' => 'Polishing paste', 'category' => 'Dental consumables',
                    'price' => 320.0, 'unit' => 'tube', 'stock_min' => 5, 'stock_max' => 40],
                ['code' => 'mat_vacutainer', 'name' => 'Vacuum blood tube', 'category' => 'Lab consumables',
                    'price' => 25.0, 'unit' => 'pcs', 'stock_min' => 100, 'stock_max' => 1000],
                ['code' => 'mat_syringe', 'name' => 'Disposable syringe 2 ml', 'category' => 'Procedure consumables',
                    'price' => 12.0, 'unit' => 'pcs', 'stock_min' => 50, 'stock_max' => 500],
                ['code' => 'mat_gloves', 'name' => 'Exam gloves (pair)', 'category' => 'Procedure consumables',
                    'price' => 8.0, 'unit' => 'pair', 'stock_min' => 100, 'stock_max' => 1000],
                ['code' => 'mat_wipes', 'name' => 'Alcohol wipe', 'category' => 'Procedure consumables',
                    'price' => 3.0, 'unit' => 'pcs', 'stock_min' => 200, 'stock_max' => 2000],
                ['code' => 'mat_gel', 'name' => 'Ultrasound gel', 'category' => 'Procedure consumables',
                    'price' => 90.0, 'unit' => 'tube', 'stock_min' => 10, 'stock_max' => 80],
                ['code' => 'mat_xray_sleeve', 'name' => 'X-ray sensor sleeve', 'category' => 'Dental consumables',
                    'price' => 45.0, 'unit' => 'pcs', 'stock_min' => 50, 'stock_max' => 400],
                ['code' => 'mat_inj_filler', 'name' => 'HA filler 1 ml (syringe)', 'category' => 'Injectables',
                    'price' => 7800.0, 'unit' => 'pcs', 'stock_min' => 5, 'stock_max' => 40],
                ['code' => 'mat_inj_toxin', 'name' => 'Neurotoxin (vial)', 'category' => 'Injectables',
                    'price' => 9200.0, 'unit' => 'pcs', 'stock_min' => 3, 'stock_max' => 25],
                ['code' => 'mat_inj_biorev', 'name' => 'Biorevitalization ampoule', 'category' => 'Injectables',
                    'price' => 4100.0, 'unit' => 'pcs', 'stock_min' => 5, 'stock_max' => 40],
                ['code' => 'mat_inj_meso', 'name' => 'Meso cocktail (vial)', 'category' => 'Injectables',
                    'price' => 2600.0, 'unit' => 'pcs', 'stock_min' => 5, 'stock_max' => 40],
                ['code' => 'mat_peel_kit', 'name' => 'Medium peel kit', 'category' => 'Injectables',
                    'price' => 1800.0, 'unit' => 'kit', 'stock_min' => 5, 'stock_max' => 30],
            ],
            'copy' => [
                'catalog_descr' => 'Synthetic demo catalog «{org}»',
                'rates_descr' => 'Rates for «{org}» from {from}',
                'rates_boost_descr' => 'Rates for «{org}» from {from} (revision)',
                'acquisition_call_request' => 'Booking / question about clinic services',
                'opening_visit' => 'Imported history: a visit of the year before',
                'booking_descr' => 'Advance booking: {service}',
                'order_comment' => 'Clinic website request (demo)',
                'patient_fallback' => 'Patient',
                'specialist_fallback' => 'specialist',
            ],
            'money' => self::moneyEn(),
            'docs' => self::docsEn(),
            'docs_org' => self::docsOrgEn(),
            'audio' => self::audioEn(),
            'feed' => self::feedEn(),
            'cosmo' => ClinicDemoCosmoPack::en(),
            'name_surnames' => ['Smith', 'Johnson', 'Williams', 'Brown', 'Jones', 'Garcia', 'Miller', 'Davis',
                'Wilson', 'Anderson', 'Taylor', 'Thomas', 'Moore', 'Jackson', 'Martin', 'Lee',
                'Perez', 'Thompson', 'White', 'Harris', 'Sanchez', 'Clark', 'Ramirez', 'Lewis',
                'Robinson', 'Walker', 'Young', 'Allen', 'King', 'Wright', 'Scott', 'Torres',
                'Nguyen', 'Hill', 'Flores', 'Green', 'Adams', 'Nelson', 'Baker', 'Hall'],
            'name_male' => ['James', 'John', 'Robert', 'Michael', 'William', 'David', 'Richard', 'Joseph',
                'Thomas', 'Charles', 'Christopher', 'Daniel', 'Matthew', 'Anthony', 'Mark', 'Donald',
                'Steven', 'Paul', 'Andrew', 'Joshua', 'Kenneth', 'Kevin', 'Brian', 'George'],
            'name_female' => ['Mary', 'Patricia', 'Jennifer', 'Linda', 'Elizabeth', 'Barbara', 'Susan', 'Jessica',
                'Sarah', 'Karen', 'Nancy', 'Lisa', 'Betty', 'Margaret', 'Sandra', 'Ashley',
                'Dorothy', 'Kimberly', 'Emily', 'Donna', 'Michelle', 'Carol', 'Amanda', 'Melissa'],
        ];
    }

    /**
     * @param array<string,array{0:string,1:string}> $names
     * @return list<array<string,string>>
     */
    private static function staffSkeleton(array $names): array
    {
        $meta = [
            'director' => ['a.sokolova', 'director', '79161010101'],
            'manager' => ['d.kravtsov', 'manager', '79161010102'],
            'admin1' => ['o.lebedeva', 'admin', '79161010103'],
            'admin2' => ['e.morozova', 'admin', '79161010104'],
            'admin3' => ['n.zaytseva', 'admin', '79161010105'],
            't_a' => ['i.volkova', 'doctor', '79161010106'],
            't_b' => ['p.nikitin', 'doctor', '79161010107'],
            'cardio' => ['s.gromova', 'doctor', '79161010108'],
            'neuro' => ['m.orlov', 'doctor', '79161010109'],
            'uzi' => ['m.belova', 'doctor', '79161010110'],
            'nurse1' => ['v.tihonova', 'nurse', '79161010111'],
            'nurse2' => ['d.kuzmina', 'nurse', '79161010112'],
            'cosmo' => ['a.romanova', 'doctor', '79161010113'],
            'dentist' => ['i.savelyev', 'doctor', '79161010114'],
        ];
        $out = [];
        foreach ($meta as $key => $row) {
            $out[] = [
                'key' => $key,
                'login' => $row[0],
                'name' => $names[$key][0] ?? $key,
                'role' => $row[1],
                'tel' => $row[2],
                'specialty' => $names[$key][1] ?? '',
            ];
        }
        return $out;
    }

    /**
     * @param array<string,array{0:string,1:string}> $labels code => [name, category]
     * @return list<array<string,mixed>>
     */
    private static function servicesSkeleton(array $labels): array
    {
        $base = [
            'th_primary' => ['consult_th', 2200, 45, ['t_a', 't_b']],
            'th_repeat' => ['consult_th', 1600, 30, ['t_a', 't_b']],
            'cd_primary' => ['consult_cd', 2800, 45, ['cardio']],
            'cd_repeat' => ['consult_cd', 2000, 30, ['cardio']],
            'nr_primary' => ['consult_nr', 2700, 45, ['neuro']],
            'nr_repeat' => ['consult_nr', 1900, 30, ['neuro']],
            'ecg' => ['func', 900, 15, ['cardio', 't_a', 't_b']],
            'ecg_text' => ['func', 1400, 20, ['cardio']],
            'holter' => ['func', 4800, 40, ['cardio']],
            'abpm' => ['func', 3200, 30, ['cardio']],
            'us_abd' => ['uzi', 2600, 30, ['uzi']],
            'us_thyroid' => ['uzi', 2200, 25, ['uzi']],
            'us_echo' => ['uzi', 3400, 40, ['uzi', 'cardio']],
            'us_kidney' => ['uzi', 2300, 30, ['uzi']],
            'us_vessels' => ['uzi', 2900, 30, ['uzi']],
            'iv_drip' => ['nurse', 1800, 60, ['nurse1', 'nurse2']],
            'inj_im' => ['nurse', 600, 15, ['nurse1', 'nurse2']],
            'blood' => ['lab', 500, 10, ['nurse1', 'nurse2']],
            'bandage' => ['nurse', 900, 30, ['nurse1', 'nurse2']],
            'physio' => ['physio', 1200, 30, ['nurse2', 'neuro']],
            'nurse_consult' => ['nurse', 700, 20, ['nurse1', 'nurse2']],
            'cs_consult' => ['cosmo', 2500, 40, ['cosmo']],
            'cs_biorev' => ['cosmo', 9500, 45, ['cosmo']],
            'cs_meso' => ['cosmo', 6500, 45, ['cosmo']],
            'cs_botox' => ['cosmo', 14000, 30, ['cosmo']],
            'cs_lips' => ['cosmo', 18000, 60, ['cosmo']],
            'cs_peel' => ['cosmo', 5500, 40, ['cosmo']],
            'cs_review' => ['cosmo', 1500, 20, ['cosmo']],
            'lab_cbc' => ['lab', 900, 15, ['nurse1', 'nurse2']],
            'lab_biochem' => ['lab', 2200, 20, ['nurse1', 'nurse2']],
            'de_consult' => ['dentistry', 2500, 30, ['dentist']],
            'de_hygiene' => ['dentistry', 4500, 60, ['dentist']],
            'de_caries' => ['dentistry', 5500, 45, ['dentist']],
            'de_extract' => ['dentistry', 4000, 30, ['dentist']],
            'de_xray' => ['dentistry', 800, 10, ['dentist']],
            'de_review' => ['dentistry', 1500, 20, ['dentist']],
        ];
        $out = [];
        foreach ($base as $code => $row) {
            $out[] = [
                'code' => $code,
                'name' => $labels[$code][0] ?? $code,
                'category' => $labels[$code][1] ?? '',
                'type' => $row[0],
                'price' => $row[1],
                'minutes' => $row[2],
                'performers' => $row[3],
            ];
        }
        return $out;
    }

    /** @return array<string,string> */
    private static function docsOrgRu(): array
    {
        return [
            'name' => 'ООО «Клиника Гармония»',
            'short_name' => 'ООО «Клиника Гармония»',
            'brand' => 'Клиника Гармония',
            'inn' => '7708123456',
            'kpp' => '770801001',
            'ogrn' => '1027700123456',
            'ogrn_date' => '15.03.2018',
            'okpo' => '12345678',
            'registrar' => 'Межрайонная ИФНС России № 46 по г. Москве',
            'license' => 'Л041-01137-77/00345678',
            'license_date' => '20.04.2019',
            'license_issuer' => 'Департаментом здравоохранения города Москвы',
            'license_issuer_address' => 'г. Москва, Оружейный пер., д. 43',
            'license_scope' => 'при оказании первичной медико-санитарной помощи в амбулаторных условиях по: терапии, кардиологии, неврологии, ультразвуковой диагностике, косметологии, стоматологии, лабораторной диагностике, сестринскому делу',
            'address' => '129090, г. Москва, ул. Щепкина, д. 10, стр. 1',
            'city' => 'Москва',
            'region' => 'город Москва',
            'region_genitive' => 'города Москвы',
            'phone' => '+7 (495) 120-45-67',
            'site' => 'https://harmony-clinic.demo',
            'domain' => 'harmony-clinic.demo',
            'director_genitive' => 'Соколовой Анны Викторовны',
            'director_short' => 'Соколова А.В.',
            'director_short_genitive' => 'Соколовой А.В.',
            'bank' => 'ПАО «Сбербанк»',
            'account' => '40702810938000012345',
            'corr_account' => '30101810400000000225',
            'bik' => '044525225',
            'signature' => '',
        ];
    }

    /** @return array<string,string> */
    private static function docsOrgEn(): array
    {
        return [
            'name' => 'Harmony Clinic LLC',
            'short_name' => 'Harmony Clinic LLC',
            'brand' => 'Harmony Clinic',
            'inn' => '7708123456',
            'kpp' => '770801001',
            'ogrn' => '1027700123456',
            'ogrn_date' => '15.03.2018',
            'okpo' => '12345678',
            'registrar' => 'Moscow Tax Inspectorate No. 46',
            'license' => 'L041-01137-77/00345678',
            'license_date' => '20.04.2019',
            'license_issuer' => 'Moscow Department of Health',
            'license_issuer_address' => '43 Oruzheyny Lane, Moscow',
            'license_scope' => 'primary outpatient care: general practice, cardiology, neurology, ultrasound, cosmetology, dentistry, laboratory diagnostics, nursing',
            'address' => '10/1 Schepkina St, Moscow, 129090',
            'city' => 'Moscow',
            'region' => 'Moscow',
            'region_genitive' => 'Moscow',
            'phone' => '+7 (495) 120-45-67',
            'site' => 'https://harmony-clinic.demo',
            'domain' => 'harmony-clinic.demo',
            'director_genitive' => 'Anna Sokolova',
            'director_short' => 'A. Sokolova',
            'director_short_genitive' => 'A. Sokolova',
            'bank' => 'Sberbank PJSC',
            'account' => '40702810938000012345',
            'corr_account' => '30101810400000000225',
            'bik' => '044525225',
            'signature' => '',
        ];
    }

    /** @return array<string,mixed> */
    private static function moneyRu(): array
    {
        return [
            'bank' => 'Банк', 'cash' => 'Касса',
            'folder_in' => 'Доход', 'folder_out' => 'Расход', 'folder_ops' => 'Операционная деятельность', 'folder_inv' => 'Инвестиционная деятельность', 'folder_fin' => 'Финансирование',
            'revenue' => 'Выручка от услуг',
            'revenue_lab' => 'Выручка лаборатории', 'revenue_dent' => 'Выручка стоматологии',
            'fund_lab' => 'Лаборатория', 'fund_dent' => 'Стоматология',
            'fund_lab_rule' => 'Начисление: лаборатория', 'fund_dent_rule' => 'Начисление: стоматология',
            'rent' => 'Аренда', 'ads' => 'Реклама и маркетинг',
            'supplies' => 'Расходные материалы', 'equipment' => 'Оборудование и лизинг',
            'salary' => 'Оплата труда (банк)', 'salary_cash' => 'Оплата труда (касса)',
            'salary_doc' => 'ФОТ врачи (банк)', 'salary_aup' => 'ФОТ АУП (банк)',
            'it' => 'IT и телеком', 'hr' => 'Персонал и обучение',
            'other' => 'Прочие операционные расходы',
            'owner_draw' => 'Вывод прибыли учредителям',
            'capital' => 'Вклад собственника',
            'transfer' => 'Перевод между счетами',
            'ledger_descr' => 'Синтетический демо-учёт «{org}»',
            'folder_descr' => 'Группа статей демо-учёта',
            'revenue_cash' => 'Выручка за {date} (касса)',
            'revenue_bank' => 'Выручка за {date} (безналичная оплата)',
            'revenue_deferred' => 'Выручка за {date} (оплата по счёту, отсрочка)',
            'salary_label' => 'Оклад: {month}',
            'commission_label' => 'Процент от услуг: {month}',
            'cash_sweep' => 'Инкассация кассы',
            'rent_tpl' => 'Аренда помещения, %s',
            'equipment_tpl' => 'Лизинг диагностического оборудования, %s',
            'owner_draw_tpl' => 'Вывод прибыли учредителям, %s',
        ];
    }

    /** @return array<string,mixed> */
    private static function moneyEn(): array
    {
        return [
            'bank' => 'Bank', 'cash' => 'Cash desk',
            'folder_in' => 'Income', 'folder_out' => 'Expense', 'folder_ops' => 'Operating activity', 'folder_inv' => 'Investing activity', 'folder_fin' => 'Financing',
            'revenue' => 'Service revenue',
            'revenue_lab' => 'Laboratory revenue', 'revenue_dent' => 'Dentistry revenue',
            'fund_lab' => 'Laboratory', 'fund_dent' => 'Dentistry',
            'fund_lab_rule' => 'Accrual: laboratory', 'fund_dent_rule' => 'Accrual: dentistry',
            'rent' => 'Rent', 'ads' => 'Ads and marketing',
            'supplies' => 'Consumables', 'equipment' => 'Equipment and leasing',
            'salary' => 'Payroll (bank)', 'salary_cash' => 'Payroll (cash)',
            'salary_doc' => 'Payroll doctors (bank)', 'salary_aup' => 'Payroll admin (bank)',
            'it' => 'IT and telecom', 'hr' => 'HR and training',
            'other' => 'Other operating expenses',
            'owner_draw' => 'Owner profit draw',
            'capital' => 'Owner contribution',
            'transfer' => 'Transfer between accounts',
            'ledger_descr' => 'Synthetic demo ledger «{org}»',
            'folder_descr' => 'Demo ledger group',
            'revenue_cash' => 'Revenue for {date} (cash)',
            'revenue_bank' => 'Revenue for {date} (card/transfer)',
            'revenue_deferred' => 'Revenue for {date} (invoice, deferred)',
            'salary_label' => 'Salary: {month}',
            'commission_label' => 'Service commission: {month}',
            'cash_sweep' => 'Cash desk remittance',
            'rent_tpl' => 'Premises rent, %s',
            'equipment_tpl' => 'Diagnostic equipment lease, %s',
            'owner_draw_tpl' => 'Owner profit draw, %s',
        ];
    }

    /** @return array<string,mixed> */
    private static function docsRu(): array
    {
        return [
            // Fills standard docs defs (medcard_profile / medcard_visit) for form 025/u print.
            'profile_samples' => [
                [
                    'oms_policy' => '7700 123456789',
                    'snils' => '112-233-445 95',
                    'insurer' => 'ООО «Демо-Страх»',
                    'marital_status' => '3',
                    'education' => '6',
                    'employment' => '1',
                    'work_place' => 'ООО «Демо Офис»',
                    'work_position' => 'специалист',
                    'ana_life' => 'Рос и развивался соответственно возрасту. Хронические заболевания отрицает. Травм и операций не было. Вредные привычки отрицает.',
                    'ana_alerg' => 'Не отягощён',
                    'obj_skin' => 'Чистые, обычной окраски, без высыпаний',
                    'obj_sliz' => 'Розовые, влажные, без патологии',
                    'obj_nogot' => 'Без видимых изменений',
                    'height_cm' => '172',
                    'weight_kg' => '74',
                    'blood_group' => 'A',
                    'rh_factor' => '+',
                    'diagnosis' => 'J06.9',
                ],
                [
                    'oms_policy' => '7700 987654321',
                    'snils' => '156-789-012 34',
                    'insurer' => 'АО «Страховая демо»',
                    'marital_status' => '2',
                    'education' => '5',
                    'employment' => '2',
                    'work_place' => 'ИП Иванов',
                    'work_position' => 'менеджер',
                    'ana_life' => 'Наследственность не отягощена. Перенесённые: ОРВИ. Хронический гастрит вне обострения. Аллергия на пенициллин.',
                    'ana_gyno' => 'menses с 13 лет, регулярные, без особенностей; беременностей 1, родов 1',
                    'ana_alerg' => 'Аллергия на пенициллин',
                    'obj_skin' => 'Чистые, умеренно влажные, тургор сохранён',
                    'obj_sliz' => 'Бледно-розовые, без налётов',
                    'obj_nogot' => 'Без деформаций и грибкового поражения',
                    'height_cm' => '164',
                    'weight_kg' => '61',
                    'blood_group' => 'B',
                    'rh_factor' => '-',
                    'diagnosis' => 'K30',
                ],
            ],
            'visit_samples' => [
                [
                    'complaints' => 'Слабость, головная боль в течение недели, повышение температуры до 37,4.',
                    'ana_gen' => 'Симптомы появились после переохлаждения, самостоятельно принимал жаропонижающее.',
                    'ana_obj' => 'Общее состояние удовлетворительное. Зев умеренно гиперемирован. В лёгких дыхание везикулярное. АД 120/80, пульс 72.',
                    'dia_codes' => 'J06.9 Острая респираторная инфекция верхних дыхательных путей неуточнённая',
                    'health_group' => '2',
                    'recommends' => 'Обильное питьё, симптоматическая терапия. Повторный приём при сохранении температуры.',
                ],
                [
                    'complaints' => 'Дискомфорт в эпигастрии после еды, тошнота.',
                    'ana_gen' => 'Погрешности в диете, ранее не обследовался.',
                    'ana_obj' => 'Живот мягкий, умеренно болезненный в эпигастрии. Печень не увеличена. АД 118/76, пульс 68.',
                    'dia_codes' => 'K30 Функциональная диспепсия',
                    'health_group' => '2',
                    'recommends' => 'Диета, направление на УЗИ органов брюшной полости и гастроскопию.',
                ],
                [
                    'complaints' => 'Перебои в работе сердца, одышка при нагрузке.',
                    'ana_gen' => 'Эпизоды в течение месяца, к кардиологу обращается впервые.',
                    'ana_obj' => 'Тоны сердца ритмичные, ЧСС 78. АД 132/84. Отёков нет.',
                    'dia_codes' => 'I47.1 Наджелудочковая тахикардия',
                    'comorbid' => 'I10',
                    'health_group' => '3',
                    'recommends' => 'ЭКГ, холтер по показаниям, коррекция режима. Контроль АД.',
                ],
            ],
            // Legacy alias for older ClinicDemoDocs callers.
            'samples' => [
                ['complaints' => 'Слабость, головная боль в течение недели, повышение температуры до 37,4.',
                    'anamnesis' => 'Симптомы появились после переохлаждения, самостоятельно принимал жаропонижающее.',
                    'objective' => 'Общее состояние удовлетворительное. Зев умеренно гиперемирован. В лёгких дыхание везикулярное.',
                    'diagnosis' => 'J06.9 Острая респираторная инфекция верхних дыхательных путей неуточнённая',
                    'recommendations' => 'Обильное питьё, симптоматическая терапия. Повторный приём при сохранении температуры.'],
                ['complaints' => 'Дискомфорт в эпигастрии после еды, тошнота.',
                    'anamnesis' => 'Погрешности в диете, ранее не обследовался.',
                    'objective' => 'Живот мягкий, умеренно болезненный в эпигастрии. Печень не увеличена.',
                    'diagnosis' => 'K30 Функциональная диспепсия',
                    'recommendations' => 'Диета, направление на УЗИ органов брюшной полости и гастроскопию.'],
            ],
        ];
    }

    /** @return array<string,mixed> */
    private static function docsEn(): array
    {
        return [
            'profile_samples' => [
                [
                    'oms_policy' => '7700 123456789',
                    'snils' => '112-233-445 95',
                    'insurer' => 'Demo Insurance Co.',
                    'marital_status' => '3',
                    'education' => '6',
                    'employment' => '1',
                    'work_place' => 'Demo Office LLC',
                    'work_position' => 'Specialist',
                    'ana_life' => 'Grew and developed normally. Denies chronic disease. No surgeries or injuries. Denies substance use.',
                    'ana_alerg' => 'None known',
                    'obj_skin' => 'Clean, normal color, no rash',
                    'obj_sliz' => 'Pink, moist, no pathology',
                    'obj_nogot' => 'Without visible changes',
                    'height_cm' => '172',
                    'weight_kg' => '74',
                    'blood_group' => 'A',
                    'rh_factor' => '+',
                    'diagnosis' => 'J06.9',
                ],
                [
                    'oms_policy' => '7700 987654321',
                    'snils' => '156-789-012 34',
                    'insurer' => 'Demo Mutual',
                    'marital_status' => '2',
                    'education' => '5',
                    'employment' => '2',
                    'work_place' => 'Demo Trading',
                    'work_position' => 'Manager',
                    'ana_life' => 'Family history unremarkable. Past URI. Chronic gastritis in remission. Penicillin allergy.',
                    'ana_gyno' => 'menses from age 13, regular; pregnancies 1, births 1',
                    'ana_alerg' => 'Penicillin allergy',
                    'obj_skin' => 'Clean, mildly moist, turgor preserved',
                    'obj_sliz' => 'Pale pink, no plaques',
                    'obj_nogot' => 'No deformity or fungal involvement',
                    'height_cm' => '164',
                    'weight_kg' => '61',
                    'blood_group' => 'B',
                    'rh_factor' => '-',
                    'diagnosis' => 'K30',
                ],
            ],
            'visit_samples' => [
                [
                    'complaints' => 'Weakness and headache for a week, temperature up to 37.4°C.',
                    'ana_gen' => 'Symptoms after getting cold; took antipyretics on their own.',
                    'ana_obj' => 'General condition satisfactory. Mild pharyngeal hyperemia. Vesicular breath sounds. BP 120/80, pulse 72.',
                    'dia_codes' => 'J06.9 Acute upper respiratory infection, unspecified',
                    'health_group' => '2',
                    'recommends' => 'Fluids, symptomatic therapy. Return if fever persists.',
                ],
                [
                    'complaints' => 'Epigastric discomfort after meals, nausea.',
                    'ana_gen' => 'Dietary excesses; no prior workup.',
                    'ana_obj' => 'Soft abdomen, mild epigastric tenderness. Liver not enlarged. BP 118/76, pulse 68.',
                    'dia_codes' => 'K30 Functional dyspepsia',
                    'health_group' => '2',
                    'recommends' => 'Diet; refer for abdominal ultrasound and gastroscopy.',
                ],
                [
                    'complaints' => 'Heart palpitations, dyspnea on exertion.',
                    'ana_gen' => 'Episodes for a month; first cardiology visit.',
                    'ana_obj' => 'Regular heart sounds, HR 78. BP 132/84. No edema.',
                    'dia_codes' => 'I47.1 Supraventricular tachycardia',
                    'comorbid' => 'I10',
                    'health_group' => '3',
                    'recommends' => 'ECG, Holter if indicated, lifestyle adjustment. Monitor BP.',
                ],
            ],
            'samples' => [
                ['complaints' => 'Weakness and headache for a week, temperature up to 37.4°C.',
                    'anamnesis' => 'Symptoms after getting cold; took antipyretics on their own.',
                    'objective' => 'General condition satisfactory. Mild pharyngeal hyperemia. Vesicular breath sounds.',
                    'diagnosis' => 'J06.9 Acute upper respiratory infection, unspecified',
                    'recommendations' => 'Fluids, symptomatic therapy. Return if fever persists.'],
                ['complaints' => 'Epigastric discomfort after meals, nausea.',
                    'anamnesis' => 'Dietary excesses; no prior workup.',
                    'objective' => 'Soft abdomen, mild epigastric tenderness. Liver not enlarged.',
                    'diagnosis' => 'K30 Functional dyspepsia',
                    'recommendations' => 'Diet; refer for abdominal ultrasound and gastroscopy.'],
            ],
        ];
    }

    /** @return array<string,mixed> */
    private static function audioRu(): array
    {
        return [
            'complaints' => [
                't_a' => ['беспокоит слабость и головная боль', 'температура держится третий день', 'дискомфорт в животе после еды'],
                't_b' => ['беспокоит боль в горле', 'заложенность носа и кашель', 'периодическое головокружение'],
                'cardio' => ['беспокоят перебои в работе сердца', 'одышка при нагрузке', 'давящая боль за грудиной'],
                'neuro' => ['беспокоят головные боли', 'боль в пояснице после нагрузки', 'онемение в руке'],
                'uzi' => ['пришёл на плановое обследование', 'направлен на УЗИ терапевтом', 'беспокоит дискомфорт в правом подреберье'],
                'cosmo' => ['хочу освежить кожу лица', 'беспокоят мимические морщины на лбу', 'сухость и тусклый цвет лица'],
                'dentist' => ['беспокоит зубная боль', 'нужна профессиональная чистка', 'откололся кусочек зуба'],
                'nurse1' => ['пришёл на процедуру по назначению врача', 'нужно сдать кровь на анализ'],
                'nurse2' => ['пришёл на перевязку', 'назначена капельница'],
            ],
            'dicts' => [
                'payment' => ['Оплата и касса', 'Способы оплаты, QR и наличные', '#16a34a'],
                'booking' => ['Запись на приём', 'Предложение времени и напоминания', '#2563eb'],
                'service' => ['Сервис и вежливость', 'Приветствие, прощание, эмпатия', '#7c3aed'],
            ],
            'keys' => [
                'payment' => ['наличные', 'QR-код', 'картой', 'переводом', 'оплата'],
                'booking' => ['записаться', 'перенести', 'напомним', 'свободное время'],
                'service' => ['здравствуйте', 'до свидания', 'подскажите', 'пожалуйста'],
            ],
            'reminders' => ['не опаздывайте, пожалуйста', 'приходите за пятнадцать минут', 'возьмите с собой полис',
                'не забудьте результаты анализов', 'возьмите предыдущие заключения'],
            'items_fallback' => 'консультация',
        ];
    }

    /** @return array<string,mixed> */
    private static function audioEn(): array
    {
        return [
            'complaints' => [
                't_a' => ['complains of weakness and headache', 'fever for the third day', 'discomfort after meals'],
                't_b' => ['sore throat', 'nasal congestion and cough', 'occasional dizziness'],
                'cardio' => ['heart palpitations', 'shortness of breath on exertion', 'pressing chest pain'],
                'neuro' => ['headaches', 'lower back pain after strain', 'numbness in the arm'],
                'uzi' => ['came for a scheduled exam', 'referred for ultrasound by GP', 'right upper quadrant discomfort'],
                'cosmo' => ['wants to refresh facial skin', 'forehead expression lines', 'dry and dull skin'],
                'dentist' => ['tooth pain', 'needs a professional cleaning', 'chipped a piece of tooth'],
                'nurse1' => ['came for a procedure as ordered', 'needs a blood draw'],
                'nurse2' => ['came for a dressing change', 'IV drip prescribed'],
            ],
            'dicts' => [
                'payment' => ['Payment and cashier', 'Payment methods, QR and cash', '#16a34a'],
                'booking' => ['Appointment booking', 'Offering times and reminders', '#2563eb'],
                'service' => ['Service and courtesy', 'Greeting, farewell, empathy', '#7c3aed'],
            ],
            'keys' => [
                'payment' => ['cash', 'QR code', 'by card', 'transfer', 'payment'],
                'booking' => ['book', 'reschedule', 'we will remind', 'open slot'],
                'service' => ['hello', 'goodbye', 'please', 'thank you'],
            ],
            'reminders' => ['please do not be late', 'arrive fifteen minutes early', 'bring your insurance card',
                'do not forget lab results', 'bring prior reports'],
            'items_fallback' => 'consultation',
        ];
    }

    /**
     * Home feed. Placeholders: {org}, {patient} (tickets only), staff keys ({director}, {t_a}…).
     * age = days before anchor; deadline = days from today (negative = overdue);
     * repeat = add a second, older and closed copy with another patient.
     *
     * @return array<string,mixed>
     */
    private static function feedRu(): array
    {
        return [
            'statuses' => [
                'new' => ['Новая', '#2563eb', 'optional'],
                'work' => ['В работе', '#f59e0b', 'optional'],
                'wait' => ['Ждёт ответа', '#a855f7', 'optional'],
                'done' => ['Выполнено', '#16a34a', 'forbidden'],
            ],
            'done_reply' => 'Сделано, закрываю.',
            'articles' => [
                [
                    'from' => 'director', 'age' => 0,
                    'title' => 'Санитарный день 20 ноября',
                    'short' => 'Приём не ведётся: генеральная уборка и поверка оборудования.',
                    'body' => '<p>Коллеги, 20 ноября клиника закрыта для пациентов. С 9:00 — генеральная уборка, с 13:00 — поверка оборудования в кабинетах кардиолога и УЗИ.</p><p>Администраторы переносят записи на ближайшие свободные окна и предупреждают пациентов.</p>',
                    'checklist' => ['Перенести записи с 20.11', 'Предупредить пациентов по SMS', '+Заказать клининг', 'Подготовить кабинеты к поверке'],
                    'comments' => [
                        ['from' => 'admin1', 'text' => 'Записи на 20-е перенесла, осталось 4 пациента — обзвоню завтра утром.'],
                        ['from' => 'nurse1', 'text' => 'Процедурный подготовим 19-го вечером.'],
                        ['from' => 'director', 'text' => 'Спасибо! Напоминаю: 19-го уходим не позже 19:00.'],
                    ],
                ],
                [
                    'from' => 'manager', 'age' => 1,
                    'title' => 'Новые правила записи на УЗИ',
                    'short' => 'Подготовка пациента, длительность исследований и интервалы.',
                    'body' => '<p>С понедельника УЗИ брюшной полости записываем только на утро (до 12:00) — исследование проводится натощак.</p><ul><li>Брюшная полость — 30 минут, натощак.</li><li>Щитовидная железа и сосуды шеи — 20 минут, без подготовки.</li><li>Между исследованиями — 5 минут на обработку датчика.</li></ul>',
                    'comments' => [
                        ['from' => 'uzi', 'text' => 'Добавлю памятку по подготовке в шаблон SMS-напоминания.'],
                        ['from' => 'admin2', 'text' => 'Учтём при записи, спасибо!'],
                    ],
                ],
                [
                    'from' => 'director', 'age' => 2,
                    'title' => 'Итоги октября',
                    'short' => 'Визиты, отмены и что улучшаем в ноябре.',
                    'body' => '<p>Октябрь закрыли хорошо: визитов больше, чем в сентябре, кардиология и УЗИ загружены почти полностью.</p><p>В ноябре работаем над двумя вещами: сокращаем ожидание у кабинетов и уменьшаем неявки — напоминание за день до визита обязательно.</p>',
                    'comments' => [
                        ['from' => 'manager', 'text' => 'Отдельно спасибо кабинету УЗИ — меньше всего отмен.'],
                        ['from' => 'cardio', 'text' => 'Предлагаю добавить чек-ап «Здоровое сердце» в акции.'],
                        ['from' => 'director', 'text' => '{cardio}, отличная идея — запускаем.'],
                    ],
                ],
                [
                    'from' => 'manager', 'age' => 3,
                    'title' => 'Скрипт телефонного разговора администратора',
                    'short' => 'Приветствие, уточнение жалобы, запись и напоминание.',
                    'body' => '<p>Единый порядок разговора для всех администраторов. Проверяйте себя по чеклисту.</p><p>Цель — записать пациента к нужному специалисту за один звонок и не забыть про документы.</p>',
                    'checklist' => ['+Представиться и назвать клинику', '+Уточнить жалобу и нужного специалиста', 'Спросить про полис ДМС', 'Предложить два ближайших окна', 'Напомнить о документах и подготовке', 'Назвать время визита и попрощаться'],
                    'comments' => [
                        ['from' => 'admin3', 'text' => 'Можно добавить вопрос про ДМС в начале разговора?'],
                        ['from' => 'manager', 'text' => 'Да, добавил третьим пунктом.'],
                    ],
                ],
                [
                    'from' => 't_a', 'age' => 4,
                    'title' => 'Памятка: медкарта 025/у в системе',
                    'short' => 'Что заполняет врач, что — регистратура, что подставляется само.',
                    'body' => '<p>Паспортные данные и полис вносит регистратура до приёма. Врач заполняет жалобы, анамнез, диагноз по МКБ-10 и рекомендации.</p><p>Код МКБ выбирается из справочника, ФИО врача и должность подставляются автоматически. Печать — кнопкой «Печать» в карточке документа.</p>',
                    'comments' => [
                        ['from' => 't_b', 'text' => 'Удобно, что МКБ подставляется из справочника.'],
                        ['from' => 'admin1', 'text' => 'Паспортные данные заполняем на ресепшене до приёма — так быстрее.'],
                    ],
                ],
                [
                    'from' => 'director', 'age' => 6,
                    'title' => 'Акция ноября: чек-ап «Здоровое сердце»',
                    'short' => 'Консультация кардиолога + ЭКГ + ЭхоКГ со скидкой 15%.',
                    'body' => '<p>До конца ноября комплексное обследование сердца со скидкой 15%: консультация кардиолога, ЭКГ с расшифровкой и ЭхоКГ в один день.</p><p>Запись — на вторник и четверг после 14:00.</p>',
                    'comments' => [
                        ['from' => 'cardio', 'text' => 'Слоты на чек-ап — вторник и четверг после 14:00, по два в день.'],
                        ['from' => 'admin2', 'text' => 'Добавила в скрипт записи.'],
                    ],
                ],
                [
                    'from' => 'manager', 'age' => 8,
                    'title' => 'График отпусков на 2027 год',
                    'short' => 'Пожелания по отпускам — до 1 декабря.',
                    'body' => '<p>Пожалуйста, до 1 декабря напишите в комментариях желаемые даты отпуска. Не больше двух врачей одной специальности одновременно.</p>',
                    'comments' => [
                        ['from' => 'neuro', 'text' => 'Хочу две недели в июле.'],
                        ['from' => 'nurse2', 'text' => 'Мне удобнее май.'],
                        ['from' => 't_b', 'text' => 'Август, вторая половина.'],
                    ],
                ],
                [
                    'from' => 'nurse1', 'age' => 10,
                    'title' => 'Порядок обработки процедурного кабинета',
                    'short' => 'Ежедневная и генеральная обработка, журнал кварцевания.',
                    'body' => '<p>Текущая обработка — после каждого пациента, заключительная — в конце смены. Генеральная — раз в неделю, по субботам.</p>',
                    'checklist' => ['+Обработка поверхностей после каждого пациента', '+Кварцевание 30 минут, запись в журнал', 'Генеральная уборка по субботам', 'Проверка сроков антисептиков'],
                ],
                [
                    'from' => 'director', 'age' => 13,
                    'title' => 'Добро пожаловать в {org}',
                    'short' => 'Где календарь, медкарты, заявки и отчёты.',
                    'body' => '<p>Запись пациентов — в «Календаре», медкарты и договоры — в «Документах», внутренние задачи — в «Заявках». Отчёты по выручке и загрузке — в разделе «БизнесАналитика».</p><p>Вопросы по системе пишите в личные сообщения {manager}.</p>',
                    'comments' => [
                        ['from' => 'admin1', 'text' => 'Разобрались за полдня, всё понятно.'],
                        ['from' => 'uzi', 'text' => 'Нравится, что заключение сразу видно в карте пациента.'],
                    ],
                ],
            ],
            'tickets' => [
                [
                    'title' => 'Перезвонить пациенту по результатам УЗИ: {patient}',
                    'short' => 'Заключение готово, нужна запись к терапевту.',
                    'body' => '<p>Пациент {patient}: заключение УЗИ в медкарте. Записать на консультацию терапевта на этой неделе.</p>',
                    'curator' => 'uzi', 'resp' => 'admin1', 'status' => 'new', 'age' => 0, 'deadline' => 0, 'repeat' => true,
                    'comments' => [
                        ['from' => 'uzi', 'text' => 'Заключение в карте, срочности нет, но лучше не затягивать.'],
                        ['from' => 'admin1', 'text' => 'Набрала — не ответили. Перезвоню после обеда.'],
                    ],
                ],
                [
                    'title' => 'Не печатает принтер в кабинете терапевта',
                    'short' => 'Направления приходится печатать в регистратуре.',
                    'body' => '<p>С утра принтер в кабинете {t_a} не печатает — пишет «замените картридж».</p>',
                    'curator' => 't_a', 'resp' => 'manager', 'status' => 'work', 'age' => 1, 'deadline' => 1,
                    'comments' => [
                        ['from' => 't_a', 'text' => 'Пока печатаю через регистратуру, но это неудобно.'],
                        ['from' => 'manager', 'text' => 'Картридж заказал, привезут завтра до 12:00.'],
                        ['from' => 't_a', 'text' => 'Спасибо!'],
                    ],
                ],
                [
                    'title' => 'Закупка расходников для процедурного кабинета',
                    'short' => 'Перчатки, шприцы, салфетки — заканчиваются.',
                    'body' => '<p>Остатков хватит на 3–4 дня. Нужна закупка по списку.</p>',
                    'curator' => 'nurse1', 'resp' => 'manager', 'status' => 'wait', 'age' => 2, 'deadline' => 3,
                    'checklist' => ['+Перчатки нитриловые M — 10 упаковок', 'Шприцы 5 мл — 500 шт.', 'Спиртовые салфетки — 20 упаковок', 'Пластырь фиксирующий — 10 рулонов'],
                    'comments' => [
                        ['from' => 'nurse1', 'text' => 'Перчаток осталось на три дня.'],
                        ['from' => 'manager', 'text' => 'Счёт у поставщика, ждём оплату.'],
                    ],
                ],
                [
                    'title' => 'Поверка ЭКГ-аппарата в кабинете кардиолога',
                    'short' => 'Срок поверки истекает — без неё работать нельзя.',
                    'body' => '<p>Свидетельство о поверке действительно до конца месяца. Нужно согласовать выезд поверителя.</p>',
                    'curator' => 'cardio', 'resp' => 'manager', 'status' => 'new', 'age' => 3, 'deadline' => -1,
                    'comments' => [
                        ['from' => 'cardio', 'text' => 'Без поверки ЭКГ снимать нельзя, а чек-ап уже идёт.'],
                        ['from' => 'director', 'text' => '{manager}, это приоритет — проконтролируйте, пожалуйста.'],
                    ],
                ],
                [
                    'title' => 'График смен на декабрь',
                    'short' => 'Собрать пожелания, учесть отпуска и субботы.',
                    'body' => '<p>Опубликовать график в разделе «Смены» до 25 ноября.</p>',
                    'curator' => 'director', 'resp' => 'manager', 'status' => 'work', 'age' => 4, 'deadline' => 5,
                    'checklist' => ['+Собрать пожелания врачей', '+Учесть отпуска', 'Согласовать субботние смены', 'Опубликовать в «Сменах»'],
                    'comments' => [
                        ['from' => 'manager', 'text' => 'Пожелания собрал от всех, кроме кабинета УЗИ.'],
                        ['from' => 'uzi', 'text' => 'Мне в декабре нужны свободные 14-е и 15-е.'],
                        ['from' => 'manager', 'text' => 'Учёл.'],
                    ],
                ],
                [
                    'title' => 'Жалоба: долгое ожидание у кабинета невролога ({patient})',
                    'short' => 'Пациент ждал приёма больше 30 минут.',
                    'body' => '<p>Пациент {patient} оставил жалобу на ресепшене: ожидание у кабинета невролога более 30 минут.</p>',
                    'curator' => 'director', 'resp' => 'admin3', 'status' => 'wait', 'age' => 2, 'deadline' => 1, 'repeat' => true,
                    'comments' => [
                        ['from' => 'admin3', 'text' => 'Приём задержался из-за сложного случая. Извинились, предложили скидку на следующий визит.'],
                        ['from' => 'neuro', 'text' => 'Подтверждаю: предыдущему пациенту понадобился дополнительный осмотр.'],
                        ['from' => 'director', 'text' => 'Ждём обратной связи от пациента и закрываем.'],
                    ],
                ],
                [
                    'title' => 'Обновить прайс на сайте: функциональная диагностика',
                    'short' => 'Новые цены на ЭКГ и холтер.',
                    'body' => '<p>Цены в каталоге уже обновлены, нужно проверить страницу на сайте.</p>',
                    'curator' => 'manager', 'resp' => 'admin2', 'status' => 'done', 'age' => 6,
                    'comments' => [
                        ['from' => 'admin2', 'text' => 'Цены на ЭКГ и холтер обновлены, на сайте проверила.'],
                    ],
                ],
                [
                    'title' => 'Реестр для страховой компании за октябрь',
                    'short' => 'Выгрузить визиты ДМС и сверить с договорами.',
                    'body' => '<p>Реестр нужно отправить в страховую до конца недели.</p>',
                    'curator' => 'director', 'resp' => 'admin1', 'status' => 'work', 'age' => 5, 'deadline' => 2,
                    'checklist' => ['+Выгрузить визиты ДМС', 'Сверить с договорами', 'Подписать у директора', 'Отправить в страховую'],
                    'comments' => [
                        ['from' => 'admin1', 'text' => 'Нашла три визита без номера полиса — уточняю у пациентов.'],
                    ],
                ],
                [
                    'title' => 'Списать просроченные препараты',
                    'short' => 'Процедурный кабинет, 7 позиций.',
                    'body' => '<p>Список позиций — в акте. Нужна подпись управляющего.</p>',
                    'curator' => 'nurse2', 'resp' => 'nurse1', 'status' => 'new', 'age' => 1, 'deadline' => 2,
                    'comments' => [
                        ['from' => 'nurse2', 'text' => 'Акт распечатан, лежит в процедурном.'],
                    ],
                ],
                [
                    'title' => 'Напомнить о повторном визите к кардиологу: {patient}',
                    'short' => 'Контроль через две недели после смены терапии.',
                    'body' => '<p>Пациент {patient}: повторный визит к кардиологу с результатами суточного мониторирования.</p>',
                    'curator' => 'cardio', 'resp' => 'admin2', 'status' => 'new', 'age' => 0, 'deadline' => 1, 'repeat' => true,
                    'comments' => [
                        ['from' => 'cardio', 'text' => 'Перед визитом обязательно холтер, запишите на день раньше.'],
                    ],
                ],
                [
                    'title' => 'Настроить напоминания о записи в Telegram',
                    'short' => 'Бот подключён, нужен текст напоминания.',
                    'body' => '<p>Напоминание за сутки до визита: дата, время, врач, адрес и телефон регистратуры.</p>',
                    'curator' => 'director', 'resp' => 'manager', 'status' => 'wait', 'age' => 7, 'deadline' => 7,
                    'comments' => [
                        ['from' => 'manager', 'text' => 'Бот подключён, жду согласования текста.'],
                        ['from' => 'director', 'text' => 'Коротко: дата, время, врач, адрес и телефон. Без рекламы.'],
                    ],
                ],
                [
                    'title' => 'Заменить лампу в кабинете УЗИ',
                    'short' => 'Мигает верхний свет.',
                    'body' => '<p>Верхний свет мигает, мешает работе.</p>',
                    'curator' => 'uzi', 'resp' => 'manager', 'status' => 'done', 'age' => 3,
                    'comments' => [
                        ['from' => 'manager', 'text' => 'Заменили.'],
                        ['from' => 'uzi', 'text' => 'Спасибо, теперь отлично.'],
                    ],
                ],
                [
                    'title' => 'Оформить медкарту 025/у: {patient}',
                    'short' => 'Новый пациент, нужен анамнез.',
                    'body' => '<p>Пациент {patient} записан впервые. Паспортные данные внесены, анамнез заполнит врач.</p>',
                    'curator' => 'admin1', 'resp' => 't_b', 'status' => 'work', 'age' => 0, 'deadline' => 0, 'repeat' => true,
                    'comments' => [
                        ['from' => 'admin1', 'text' => 'Паспорт и полис внесены.'],
                        ['from' => 't_b', 'text' => 'Анамнез заполню после приёма.'],
                    ],
                ],
                [
                    'title' => 'Проверить запас бланков согласий',
                    'short' => 'Информированное согласие на медвмешательство.',
                    'body' => '<p>Проверить остаток бланков на ресепшене и в кабинетах, при необходимости распечатать из «Документов».</p>',
                    'curator' => 'manager', 'resp' => 'admin3', 'status' => 'new', 'age' => 1, 'deadline' => 3,
                ],
            ],
            'messages' => [
                [
                    'from' => 'director', 'to' => 'manager', 'age' => 0,
                    'subject' => 'Встреча по итогам недели',
                    'body' => '<p>{manager}, давайте в пятницу в 17:00 обсудим загрузку врачей и неявки.</p>',
                    'replies' => [
                        ['from' => 'manager', 'text' => 'Да, подготовлю цифры по загрузке.'],
                        ['from' => 'director', 'text' => 'Отлично, жду.'],
                    ],
                ],
                [
                    'from' => 'manager', 'to' => 'admin1', 'age' => 0,
                    'subject' => 'Пациент на 15:30 к терапевту',
                    'body' => '<p>{admin1}, пациент на 15:30 просит перенести на 16:00 — посмотрите, пожалуйста.</p>',
                    'replies' => [
                        ['from' => 'admin1', 'text' => 'Перенесла на 16:00, пациент согласен.'],
                        ['from' => 'manager', 'text' => 'Спасибо!'],
                    ],
                ],
                [
                    'from' => 't_a', 'to' => 'nurse1', 'age' => 1,
                    'subject' => 'Забор крови перед приёмом',
                    'body' => '<p>{nurse1}, завтра первому пациенту нужен забор крови до приёма.</p>',
                    'replies' => [
                        ['from' => 'nurse1', 'text' => 'Сделаю в 8:45, пробирки подготовлены.'],
                    ],
                ],
                [
                    'from' => 'cardio', 'to' => 'uzi', 'age' => 1,
                    'subject' => 'ЭхоКГ вне очереди',
                    'body' => '<p>{uzi}, можете сегодня посмотреть моего пациента на ЭхоКГ?</p>',
                    'replies' => [
                        ['from' => 'uzi', 'text' => 'Возьму в 13:30, в окне между пациентами.'],
                        ['from' => 'cardio', 'text' => 'Благодарю!'],
                    ],
                ],
                [
                    'from' => 'admin2', 'to' => 'director', 'age' => 2,
                    'subject' => 'Отзыв на картах',
                    'body' => '<p>{director}, появился отзыв с тремя звёздами — пациент недоволен ожиданием.</p>',
                    'replies' => [
                        ['from' => 'director', 'text' => 'Ответим от имени клиники. Подготовьте текст.'],
                        ['from' => 'admin2', 'text' => 'Черновик прислала, посмотрите, пожалуйста.'],
                        ['from' => 'director', 'text' => 'Согласовано, публикуйте.'],
                    ],
                ],
                [
                    'from' => 'director', 'to' => 't_b', 'age' => 2,
                    'subject' => 'Обучение по медкартам',
                    'body' => '<p>{t_b}, сможете провести для врачей короткое обучение по электронной медкарте?</p>',
                    'replies' => [
                        ['from' => 't_b', 'text' => 'Готов в четверг после приёма, минут на 30.'],
                    ],
                ],
                [
                    'from' => 'manager', 'to' => 'nurse2', 'age' => 3,
                    'subject' => 'Инвентаризация процедурного',
                    'body' => '<p>{nurse2}, нужна инвентаризация расходников до конца недели.</p>',
                    'replies' => [
                        ['from' => 'nurse2', 'text' => 'Начну в субботу после приёма.'],
                        ['from' => 'manager', 'text' => 'Хорошо, спасибо.'],
                    ],
                ],
                [
                    'from' => 'admin3', 'to' => 'neuro', 'age' => 1,
                    'subject' => 'Пациент просит справку',
                    'body' => '<p>{neuro}, пациент после приёма просит справку для работы.</p>',
                    'replies' => [
                        ['from' => 'neuro', 'text' => 'Подготовлю к концу приёма.'],
                    ],
                ],
                [
                    'from' => 'director', 'to' => 'admin', 'age' => 0,
                    'subject' => 'Доступы для нового администратора',
                    'body' => '<p>С понедельника выходит новый администратор ресепшена — нужна учётная запись.</p>',
                    'replies' => [
                        ['from' => 'admin', 'text' => 'Учётку создам, права — как у администратора ресепшена.'],
                        ['from' => 'director', 'text' => 'Спасибо.'],
                    ],
                ],
                [
                    'from' => 'director', 'to' => 'demo', 'age' => 0,
                    'subject' => 'Добро пожаловать в {org}',
                    'body' => '<p>Это демо-клиника. Загляните в «Календарь», «Документы» (медкарты 025/у), «Заявки» и «БизнесАналитику».</p>',
                ],
            ],
        ];
    }

    /** @return array<string,mixed> */
    private static function feedEn(): array
    {
        return [
            'statuses' => [
                'new' => ['New', '#2563eb', 'optional'],
                'work' => ['In progress', '#f59e0b', 'optional'],
                'wait' => ['Waiting', '#a855f7', 'optional'],
                'done' => ['Done', '#16a34a', 'forbidden'],
            ],
            'done_reply' => 'Done, closing.',
            'articles' => [
                [
                    'from' => 'director', 'age' => 0,
                    'title' => 'Maintenance day on November 20',
                    'short' => 'No appointments: deep cleaning and equipment calibration.',
                    'body' => '<p>Colleagues, the clinic is closed to patients on November 20. Deep cleaning from 9:00, equipment calibration in cardiology and ultrasound from 13:00.</p><p>Front desk moves bookings to the nearest free slots and notifies patients.</p>',
                    'checklist' => ['Move bookings from Nov 20', 'Notify patients by SMS', '+Book the cleaning crew', 'Prepare rooms for calibration'],
                    'comments' => [
                        ['from' => 'admin1', 'text' => 'Moved the 20th bookings, 4 patients left — will call tomorrow morning.'],
                        ['from' => 'nurse1', 'text' => 'We will prepare the treatment room on the evening of the 19th.'],
                        ['from' => 'director', 'text' => 'Thanks! Reminder: on the 19th we leave by 19:00.'],
                    ],
                ],
                [
                    'from' => 'manager', 'age' => 1,
                    'title' => 'New ultrasound booking rules',
                    'short' => 'Patient preparation, exam length and gaps.',
                    'body' => '<p>From Monday abdominal ultrasound is booked in the morning only (before 12:00) — fasting is required.</p><ul><li>Abdomen — 30 minutes, fasting.</li><li>Thyroid and neck vessels — 20 minutes, no preparation.</li><li>5 minutes between exams for probe cleaning.</li></ul>',
                    'comments' => [
                        ['from' => 'uzi', 'text' => 'I will add the preparation note to the SMS reminder template.'],
                        ['from' => 'admin2', 'text' => 'Noted for bookings, thanks!'],
                    ],
                ],
                [
                    'from' => 'director', 'age' => 2,
                    'title' => 'October results',
                    'short' => 'Visits, cancellations and what we improve in November.',
                    'body' => '<p>October went well: more visits than in September, cardiology and ultrasound almost fully booked.</p><p>In November we focus on two things: shorter waiting at the door and fewer no-shows — a reminder the day before is mandatory.</p>',
                    'comments' => [
                        ['from' => 'manager', 'text' => 'Special thanks to ultrasound — the fewest cancellations.'],
                        ['from' => 'cardio', 'text' => 'Let us add a "Healthy heart" check-up to promotions.'],
                        ['from' => 'director', 'text' => 'Great idea — launching it.'],
                    ],
                ],
                [
                    'from' => 'manager', 'age' => 3,
                    'title' => 'Front desk phone script',
                    'short' => 'Greeting, complaint, booking and reminder.',
                    'body' => '<p>One call flow for all front desk staff. Check yourself against the checklist.</p><p>The goal is to book the right specialist in one call and not forget the documents.</p>',
                    'checklist' => ['+Introduce yourself and the clinic', '+Clarify the complaint and specialist', 'Ask about insurance', 'Offer the two nearest slots', 'Remind about documents and preparation', 'Confirm the visit time and say goodbye'],
                    'comments' => [
                        ['from' => 'admin3', 'text' => 'Can we ask about insurance early in the call?'],
                        ['from' => 'manager', 'text' => 'Yes, added as step three.'],
                    ],
                ],
                [
                    'from' => 't_a', 'age' => 4,
                    'title' => 'How-to: outpatient medical record in the system',
                    'short' => 'What the doctor fills, what the front desk fills, what is automatic.',
                    'body' => '<p>The front desk enters passport and insurance data before the visit. The doctor fills complaints, history, ICD-10 diagnosis and recommendations.</p><p>The ICD code comes from the directory; doctor name and position are filled automatically. Print with the "Print" button on the document card.</p>',
                    'comments' => [
                        ['from' => 't_b', 'text' => 'Handy that ICD codes come from the directory.'],
                        ['from' => 'admin1', 'text' => 'We fill passport data at the front desk before the visit — faster.'],
                    ],
                ],
                [
                    'from' => 'director', 'age' => 6,
                    'title' => 'November promo: "Healthy heart" check-up',
                    'short' => 'Cardiologist + ECG + echocardiography, 15% off.',
                    'body' => '<p>Until the end of November: cardiologist consultation, ECG with interpretation and echocardiography in one day, 15% off.</p><p>Booking on Tuesdays and Thursdays after 14:00.</p>',
                    'comments' => [
                        ['from' => 'cardio', 'text' => 'Check-up slots: Tuesday and Thursday after 14:00, two per day.'],
                        ['from' => 'admin2', 'text' => 'Added to the booking script.'],
                    ],
                ],
                [
                    'from' => 'manager', 'age' => 8,
                    'title' => 'Vacation schedule 2027',
                    'short' => 'Vacation requests until December 1.',
                    'body' => '<p>Please post your preferred vacation dates in the comments by December 1. No more than two doctors of the same specialty at once.</p>',
                    'comments' => [
                        ['from' => 'neuro', 'text' => 'Two weeks in July, please.'],
                        ['from' => 'nurse2', 'text' => 'May works best for me.'],
                        ['from' => 't_b', 'text' => 'Second half of August.'],
                    ],
                ],
                [
                    'from' => 'nurse1', 'age' => 10,
                    'title' => 'Treatment room disinfection routine',
                    'short' => 'Daily and weekly cleaning, UV log.',
                    'body' => '<p>Routine cleaning after each patient, final cleaning at the end of the shift. Deep cleaning weekly on Saturdays.</p>',
                    'checklist' => ['+Wipe surfaces after each patient', '+UV lamp 30 minutes, log entry', 'Deep cleaning on Saturdays', 'Check antiseptic expiry dates'],
                ],
                [
                    'from' => 'director', 'age' => 13,
                    'title' => 'Welcome to {org}',
                    'short' => 'Where to find the calendar, records, tickets and reports.',
                    'body' => '<p>Book patients in "Calendar", medical records and contracts live in "Documents", internal tasks in "Tickets". Revenue and workload reports are in "Business analytics".</p><p>Questions about the system — send a personal message to {manager}.</p>',
                    'comments' => [
                        ['from' => 'admin1', 'text' => 'Figured it out in half a day, all clear.'],
                        ['from' => 'uzi', 'text' => 'I like that the report shows up right in the patient record.'],
                    ],
                ],
            ],
            'tickets' => [
                [
                    'title' => 'Call patient about ultrasound results: {patient}',
                    'short' => 'Report is ready, book a GP visit.',
                    'body' => '<p>Patient {patient}: ultrasound report is in the record. Book a GP consultation this week.</p>',
                    'curator' => 'uzi', 'resp' => 'admin1', 'status' => 'new', 'age' => 0, 'deadline' => 0, 'repeat' => true,
                    'comments' => [
                        ['from' => 'uzi', 'text' => 'Report is in the record — not urgent, but do not delay.'],
                        ['from' => 'admin1', 'text' => 'Called — no answer. Will try again after lunch.'],
                    ],
                ],
                [
                    'title' => 'Printer not working in the GP office',
                    'short' => 'Referrals have to be printed at the front desk.',
                    'body' => '<p>Since this morning the printer in {t_a}\'s office says "replace cartridge".</p>',
                    'curator' => 't_a', 'resp' => 'manager', 'status' => 'work', 'age' => 1, 'deadline' => 1,
                    'comments' => [
                        ['from' => 't_a', 'text' => 'Printing at the front desk for now, not convenient.'],
                        ['from' => 'manager', 'text' => 'Cartridge ordered, delivery tomorrow before 12:00.'],
                        ['from' => 't_a', 'text' => 'Thanks!'],
                    ],
                ],
                [
                    'title' => 'Treatment room supplies purchase',
                    'short' => 'Gloves, syringes, wipes — running low.',
                    'body' => '<p>Stock lasts 3–4 days. Purchase per the list.</p>',
                    'curator' => 'nurse1', 'resp' => 'manager', 'status' => 'wait', 'age' => 2, 'deadline' => 3,
                    'checklist' => ['+Nitrile gloves M — 10 boxes', 'Syringes 5 ml — 500 pcs', 'Alcohol wipes — 20 packs', 'Medical tape — 10 rolls'],
                    'comments' => [
                        ['from' => 'nurse1', 'text' => 'Gloves left for three days.'],
                        ['from' => 'manager', 'text' => 'Invoice is with the supplier, waiting for payment.'],
                    ],
                ],
                [
                    'title' => 'ECG machine calibration in cardiology',
                    'short' => 'Calibration expires — cannot work without it.',
                    'body' => '<p>The calibration certificate is valid until the end of the month. Schedule the technician visit.</p>',
                    'curator' => 'cardio', 'resp' => 'manager', 'status' => 'new', 'age' => 3, 'deadline' => -1,
                    'comments' => [
                        ['from' => 'cardio', 'text' => 'No ECG without calibration, and the check-up promo is running.'],
                        ['from' => 'director', 'text' => '{manager}, this is a priority — please follow up.'],
                    ],
                ],
                [
                    'title' => 'December shift schedule',
                    'short' => 'Collect preferences, account for vacations and Saturdays.',
                    'body' => '<p>Publish the schedule in "Shifts" by November 25.</p>',
                    'curator' => 'director', 'resp' => 'manager', 'status' => 'work', 'age' => 4, 'deadline' => 5,
                    'checklist' => ['+Collect doctors\' preferences', '+Account for vacations', 'Agree Saturday shifts', 'Publish in "Shifts"'],
                    'comments' => [
                        ['from' => 'manager', 'text' => 'Preferences collected from everyone except ultrasound.'],
                        ['from' => 'uzi', 'text' => 'I need December 14 and 15 off.'],
                        ['from' => 'manager', 'text' => 'Noted.'],
                    ],
                ],
                [
                    'title' => 'Complaint: long wait at the neurologist ({patient})',
                    'short' => 'Patient waited more than 30 minutes.',
                    'body' => '<p>Patient {patient} complained at the front desk: waited over 30 minutes at the neurologist\'s door.</p>',
                    'curator' => 'director', 'resp' => 'admin3', 'status' => 'wait', 'age' => 2, 'deadline' => 1, 'repeat' => true,
                    'comments' => [
                        ['from' => 'admin3', 'text' => 'The visit ran late because of a complex case. We apologized and offered a discount next time.'],
                        ['from' => 'neuro', 'text' => 'Confirmed: the previous patient needed an extra examination.'],
                        ['from' => 'director', 'text' => 'Waiting for the patient\'s feedback, then close.'],
                    ],
                ],
                [
                    'title' => 'Update website prices: functional diagnostics',
                    'short' => 'New ECG and Holter prices.',
                    'body' => '<p>Catalog prices are updated, check the website page.</p>',
                    'curator' => 'manager', 'resp' => 'admin2', 'status' => 'done', 'age' => 6,
                    'comments' => [
                        ['from' => 'admin2', 'text' => 'ECG and Holter prices updated, checked on the website.'],
                    ],
                ],
                [
                    'title' => 'October register for the insurance company',
                    'short' => 'Export insured visits and reconcile with contracts.',
                    'body' => '<p>Send the register to the insurer by the end of the week.</p>',
                    'curator' => 'director', 'resp' => 'admin1', 'status' => 'work', 'age' => 5, 'deadline' => 2,
                    'checklist' => ['+Export insured visits', 'Reconcile with contracts', 'Get director\'s signature', 'Send to the insurer'],
                    'comments' => [
                        ['from' => 'admin1', 'text' => 'Found three visits without a policy number — checking with patients.'],
                    ],
                ],
                [
                    'title' => 'Write off expired medicines',
                    'short' => 'Treatment room, 7 items.',
                    'body' => '<p>The item list is in the act. Manager\'s signature needed.</p>',
                    'curator' => 'nurse2', 'resp' => 'nurse1', 'status' => 'new', 'age' => 1, 'deadline' => 2,
                    'comments' => [
                        ['from' => 'nurse2', 'text' => 'The act is printed and in the treatment room.'],
                    ],
                ],
                [
                    'title' => 'Remind about cardiology follow-up: {patient}',
                    'short' => 'Follow-up two weeks after therapy change.',
                    'body' => '<p>Patient {patient}: follow-up with the cardiologist with 24-hour monitoring results.</p>',
                    'curator' => 'cardio', 'resp' => 'admin2', 'status' => 'new', 'age' => 0, 'deadline' => 1, 'repeat' => true,
                    'comments' => [
                        ['from' => 'cardio', 'text' => 'Holter is required before the visit — book it a day earlier.'],
                    ],
                ],
                [
                    'title' => 'Set up Telegram booking reminders',
                    'short' => 'Bot is connected, reminder text needed.',
                    'body' => '<p>Reminder one day before the visit: date, time, doctor, address and front desk phone.</p>',
                    'curator' => 'director', 'resp' => 'manager', 'status' => 'wait', 'age' => 7, 'deadline' => 7,
                    'comments' => [
                        ['from' => 'manager', 'text' => 'Bot connected, waiting for the text approval.'],
                        ['from' => 'director', 'text' => 'Short: date, time, doctor, address and phone. No ads.'],
                    ],
                ],
                [
                    'title' => 'Replace the lamp in the ultrasound room',
                    'short' => 'Ceiling light is flickering.',
                    'body' => '<p>The ceiling light flickers and gets in the way.</p>',
                    'curator' => 'uzi', 'resp' => 'manager', 'status' => 'done', 'age' => 3,
                    'comments' => [
                        ['from' => 'manager', 'text' => 'Replaced.'],
                        ['from' => 'uzi', 'text' => 'Thanks, much better now.'],
                    ],
                ],
                [
                    'title' => 'Open an outpatient record: {patient}',
                    'short' => 'New patient, history needed.',
                    'body' => '<p>Patient {patient} is booked for the first time. Passport data is in, the doctor fills the history.</p>',
                    'curator' => 'admin1', 'resp' => 't_b', 'status' => 'work', 'age' => 0, 'deadline' => 0, 'repeat' => true,
                    'comments' => [
                        ['from' => 'admin1', 'text' => 'Passport and insurance entered.'],
                        ['from' => 't_b', 'text' => 'Will fill the history after the visit.'],
                    ],
                ],
                [
                    'title' => 'Check consent form stock',
                    'short' => 'Informed consent for medical intervention.',
                    'body' => '<p>Check the forms at the front desk and in the offices; print more from "Documents" if needed.</p>',
                    'curator' => 'manager', 'resp' => 'admin3', 'status' => 'new', 'age' => 1, 'deadline' => 3,
                ],
            ],
            'messages' => [
                [
                    'from' => 'director', 'to' => 'manager', 'age' => 0,
                    'subject' => 'Weekly review meeting',
                    'body' => '<p>{manager}, let us discuss doctor workload and no-shows on Friday at 17:00.</p>',
                    'replies' => [
                        ['from' => 'manager', 'text' => 'Sure, I will prepare the workload numbers.'],
                        ['from' => 'director', 'text' => 'Great, see you.'],
                    ],
                ],
                [
                    'from' => 'manager', 'to' => 'admin1', 'age' => 0,
                    'subject' => 'GP patient at 15:30',
                    'body' => '<p>{admin1}, the 15:30 patient asks to move to 16:00 — please check.</p>',
                    'replies' => [
                        ['from' => 'admin1', 'text' => 'Moved to 16:00, the patient agreed.'],
                        ['from' => 'manager', 'text' => 'Thanks!'],
                    ],
                ],
                [
                    'from' => 't_a', 'to' => 'nurse1', 'age' => 1,
                    'subject' => 'Blood draw before the visit',
                    'body' => '<p>{nurse1}, tomorrow\'s first patient needs a blood draw before the visit.</p>',
                    'replies' => [
                        ['from' => 'nurse1', 'text' => 'At 8:45, tubes are ready.'],
                    ],
                ],
                [
                    'from' => 'cardio', 'to' => 'uzi', 'age' => 1,
                    'subject' => 'Urgent echocardiography',
                    'body' => '<p>{uzi}, could you see my patient for echo today?</p>',
                    'replies' => [
                        ['from' => 'uzi', 'text' => 'I can take them at 13:30 between patients.'],
                        ['from' => 'cardio', 'text' => 'Thank you!'],
                    ],
                ],
                [
                    'from' => 'admin2', 'to' => 'director', 'age' => 2,
                    'subject' => 'Review on maps',
                    'body' => '<p>{director}, a three-star review appeared — the patient is unhappy about waiting.</p>',
                    'replies' => [
                        ['from' => 'director', 'text' => 'We reply on behalf of the clinic. Please draft the text.'],
                        ['from' => 'admin2', 'text' => 'Draft sent, please take a look.'],
                        ['from' => 'director', 'text' => 'Approved, publish it.'],
                    ],
                ],
                [
                    'from' => 'director', 'to' => 't_b', 'age' => 2,
                    'subject' => 'Medical records training',
                    'body' => '<p>{t_b}, could you run a short training on electronic records for the doctors?</p>',
                    'replies' => [
                        ['from' => 't_b', 'text' => 'Thursday after appointments, about 30 minutes.'],
                    ],
                ],
                [
                    'from' => 'manager', 'to' => 'nurse2', 'age' => 3,
                    'subject' => 'Treatment room inventory',
                    'body' => '<p>{nurse2}, we need a supplies inventory by the end of the week.</p>',
                    'replies' => [
                        ['from' => 'nurse2', 'text' => 'Starting on Saturday after appointments.'],
                        ['from' => 'manager', 'text' => 'Good, thanks.'],
                    ],
                ],
                [
                    'from' => 'admin3', 'to' => 'neuro', 'age' => 1,
                    'subject' => 'Patient asks for a certificate',
                    'body' => '<p>{neuro}, a patient asks for a sick-note certificate after the visit.</p>',
                    'replies' => [
                        ['from' => 'neuro', 'text' => 'Will prepare it by the end of the visit.'],
                    ],
                ],
                [
                    'from' => 'director', 'to' => 'admin', 'age' => 0,
                    'subject' => 'Access for the new receptionist',
                    'body' => '<p>A new front desk receptionist starts on Monday — an account is needed.</p>',
                    'replies' => [
                        ['from' => 'admin', 'text' => 'Will create it with front desk permissions.'],
                        ['from' => 'director', 'text' => 'Thanks.'],
                    ],
                ],
                [
                    'from' => 'director', 'to' => 'demo', 'age' => 0,
                    'subject' => 'Welcome to {org}',
                    'body' => '<p>This is a demo clinic. Have a look at "Calendar", "Documents" (outpatient records), "Tickets" and "Business analytics".</p>',
                ],
            ],
        ];
    }
}
