<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$wantsJson = AgentHttp::wantsJson();
$res = DocsTochkaPush::push($id);

if ($wantsJson) {
    if (!$res['ok']) {
        AgentHttp::error((string)($res['error'] ?? 'error'), 400);
        return;
    }
    AgentHttp::emit([
        'ok' => true,
        'warning' => $res['warning'] ?? null,
        'link' => $res['link'] ?? null,
    ]);
    return;
}

if (!$res['ok']) {
    flash_set('error', (string)($res['error'] ?? t('docs_tochka.err.api')));
} else {
    $msg = t('docs_tochka.push.ok');
    if (!empty($res['warning'])) {
        $msg .= ' ' . (string)$res['warning'];
    }
    flash_set('ok', $msg);
}
redirect('/documents/' . $id . '/edit');
