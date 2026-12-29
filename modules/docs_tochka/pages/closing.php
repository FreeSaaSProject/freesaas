<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$kind = (string)($_POST['kind'] ?? $_GET['kind'] ?? 'act');
$wantsJson = AgentHttp::wantsJson();
try {
    if (!$wantsJson) {
        DocsInstanceForm::savePending($id, $_POST);
    }
    $res = DocsTochkaPush::closing($id, $kind);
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
        'closing' => $res['closing'] ?? null,
    ]);
    return;
}

$msg = $res['ok'] ? t('docs_tochka.closing.ok.' . $kind) : '';
if (!empty($res['warning'])) {
    $msg .= ' ' . (string)$res['warning'];
}
DocsTochkaPush::finish($id, $res, $msg);
