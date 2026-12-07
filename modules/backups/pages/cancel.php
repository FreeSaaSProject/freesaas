<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
if (class_exists('Csrf', false) && !Csrf::verify()) {
    Csrf::deny('csrf');
    return;
}

try {
    $running = BackupRepository::findRunning();
    if ($running === null) {
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'cancelled' => false, 'message' => 'none_running']);
            return;
        }
        redirect('/backups');
        return;
    }
    $id = (int)$running['id'];
    BackupRepository::markCancelled($id);
    // Drop local work dir (+ prune keep_local / best-effort remote .part)
    BackupRunner::cleanupFailedRun($running);
    if ($wantsJson) {
        $row = BackupRepository::find($id) ?? [
            'id' => $id,
            'status' => 'cancelled',
            'phase' => '',
            'kind' => '',
            'bytes' => 0,
            'remote_dir' => '',
            'error' => '',
        ];
        $row['status'] = 'cancelled';
        AgentHttp::emit([
            'ok' => true,
            'cancelled' => true,
            'run_id' => $id,
            'job' => BackupRunLongJob::publicFromRun($row),
        ]);
        return;
    }
    redirect('/backups');
} catch (Throwable $e) {
    if ($wantsJson) {
        AgentHttp::error($e->getMessage(), 400);
        return;
    }
    redirect('/backups');
}
