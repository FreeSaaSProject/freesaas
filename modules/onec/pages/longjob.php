<?php
declare(strict_types=1);

if (class_exists('Csrf', false) && !Csrf::verify()) {
    Csrf::deny('csrf');

    return;
}

$action = trim((string)($_POST['action'] ?? ''));
try {
    if ($action === 'job_start') {
        $job = LongJob::start(OnecLongJob::TYPE, [
            'connection_id' => (int)($_POST['connection_id'] ?? 0),
            'dry_run' => !empty($_POST['dry_run']),
            'since' => trim((string)($_POST['since'] ?? '')),
        ], ['context' => 'ui']);
        AgentHttp::emit(['ok' => ($job['status'] ?? '') !== LongJob::STATUS_ERROR, 'job' => LongJob::public($job)]);
    }
    if ($action === 'job_tick') {
        $job = LongJob::tick((string)($_POST['job_id'] ?? ''), OnecLongJob::TYPE);
        AgentHttp::emit(['ok' => ($job['status'] ?? '') !== LongJob::STATUS_ERROR, 'job' => LongJob::public($job)]);
    }
    if ($action === 'job_cancel') {
        $job = LongJob::cancel((string)($_POST['job_id'] ?? ''), OnecLongJob::TYPE);
        AgentHttp::emit(['ok' => true, 'job' => LongJob::public($job)]);
    }
    AgentHttp::error('unknown_action', 400);
} catch (AgentHttpCaptureSignal $e) {
    throw $e;
} catch (Throwable $e) {
    AgentHttp::error('job_failed', 400);
}
