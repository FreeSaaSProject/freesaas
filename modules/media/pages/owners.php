<?php
declare(strict_types=1);

if (!Auth::check()) {
    AgentHttp::error(t('media.err.forbidden'), 403);
    return;
}

AgentHttp::emit([
    'ok' => true,
    'owners' => MediaOwners::catalog(),
]);
