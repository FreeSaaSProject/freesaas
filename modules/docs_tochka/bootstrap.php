<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/DocsTochkaConfig.php';
require_once __DIR__ . '/lib/DocsTochkaInvoicesRepository.php';
require_once __DIR__ . '/lib/DocsTochkaInvoiceClient.php';
require_once __DIR__ . '/lib/DocsTochkaPush.php';

ModuleManager::registerMenuGroup('docs_tochka.menu.group', 422, '/docs-tochka/status', '🏦');

$pages = [
    '/docs-tochka/settings' => [
        'permission' => 'docs_tochka.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'settings.php',
    ],
    '/docs-tochka/status' => [
        'permission' => 'docs_tochka.view',
        'methods' => ['GET'],
        'file' => 'status.php',
    ],
    '/docs-tochka/push/{id}' => [
        'permission' => 'docs_tochka.push',
        'methods' => ['POST'],
        'file' => 'push.php',
    ],
    '/docs-tochka/refresh/{id}' => [
        'permission' => 'docs_tochka.view',
        'methods' => ['POST'],
        'file' => 'refresh.php',
    ],
];
foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'docs_tochka',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/docs_tochka/pages/' . $file);
        },
    ];
    if (!empty($def['permission'])) {
        $route['permission'] = (string)$def['permission'];
    }
    if (!empty($def['capability'])) {
        $route['capability'] = (string)$def['capability'];
    }
    ModuleManager::registerRoute($path, $route);
}

EventBus::on('docs.instance.actions', static function ($payload) {
    if (!is_array($payload) || !empty($payload['is_new'])) {
        return $payload;
    }
    if (!Auth::can('docs_tochka.push') && !Auth::can('docs_tochka.view')) {
        return $payload;
    }
    $instance = is_array($payload['instance'] ?? null) ? $payload['instance'] : [];
    if ((string)($instance['kind'] ?? '') !== 'invoice') {
        return $payload;
    }
    $id = (int)($instance['id'] ?? 0);
    if ($id < 1) {
        return $payload;
    }
    if (!isset($payload['html']) || !is_array($payload['html'])) {
        $payload['html'] = [];
    }
    if (Auth::can('docs_tochka.push') && (string)($instance['status'] ?? '') !== 'void') {
        $payload['html'][] = '<form method="post" action="/docs-tochka/push/' . $id . '" style="display:inline">'
            . '<button type="submit" class="btn-secondary" data-confirm="'
            . e(t('docs_tochka.action.push_confirm')) . '">'
            . te('docs_tochka.action.push') . '</button></form>';
    }
    $link = DocsTochkaInvoicesRepository::findByInstance($id);
    if ($link !== null && trim((string)$link['document_id']) !== '' && Auth::can('docs_tochka.view')) {
        $payload['html'][] = '<form method="post" action="/docs-tochka/refresh/' . $id . '" style="display:inline">'
            . '<button type="submit" class="btn-secondary">' . te('docs_tochka.action.refresh') . '</button></form>';
    }
    return $payload;
});

EventBus::on('docs.instance.sections', static function ($payload) {
    if (!is_array($payload) || !empty($payload['is_new'])) {
        return $payload;
    }
    if (!Auth::can('docs_tochka.view')) {
        return $payload;
    }
    $instance = is_array($payload['instance'] ?? null) ? $payload['instance'] : [];
    if ((string)($instance['kind'] ?? '') !== 'invoice') {
        return $payload;
    }
    $id = (int)($instance['id'] ?? 0);
    if ($id < 1 || !DocsTochkaInvoicesRepository::ready()) {
        return $payload;
    }
    $link = DocsTochkaInvoicesRepository::findByInstance($id);
    if ($link === null) {
        return $payload;
    }
    if (!isset($payload['html']) || !is_array($payload['html'])) {
        $payload['html'] = [];
    }
    ob_start();
    $row = $link;
    require base_path('modules/docs_tochka/views/_instance_section.php');
    $html = (string)ob_get_clean();
    if ($html !== '') {
        $payload['html'][] = $html;
    }
    return $payload;
});
