#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Clinic demo funnel + budget layer (ClinicDemo stages prehistory / acquisition / budget). Read-only.
 * Always: the public demo module and its agent doc do not reference private instance packs (on-disk modules
 * absent from modules-catalog.json). On a seeded clinic stand: leads ≥ new clients and a lead price ≥ 1500 every month, repeat clients
 * every month, a budget plan for all 12 months of the year, income plan services sum ≈ target,
 * non-zero target / plan / fact on the year sheet for the past months.
 * Exit: 0 ok, 1 fail; SKIP of the seeded part when demo is off, app.demo_readonly=0, the clinic manifest is
 * absent or budget is off.
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    echo ($ok ? 'OK  ' : 'FAIL ') . $msg . "\n";
    if (!$ok) {
        $failed++;
    }
};

$root = dirname(__DIR__);
$private = ['fp_berd' => true, 'likespa' => true];
$privateEnv = getenv('PRIVATE_MODULES');
if (is_string($privateEnv)) {
    foreach (explode(',', $privateEnv) as $p) {
        $p = trim($p);
        if ($p !== '' && preg_match('/^[a-z][a-z0-9_]*$/', $p)) {
            $private[$p] = true;
        }
    }
}
$shipped = [];
foreach (glob($root . '/modules/*/module.json') ?: [] as $mf) {
    $sid = basename(dirname($mf));
    if ($sid !== '' && !isset($private[$sid])) {
        $shipped[$sid] = true;
    }
}
// Plain-word ids (e.g. `sheets`) only count as a module reference: path, quoted id / permission prefix,
// table prefix, class prefix. Compound ids also match as bare words.
$needles = [];
foreach (glob($root . '/modules/*/module.json') ?: [] as $file) {
    $id = basename(dirname($file));
    if (isset($shipped[$id])) {
        continue;
    }
    $q = preg_quote($id, '/');
    $camel = preg_quote(str_replace('_', '', ucwords($id, '_')), '/');
    $needles[] = 'modules\/' . $q . '\b';
    $needles[] = '[\'"]' . $q . '[\'".]';
    $needles[] = '\bbase_' . $q . '_';
    $needles[] = '\b' . $camel . '[A-Z]';
    if (strpos($id, '_') !== false) {
        $needles[] = '\b' . $q . '\b';
        $needles[] = '\b' . $camel . '\b';
    }
}
$hits = [];
if ($needles !== []) {
    $files = [$root . '/modules/demo/docs/agent.md'];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/modules/demo', FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() && preg_match('/\.(php|json|md|js|css|ini)$/', $f->getFilename())) {
            $files[] = $f->getPathname();
        }
    }
    $re = '/(' . implode('|', array_unique($needles)) . ')/';
    foreach ($files as $file) {
        if (is_file($file) && preg_match($re, (string)file_get_contents($file), $m)) {
            $hits[] = substr($file, strlen($root) + 1) . ' (' . $m[1] . ')';
        }
    }
}
$assert($hits === [], 'public demo does not reference private packs' . ($hits !== [] ? ': ' . implode(', ', $hits) : ''));

$manifestPath = $root . '/var/demo/clinic-manifest.json';
if (!ModuleManager::isEnabled('demo') || !class_exists('DemoMode', false) || !DemoMode::readonly()) {
    echo "SKIP seeded checks: demo off or app.demo_readonly=0\n";
    exit($failed > 0 ? 1 : 0);
}
$manifest = json_decode((string)@file_get_contents($manifestPath), true);
$done = is_array($manifest) ? (array)($manifest['kv']['done_stages'] ?? []) : [];
if (!is_array($manifest) || empty($done['prehistory'])) {
    echo "SKIP seeded checks: no clinic manifest with the prehistory stage (demo seed --profile=clinic)\n";
    exit($failed > 0 ? 1 : 0);
}
if (!ModuleManager::isEnabled('budget') || !class_exists('BudgetPlan', false) || !BudgetPlan::ready()) {
    echo "SKIP seeded checks: budget off\n";
    exit($failed > 0 ? 1 : 0);
}
foreach (['BudgetIncomeFacts', 'BudgetIncomePlansRepository', 'BudgetHistory'] as $cls) {
    if (!class_exists($cls, false)) {
        require_once base_path('modules/budget/lib/' . $cls . '.php');
    }
}

$now = DemoMode::now();
$year = (int)date('Y', $now);
$curYm = date('Y-m', $now);
$firstYm = '';
$st = Database::pdo()->prepare('SELECT MIN(DTSTART) FROM base_procedures WHERE ENABLED > 0 AND DTSTART >= ?');
$st->execute([(int)strtotime($year . '-01-01 00:00:00')]);
$minTs = (int)$st->fetchColumn();
if ($minTs > 0) {
    $firstYm = date('Y-m', $minTs);
}
$assert($firstYm !== '', 'procedures exist in ' . $year);

$funnelOn = ModuleManager::isEnabled('acquisition');
for ($m = 1; $m <= 12 && $firstYm !== ''; $m++) {
    $ym = sprintf('%04d-%02d', $year, $m);
    if ($ym < $firstYm || $ym > $curYm) {
        continue;
    }
    $facts = BudgetIncomeFacts::collectMonth($ym);
    $metric = static function (string $id) use ($facts): ?float {
        $f = $facts['metrics'][$id] ?? null;
        return is_array($f) && !empty($f['available']) ? (float)$f['count'] : null;
    };
    $svc = $facts['metrics']['services'] ?? null;
    $cash = $facts['metrics']['income_cash'] ?? null;
    if ($ym < $curYm && is_array($svc) && is_array($cash) && !empty($svc['available']) && !empty($cash['available'])) {
        $s = (float)$svc['amount'];
        $c = (float)$cash['amount'];
        $assert($c > 0 && abs($s - $c) <= $c * 0.03, "$ym services " . round($s) . ' within 3 % of revenue ' . round($c));
    }
    $leads = $metric('leads');
    $new = $metric('clients_new');
    $repeat = $metric('clients_repeat');
    if ($funnelOn && $leads !== null && $new !== null) {
        $assert($leads >= $new && $new > 0, "$ym leads " . (int)$leads . ' ≥ new clients ' . (int)$new);
        $spend = (float)($facts['metrics']['ads_spend']['amount'] ?? 0);
        $price = $leads > 0 ? $spend / $leads : 0.0;
        $assert($price >= 1500, "$ym lead price " . round($price) . ' ≥ 1500 (ads ' . round($spend) . ')');
    }
    if ($repeat !== null) {
        $assert($repeat > 0, "$ym repeat clients " . (int)$repeat . ' > 0');
    }
}

$planned = 0;
$incomeBad = [];
$wantMonths = [];
for ($m = 1; $m <= 12; $m++) {
    $wantMonths[] = sprintf('%04d-%02d', $year, $m);
}
if ((int)date('n', $now) === 12) {
    $wantMonths[] = sprintf('%04d-01', $year + 1);
}
foreach ($wantMonths as $ym) {
    $plan = BudgetPlan::find($ym, 0);
    if ($plan === null || (float)$plan['target_revenue'] <= 0) {
        continue;
    }
    $planned++;
    $services = BudgetIncomePlansRepository::monthServicesRevenue($ym, 0);
    $target = (float)$plan['target_revenue'];
    if ($services === null || abs($services - $target) > max(1.0, $target * 0.01)) {
        $incomeBad[] = $ym . ' ' . ($services === null ? 'none' : (string)round($services)) . '/' . round($target);
    }
}
$wantN = count($wantMonths);
$assert($planned === $wantN, "budget plans for $wantN months ($planned)");
$assert($incomeBad === [], 'income plan services sum ≈ target' . ($incomeBad !== [] ? ': ' . implode(', ', $incomeBad) : ''));

$sheet = BudgetHistory::year($year, 0);
$zero = [];
foreach ($sheet['months'] as $row) {
    $ym = (string)$row['ym'];
    if ($firstYm === '' || $ym < $firstYm || (string)$row['state'] !== BudgetPlan::STATE_PAST) {
        continue;
    }
    if ((float)$row['target'] <= 0 || (float)$row['income'] <= 0 || (float)$row['plan'] <= 0 || (float)$row['fact'] <= 0) {
        $zero[] = $ym;
    }
}
$assert($zero === [], 'year sheet: past months have target / income / plan / fact' . ($zero !== [] ? ': ' . implode(', ', $zero) : ''));

$fotId = 0;
if (class_exists('BudgetArticlesRepository', false) || is_file(base_path('modules/budget/lib/BudgetArticlesRepository.php'))) {
    require_once base_path('modules/budget/lib/BudgetArticlesRepository.php');
    foreach (BudgetArticlesRepository::listAll(true) as $article) {
        if ((string)($article['code'] ?? '') === 'PAYROLL_SPEC') {
            $fotId = (int)$article['id'];
            break;
        }
    }
}
$fotZero = [];
if ($fotId > 0) {
    foreach ($sheet['months'] as $row) {
        $ym = (string)$row['ym'];
        if ($firstYm === '' || $ym < $firstYm || $ym > $curYm) {
            continue;
        }
        $cell = $row['cells'][$fotId] ?? null;
        $fact = is_array($cell) ? (float)($cell['fact'] ?? 0) : 0.0;
        if ($fact <= 0) {
            $fotZero[] = $ym;
        }
    }
}
$assert($fotId < 1 || $fotZero === [], 'year sheet: PAYROLL_SPEC fact > 0 through current month'
    . ($fotZero !== [] ? ': ' . implode(', ', $fotZero) : ''));

echo $failed > 0 ? "FAILED: $failed\n" : "ALL OK\n";
exit($failed > 0 ? 1 : 0);
