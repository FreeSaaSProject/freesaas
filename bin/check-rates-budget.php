#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * rates ↔ budget soft link: `budget.income.saved` fills base_staff_plans (SOURCE='budget'),
 * vanished budget rows go to 0, manual rows are untouched, and the plan form ignores a posted
 * plan_sum for budget-owned rows (while budget is enabled). Emits the event in-process.
 * Creates throwaway rows (operator ids >= 900000000, month 2099-12) and always deletes them.
 * Exit: 0 ok, 1 fail; SKIP if rates is off, SOURCE column is missing or no superadmin exists.
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    echo ($ok ? 'OK  ' : 'FAIL ') . $msg . "\n";
    if (!$ok) {
        $failed++;
    }
};

if (!ModuleManager::isEnabled('rates') || !class_exists('StaffPlansRepository', false)
    || !StaffPlansRepository::tableReady()
) {
    echo "SKIP rates disabled\n";
    exit(0);
}
if (!StaffPlansRepository::hasSourceColumn()) {
    echo "SKIP base_staff_plans.SOURCE missing (run migrate)\n";
    exit(0);
}

$pdo = Database::pdo();
$uid = (int)$pdo->query(
    "SELECT u.id FROM base_users u JOIN base_admin_statuses s ON s.ID = u.ID_STATUS
     WHERE s.SUPERADMIN_ACCESS > 0 AND u.enabled = '1' ORDER BY u.id LIMIT 1"
)->fetchColumn();
if ($uid < 1) {
    echo "SKIP no enabled superadmin\n";
    exit(0);
}

const RB_YM = '2099-12';
const RB_A = 900000001; // budget-owned
const RB_B = 900000002; // manual first, then budget
const RB_C = 900000003; // manual, never in payload

$cleanup = static function () use ($pdo): void {
    $pdo->prepare('DELETE FROM base_staff_plans WHERE PERIOD_YM = ? AND ID_OPERATOR >= 900000000')->execute([RB_YM]);
};

/**
 * Same shape as AssistantTools::dispatchOp: path args → route params, the rest → GET/POST.
 *
 * @param array<string,scalar> $pathArgs
 * @param array<string,scalar> $args
 * @return array{ok:bool,http:int,payload:?array,error:string}
 */
$call = static function (string $method, string $pattern, array $pathArgs = [], array $args = []): array {
    $resolved = Router::resolvePattern($pattern, $pathArgs);
    if ($resolved === null) {
        return ['ok' => false, 'http' => 404, 'payload' => null, 'error' => 'route not registered: ' . $pattern];
    }
    $route = $resolved['route'];
    $bag = [];
    foreach ($args as $k => $v) {
        $bag[(string)$k] = (string)$v;
    }
    $prev = [$_GET, $_POST, $_REQUEST, $_SERVER];
    $_GET = $bag + ['format' => 'json'];
    $_POST = $method === 'GET' ? [] : $bag + ['format' => 'json'];
    $_REQUEST = array_merge($_GET, $_POST);
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['HTTP_ACCEPT'] = 'application/json';
    $res = AgentHttp::capture(static function () use ($route, $resolved): void {
        Router::invokeHandler($route['handler'], $resolved['params'], $route);
    });
    [$_GET, $_POST, $_REQUEST, $_SERVER] = $prev;
    return [
        'ok' => $res['ok'],
        'http' => (int)$res['http'],
        'payload' => $res['payload'],
        'error' => (string)$res['error'],
    ];
};

$emit = static function (array $byStaffAll): void {
    EventBus::emit('budget.income.saved', [
        'ym' => RB_YM,
        'branch_id' => 0,
        'by_staff' => $byStaffAll,
        'by_staff_all' => $byStaffAll,
    ]);
};

$row = static function (int $op): array {
    return StaffPlansRepository::findByOperatorPeriod($op, RB_YM) ?? [];
};

try {
    $cleanup();
    Auth::runAs($uid, static function () use ($assert, $call, $emit, $row): void {
        $budgetOn = ModuleManager::isEnabled('budget');

        // Fixtures: B and C are manual rows with their own norm/tiers/note.
        StaffPlansRepository::save(null, [
            'operator_id' => RB_B, 'period_ym' => RB_YM, 'plan_sum' => 5000, 'norm_rub_hour' => 100,
            'bonus_tiers' => '1000:5', 'note' => 'zz rb note',
        ]);
        $idC = StaffPlansRepository::save(null, [
            'operator_id' => RB_C, 'period_ym' => RB_YM, 'plan_sum' => 777, 'norm_rub_hour' => 50,
        ]);
        $assert(($row(RB_B)['source'] ?? '') === 'manual' && ($row(RB_C)['source'] ?? '') === 'manual', 'save writes SOURCE=manual');

        // 1. Event: A inserted, B takes over as budget keeping norm/tiers/note, C untouched.
        $emit([RB_A => 1000, RB_B => 2000]);
        $a = $row(RB_A);
        $assert(($a['source'] ?? '') === 'budget' && (float)($a['plan_sum'] ?? -1) === 1000.0, 'event: new row SOURCE=budget, PLAN_SUM=1000');
        $b = $row(RB_B);
        $assert(($b['source'] ?? '') === 'budget' && (float)($b['plan_sum'] ?? -1) === 2000.0, 'event: existing row → PLAN_SUM=2000, SOURCE=budget');
        $assert((float)($b['norm_rub_hour'] ?? -1) === 100.0 && ($b['note'] ?? '') === 'zz rb note' && count($b['bonus_tiers'] ?? []) === 1,
            'event: NORM_RUB_HOUR / BONUS_TIERS / NOTE untouched');
        $c = $row(RB_C);
        $assert(($c['source'] ?? '') === 'manual' && (float)($c['plan_sum'] ?? -1) === 777.0, 'event: manual row absent from payload untouched');

        // 2. Event without by_staff_all changes nothing.
        EventBus::emit('budget.income.saved', ['ym' => RB_YM, 'branch_id' => 0, 'by_staff' => []]);
        $assert((float)($row(RB_A)['plan_sum'] ?? -1) === 1000.0, 'event without by_staff_all is ignored');

        // 3. A vanishes → 0 (still budget); manual C still untouched; B updated.
        $emit([RB_B => 2500]);
        $a = $row(RB_A);
        $assert(($a['source'] ?? '') === 'budget' && (float)($a['plan_sum'] ?? -1) === 0.0, 'vanished budget row → PLAN_SUM=0');
        $assert((float)($row(RB_B)['plan_sum'] ?? -1) === 2500.0, 'remaining staff updated to 2500');
        $c = $row(RB_C);
        $assert(($c['source'] ?? '') === 'manual' && (float)($c['plan_sum'] ?? -1) === 777.0, 'vanished-sweep leaves manual row alone');

        // 4. Form: posted plan_sum is ignored for budget rows, other fields editable.
        $emit([RB_A => 1500, RB_B => 2500]);
        $idA = (int)($row(RB_A)['id'] ?? 0);
        $form = [
            'operator_id' => RB_A, 'period_ym' => RB_YM, 'plan_sum' => 99999,
            'norm_rub_hour' => 321, 'bonus_tiers' => '', 'note' => 'zz edited',
        ];
        $r = $call('GET', '/rates/plans/{id}/edit', ['id' => $idA]);
        $assert($r['ok'] && ($r['payload']['item']['source'] ?? '') === 'budget', 'plans.get: item has source=budget');
        $assert($r['ok'] && ($r['payload']['budget_locked'] ?? null) === $budgetOn, 'plans.get: budget_locked follows budget module state');
        $r = $call('POST', '/rates/plans/{id}/edit', ['id' => $idA], $form);
        $a = $row(RB_A);
        $assert($r['ok'], 'plans.save: budget row form save accepted');
        if ($budgetOn) {
            $assert((float)($a['plan_sum'] ?? -1) === 1500.0 && ($a['source'] ?? '') === 'budget', 'form: posted plan_sum ignored, SOURCE stays budget');
        } else {
            $assert((float)($a['plan_sum'] ?? -1) === 99999.0 && ($a['source'] ?? '') === 'manual', 'budget off: form sets plan_sum and SOURCE=manual');
        }
        $assert((float)($a['norm_rub_hour'] ?? -1) === 321.0 && ($a['note'] ?? '') === 'zz edited', 'form: other fields remain editable');

        // 5. Manual row stays editable and manual.
        $r = $call('POST', '/rates/plans/{id}/edit', ['id' => $idC], [
            'operator_id' => RB_C, 'period_ym' => RB_YM, 'plan_sum' => 888, 'norm_rub_hour' => 50,
        ]);
        $c = $row(RB_C);
        $assert($r['ok'] && (float)($c['plan_sum'] ?? -1) === 888.0 && ($c['source'] ?? '') === 'manual', 'manual row: plan_sum editable, SOURCE=manual');

        // 6. List JSON carries source.
        $r = $call('GET', '/rates/plans', [], ['period_ym' => RB_YM, 'operator_id' => RB_A]);
        $assert($r['ok'] && ($r['payload']['items'][0]['source'] ?? '') === ($budgetOn ? 'budget' : 'manual'), 'plans.list: items carry source');
    });
} catch (Throwable $e) {
    $assert(false, 'exception: ' . $e->getMessage());
} finally {
    $cleanup();
}

$left = $pdo->prepare('SELECT COUNT(*) FROM base_staff_plans WHERE PERIOD_YM = ? AND ID_OPERATOR >= 900000000');
$left->execute([RB_YM]);
$assert((int)$left->fetchColumn() === 0, 'fixtures cleaned up');

echo $failed === 0 ? "check-rates-budget: OK\n" : "check-rates-budget: {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
