<?php
declare(strict_types=1);

/** A small clinic whose numbers can be checked by hand. Shared by model_check.php and write_fixture.php. */
$article = static function (int $id, string $code, string $name, string $kind, string $section, string $behavior, float $amount): array {
    return [
        'id' => $id, 'code' => $code, 'name' => $name, 'kind' => $kind, 'section' => $section, 'section_label' => $section,
        'behavior' => $behavior, 'ads' => $kind === 'mkt', 'owner' => $kind === 'own', 'pct' => 0.0, 'amount' => $amount,
    ];
};
// new = 200 × 0.5 = 100; visits = 100 × 2 + 400 × 1.25 = 700; services = 700 × 2000 = 1 400 000; ads = 200 × 500 = 100 000.
$base = [
    'v' => PlannerFormulas::VERSION,
    'leads' => 200.0, 'cpl' => 500.0, 'conversion' => 0.5, 'clients_repeat' => 400.0,
    'rebook_share' => 0.25, 'rebook_base' => 0.25, 'extra_visits' => 1.6,
    'visits_per_new' => 2.0, 'visits_per_repeat' => 1.25, 'visits_other' => 0.0,
    'avg_check' => 2000.0, 'programs' => 50000.0, 'other_cash' => 0.0,
    'services' => 1400000.0, 'visits' => 700.0, 'cash' => 1450000.0,
    'hours_per_visit' => 0.5, 'capacity_hours' => 500.0, 'load_cap_pct' => 90.0, 'limit_pct' => 30.0,
    'articles' => PlannerBaseline::linkArticles([
        $article(1, 'ADS', 'Ads', 'mkt', 'fixed', 'var', 100000.0),
        $article(2, 'PAYROLL_SPEC', 'Doctors payroll', 'fot', 'variable', 'var', 420000.0),
        $article(3, 'INSD', 'Insurance, doctors', 'fot', 'variable', 'var', 42000.0),
        $article(4, 'SUPPLIES', 'Supplies', 'opex', 'variable', 'var', 70000.0),
        $article(5, 'PAYROLL_ADMIN', 'Office payroll', 'fot', 'fixed', 'fixed', 200000.0),
        $article(6, 'INSA', 'Insurance, office', 'fot', 'fixed', 'fixed', 20000.0),
        $article(7, 'RENT', 'Rent', 'opex', 'fixed', 'fixed', 150000.0),
        $article(8, 'OWNER', 'Owner', 'own', 'below', 'var', 145000.0),
    ], ['ads' => 100000.0, 'cash' => 1450000.0, 'services' => 1400000.0, 'visits' => 700.0]),
    'directions' => [
        ['id' => 1, 'name' => 'A', 'amount' => 840000.0, 'share' => 0.6],
        ['id' => 2, 'name' => 'B', 'amount' => 560000.0, 'share' => 0.4],
    ],
];

return $base;
