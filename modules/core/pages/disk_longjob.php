<?php
declare(strict_types=1);

if (!Auth::capability('SUPERADMIN_ACCESS') || !Auth::can('core.db')) {
    AgentHttp::error(t('core.disk.err.superadmin'), 403);
    return;
}

if (class_exists('Csrf', false) && !Csrf::verify()) {
    Csrf::deny('csrf');
    return;
}

$action = trim((string)($_POST['action'] ?? ''));
try {
    if ($action === 'job_start') {
        $root = trim((string)($_POST['root'] ?? 'var'));
        $job = LongJob::start(DiskUsage::LONGJOB_TYPE, [
            'root' => $root,
        ], ['context' => 'ui']);
        AgentHttp::emit(['ok' => true, 'job' => LongJob::public($job)]);
    }
    if ($action === 'job_tick') {
        $id = (string)($_POST['job_id'] ?? '');
        $job = LongJob::tick($id, DiskUsage::LONGJOB_TYPE);
        AgentHttp::emit([
            'ok' => ($job['status'] ?? '') !== LongJob::STATUS_ERROR,
            'job' => LongJob::public($job),
        ]);
    }
    if ($action === 'job_cancel') {
        $id = (string)($_POST['job_id'] ?? '');
        $job = LongJob::cancel($id, DiskUsage::LONGJOB_TYPE);
        AgentHttp::emit(['ok' => true, 'job' => LongJob::public($job)]);
    }
    AgentHttp::error('Unknown action', 400);
} catch (Throwable $e) {
    AgentHttp::error($e->getMessage(), 400);
}
