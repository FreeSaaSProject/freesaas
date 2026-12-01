<?php
declare(strict_types=1);

if (class_exists('Csrf', false) && !Csrf::verify()) {
    Csrf::deny('csrf');
    return;
}
if (!Auth::can('advisor.view')) {
    AgentHttp::error(t('advisor.err.forbidden'), 403);
}

$action = trim((string)($_POST['action'] ?? ''));
try {
    if ($action === 'job_start') {
        $job = LongJob::start(AdvisorRecalc::TYPE, [], ['context' => 'ui']);
        AgentHttp::emit(['ok' => true, 'action' => 'job_start', 'job' => LongJob::public($job)]);
    }
    if ($action === 'job_tick') {
        $job = LongJob::tick((string)($_POST['job_id'] ?? ''), AdvisorRecalc::TYPE);
        AgentHttp::emit(['ok' => true, 'action' => 'job_tick', 'job' => LongJob::public($job)]);
    }
    if ($action === 'job_cancel') {
        $job = LongJob::cancel((string)($_POST['job_id'] ?? ''), AdvisorRecalc::TYPE);
        AgentHttp::emit(['ok' => true, 'action' => 'job_cancel', 'job' => LongJob::public($job)]);
    }
    AgentHttp::error('Unknown action', 400);
} catch (Throwable $e) {
    AgentHttp::rethrowIfCapture($e);
    AgentHttp::error($e->getMessage(), 400);
}
