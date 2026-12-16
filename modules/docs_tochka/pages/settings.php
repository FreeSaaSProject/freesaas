<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$message = '';
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        DocsTochkaConfig::save($_POST);
        $message = t('core.common.saved');
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$cfg = DocsTochkaConfig::public();
if ($wantsJson) {
    AgentHttp::emit([
        'ok' => $error === '',
        'message' => $message !== '' ? $message : null,
        'error' => $error !== '' ? $error : null,
        'settings' => $cfg,
    ]);
    return;
}

View::render('settings', [
    'title' => t('docs_tochka.menu.settings'),
    'cfg' => $cfg,
    'message' => $message,
    'error' => $error,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('docs_tochka.menu.status'), 'href' => '/docs-tochka/status'],
        ['label' => t('docs_tochka.menu.settings'), 'current' => true],
    ]),
], 'layout', 'docs_tochka');
