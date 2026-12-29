<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$wantsJson = AgentHttp::wantsJson();
try {
    if (!$wantsJson) {
        DocsInstanceForm::savePending($id, $_POST);
    }
    $res = DocsTochkaPush::push($id);
} catch (InvalidArgumentException $e) {
    $res = ['ok' => false, 'error' => $e->getMessage()];
}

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

$msg = t('docs_tochka.push.ok');
if (!empty($res['warning'])) {
    $msg .= ' ' . (string)$res['warning'];
}
DocsTochkaPush::finish($id, $res, $msg);
