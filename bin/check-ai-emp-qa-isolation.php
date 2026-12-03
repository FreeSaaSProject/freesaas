#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * QA isolation / attribution: parallel sessions must not share dry_runs;
 * unbound mutate must not fall back to latest-open; deferred is idempotent;
 * production token path must not block solely because a QA lease exists.
 * Throwaway META patches restored at the end. Exit 0 ok, 1 fail; SKIP if module off.
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    echo ($ok ? 'OK  ' : 'FAIL ') . $msg . "\n";
    if (!$ok) {
        $failed++;
    }
};

if (!ModuleManager::isEnabled('ai_employees') || !class_exists('AiEmpQaContext', false)) {
    echo "SKIP ai_employees disabled\n";
    exit(0);
}
if (!Database::tableExists('base_ai_emp_qa_sessions')) {
    echo "SKIP qa sessions table missing\n";
    exit(0);
}

$pdo = Database::pdo();
$now = time();

$insertSession = static function (int $employeeId, string $tag) use ($pdo, $now): int {
    $hasSeries = Database::columnExists('base_ai_emp_qa_sessions', 'SERIES_ID');
    if ($hasSeries) {
        $pdo->prepare(
            "INSERT INTO base_ai_emp_qa_sessions
             (EMPLOYEE_ID, SERIES_ID, MANAGER_USER_ID, CLIENT_ID, STATUS, TITLE, STARTED_AT, FINISHED_AT, META_JSON)
             VALUES (?,0,0,0,'open',?,?,0,?)"
        )->execute([$employeeId, 'check-' . $tag, $now, AiEmpSupport::json(['check' => $tag])]);
    } else {
        $pdo->prepare(
            "INSERT INTO base_ai_emp_qa_sessions
             (EMPLOYEE_ID, MANAGER_USER_ID, CLIENT_ID, STATUS, TITLE, STARTED_AT, FINISHED_AT, META_JSON)
             VALUES (?,0,0,'open',?,?,0,?)"
        )->execute([$employeeId, 'check-' . $tag, $now, AiEmpSupport::json(['check' => $tag])]);
    }
    return (int)$pdo->lastInsertId();
};

$empId = 0;
try {
    $empId = (int)$pdo->query('SELECT ID FROM base_ai_employees ORDER BY ID ASC LIMIT 1')->fetchColumn();
} catch (Throwable $e) {
    $empId = 0;
}
if ($empId < 1) {
    echo "SKIP no ai employee row\n";
    exit(0);
}

$sA = $insertSession($empId, 'iso-A');
$sB = $insertSession($empId, 'iso-B');
$cleanup = [$sA, $sB];

try {
    // 1) Parallel sessions: booking on A must not appear on B.
    AiEmpQaContext::leave();
    AiEmpQaContext::enter($sA, $empId, 0, ['task_id' => 9001, 'attempt_id' => 1, 'series_id' => 1]);
    AiEmpQaContext::noteBlocked('booking');
    AiEmpQaContext::noteDryRun('booking', [
        'ok' => true,
        'dry_run' => true,
        'dt_start' => 1893456000,
        'message' => 'check_session_A',
    ], ['dt_start' => 1893456000]);

    AiEmpQaContext::leave();
    AiEmpQaContext::enter($sB, $empId, 0, ['task_id' => 9002, 'attempt_id' => 1, 'series_id' => 1]);
    // Availability-only session: no booking note.
    AiEmpQaContext::noteDryRun('booking_availability', [
        'ok' => true,
        'dry_run' => true,
        'slots' => 3,
        'message' => 'check_session_B_slots_only',
    ], ['day' => '2027-01-15']);

    $isoA = AiEmpQaContext::isolationMeta($sA);
    $isoB = AiEmpQaContext::isolationMeta($sB);
    $kindsA = array_map(static fn ($r) => (string)($r['kind'] ?? ''), is_array($isoA['dry_runs'] ?? null) ? $isoA['dry_runs'] : []);
    $kindsB = array_map(static fn ($r) => (string)($r['kind'] ?? ''), is_array($isoB['dry_runs'] ?? null) ? $isoB['dry_runs'] : []);
    $assert(in_array('booking', $kindsA, true), 'session A has booking dry_run');
    $assert(!in_array('booking', $kindsB, true), 'session B has no booking dry_run');
    $assert(in_array('booking_availability', $kindsB, true), 'session B has availability dry_run');
    $assert(!in_array('booking_availability', $kindsA, true), 'session A has no availability dry_run');
    $assert(
        is_array($isoA['tool_calls'] ?? null) && count($isoA['tool_calls']) >= 1,
        'session A has server tool_calls'
    );
    $assert(
        (int)(($isoA['dry_runs'][0]['task_id'] ?? 0)) === 9001,
        'dry_run carries task_id attribution'
    );

    // 2) Unbound mutate must not fall back to latest-open (would hit B).
    AiEmpQaContext::leave();
    AiEmpQaContext::noteDryRun('booking', ['ok' => true, 'message' => 'should_not_land']);
    $isoB2 = AiEmpQaContext::isolationMeta($sB);
    $kindsB2 = array_map(static fn ($r) => (string)($r['kind'] ?? ''), is_array($isoB2['dry_runs'] ?? null) ? $isoB2['dry_runs'] : []);
    $assert(!in_array('booking', $kindsB2, true), 'unbound noteDryRun does not hit latest-open session');

    // 3) Deferred idempotency (same key twice → one row).
    AiEmpQaContext::enter($sA, $empId, 0, ['task_id' => 9001]);
    $d1 = AiEmpQaContext::noteDeferred([
        'kind' => 'crm_next_action',
        'due_at' => 1893542400,
        'summary' => 'QA Control deferred',
        'payload' => ['company' => 'QA Control'],
        'idempotency_key' => 'crm:qa-control:1893542400',
    ]);
    $d2 = AiEmpQaContext::noteDeferred([
        'kind' => 'crm_next_action',
        'due_at' => 1893542400,
        'summary' => 'QA Control deferred',
        'payload' => ['company' => 'QA Control'],
        'idempotency_key' => 'crm:qa-control:1893542400',
    ]);
    $deferred = AiEmpQaContext::deferredIntents($sA);
    $unfired = array_values(array_filter($deferred, static fn ($r) => empty($r['fired'])));
    $assert($d1 !== '' && $d1 === $d2, 'deferred idempotency returns same id');
    $assert(count($unfired) === 1, 'deferred list has single unfired row for repeated key');

    // 4) Different company/date → not a duplicate.
    AiEmpQaContext::noteDeferred([
        'kind' => 'crm_next_action',
        'due_at' => 1893628800,
        'summary' => 'Other company',
        'payload' => ['company' => 'Other Co'],
        'idempotency_key' => 'crm:other:1893628800',
    ]);
    $deferred2 = AiEmpQaContext::deferredIntents($sA);
    $unfired2 = array_values(array_filter($deferred2, static fn ($r) => empty($r['fired'])));
    $assert(count($unfired2) === 2, 'distinct deferred keys create separate rows');

    // 5) fire_deferred only touches the chosen session.
    $fired = AiEmpQaContext::markDeferredFired($sA, [0]);
    $assert(count($fired) === 1, 'markDeferredFired marks one row on session A');
    $bDeferred = AiEmpQaContext::deferredIntents($sB);
    $assert($bDeferred === [], 'session B deferred untouched');

    // 6) blocksSideEffects: unbound request is not blocked by employee QA leases.
    AiEmpQaContext::leave();
    $assert(
        AiEmpQaContext::blocksSideEffects($empId) === false,
        'unbound request does not block production side effects'
    );
    AiEmpQaContext::enter($sA, $empId, 0);
    $assert(AiEmpQaContext::blocksSideEffects($empId) === true, 'bound session blocks side effects');
    AiEmpQaContext::leave();

    // 7) Token binding helpers (migration columns optional).
    if (Database::columnExists('base_ai_emp_tokens', 'QA_SESSION_ID') && class_exists('AiEmpTokens', false)) {
        $userId = (int)$pdo->query(
            'SELECT USER_ID FROM base_ai_employees WHERE ID = ' . (int)$empId . ' LIMIT 1'
        )->fetchColumn();
        $tok = AiEmpTokens::issueQaScoped($empId, $userId, $sA, 9001, 300, 0, 2, 1);
        $row = AiEmpTokens::findActive($tok['token']);
        $bind = is_array($row) ? AiEmpTokens::qaBinding($row) : [];
        $assert((int)($bind['qa_session_id'] ?? 0) === $sA, 'scoped token carries qa_session_id');
        $assert((int)($bind['qa_task_id'] ?? 0) === 9001, 'scoped token carries qa_task_id');
        AiEmpTokens::revokeQaForTask($empId, 9001, 0);
        $assert(AiEmpTokens::findActive($tok['token']) === null, 'scoped token revoked after task');
    } else {
        echo "SKIP scoped token columns (migrate 008)\n";
    }
} finally {
    AiEmpQaContext::leave();
    foreach ($cleanup as $sid) {
        if ($sid > 0) {
            $pdo->prepare('DELETE FROM base_ai_emp_qa_messages WHERE SESSION_ID = ?')->execute([$sid]);
            $pdo->prepare('DELETE FROM base_ai_emp_qa_sessions WHERE ID = ?')->execute([$sid]);
        }
    }
}

echo $failed === 0 ? "ALL OK\n" : "FAILED {$failed}\n";
exit($failed === 0 ? 0 : 1);
