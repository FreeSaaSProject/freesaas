<?php
declare(strict_types=1);

// Apply a deployment profile (POST, director only). dry_run=1 only reports what would change.
$id = strtolower(trim((string)($_POST['profile'] ?? '')));
$dry = (string)($_POST['dry_run'] ?? '') === '1';
$res = SecurityProfiles::apply($id, $dry);

if (AgentHttp::wantsJson()) {
    if (!$res['ok']) {
        AgentHttp::error(t('security.profile.err.unknown'), 400);

        return;
    }
    AgentHttp::emit($res);

    return;
}

if (!$res['ok']) {
    flash_set('error', t('security.profile.err.unknown'));
    redirect('/advisor?tab=audit');
}
flash_set('ok', t('security.profile.applied', ['profile' => $id, 'n' => (string)count($res['changes'])]));
redirect('/advisor?tab=audit');
