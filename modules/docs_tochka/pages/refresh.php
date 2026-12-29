<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$wantsJson = AgentHttp::wantsJson();
$res = DocsTochkaPush::refresh($id);

if ($wantsJson) {
    if (!$res['ok']) {
        AgentHttp::error((string)($res['error'] ?? 'error'), 400);
        return;
    }
    AgentHttp::emit(['ok' => true, 'link' => $res['link'] ?? null]);
    return;
}

DocsTochkaPush::finish($id, $res, t('docs_tochka.refresh.ok'));
