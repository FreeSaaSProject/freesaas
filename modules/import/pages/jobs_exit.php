<?php
declare(strict_types=1);

if (class_exists('Csrf', false) && !Csrf::verify()) {
    Csrf::deny('csrf');
    return;
}
if (!Auth::can('import.manage') || !Auth::capability('SUPERADMIN_ACCESS')) {
    AgentHttp::error('forbidden', 403);
    return;
}

$action = trim((string)($_POST['action'] ?? ''));
try {
    if ($action === 'job_start') {
        if ((string)($_POST['confirm'] ?? '') !== 'purge') {
            AgentHttp::error('confirm=purge required', 400);
            return;
        }
        $job = LongJob::start(ImportLongJob::TYPE_PSEUDO_EXIT, [], ['context' => 'ui']);
        AgentHttp::emit(['ok' => true, 'job' => LongJob::public($job)]);
        return;
    }
    if ($action === 'job_tick') {
        $job = LongJob::tick((string)($_POST['job_id'] ?? ''), ImportLongJob::TYPE_PSEUDO_EXIT);
        AgentHttp::emit([
            'ok' => ($job['status'] ?? '') !== LongJob::STATUS_ERROR,
            'job' => LongJob::public($job),
        ]);
        return;
    }
    if ($action === 'job_cancel') {
        $job = LongJob::cancel((string)($_POST['job_id'] ?? ''), ImportLongJob::TYPE_PSEUDO_EXIT);
        AgentHttp::emit(['ok' => true, 'job' => LongJob::public($job)]);
        return;
    }
    AgentHttp::error('Unknown action', 400);
} catch (Throwable $e) {
    AgentHttp::error($e->getMessage(), 400);
}
