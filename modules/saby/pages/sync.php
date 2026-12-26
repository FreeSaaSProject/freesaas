<?php
declare(strict_types=1);

$res = SabySyncService::poll();

if (AgentHttp::wantsJson()) {
    if (!empty($res['ok'])) {
        AgentHttp::emit($res);
    } else {
        AgentHttp::error((string)($res['error'] ?? 'Poll failed'), 502, ['code' => 'saby_poll_failed'] + $res);
    }
    return;
}

if (!empty($res['ok'])) {
    flash_set('ok', t('saby.sync.done', [
        'created' => (int)$res['created'],
        'updated' => (int)$res['updated'],
        'closed' => (int)$res['closed'],
        'active' => (int)$res['active'],
    ]));
} else {
    flash_set('err', t('saby.sync.err_failed', ['error' => (string)($res['error'] ?? '')]));
}
redirect('/saby/settings');
