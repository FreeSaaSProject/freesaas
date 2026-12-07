<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
if (class_exists('Csrf', false) && !Csrf::verify()) {
    Csrf::deny('csrf');
    return;
}

try {
    BackupConfig::resumeIncr();
    if ($wantsJson) {
        AgentHttp::emit([
            'ok' => true,
            'resumed' => true,
            'incr_paused' => BackupConfig::isIncrPaused(),
            'incr_fail_count' => BackupConfig::incrFailCount(),
            'message' => t('backups.incr_resume.ok'),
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
