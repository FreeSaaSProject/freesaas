<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/DocsTochkaConfig.php';
require_once __DIR__ . '/lib/DocsTochkaInvoicesRepository.php';
require_once __DIR__ . '/lib/DocsTochkaClosingRepository.php';
require_once __DIR__ . '/lib/DocsTochkaInvoiceClient.php';
require_once __DIR__ . '/lib/DocsTochkaPush.php';
require_once __DIR__ . '/lib/DocsTochkaSetup.php';

Assets::register('docs_tochka', ['css' => ['docs_tochka.css']]);

EventBus::on('banks_tochka.consent.permissions', static function ($payload) {
    if (is_array($payload) && is_array($payload['permissions'] ?? null)) {
        $payload['permissions'][] = DocsTochkaInvoiceClient::PERMISSION;
    }
    return $payload;
});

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
    '/docs-tochka/setup' => [
        'permission' => 'docs_tochka.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['POST'],
        'file' => 'setup.php',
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
    '/docs-tochka/closing/{id}' => [
        'permission' => 'docs_tochka.push',
        'methods' => ['POST'],
        'file' => 'closing.php',
    ],
    '/docs-tochka/pdf/{id}' => [
        'permission' => 'docs_tochka.view',
        'methods' => ['GET'],
        'file' => 'pdf.php',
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
    $kind = (string)($instance['kind'] ?? '');
    if (!in_array($kind, ['invoice', 'act'], true)) {
        return $payload;
    }
    $id = (int)($instance['id'] ?? 0);
    if ($id < 1) {
        return $payload;
    }
    if (!isset($payload['html']) || !is_array($payload['html'])) {
        $payload['html'] = [];
    }
    $canPush = Auth::can('docs_tochka.push') && (string)($instance['status'] ?? '') !== 'void';
    // Actions render inside the docs edit form, so post through it with formaction.
    $button = static fn(string $path, string $label, string $confirm = ''): string =>
        '<button type="submit" class="btn-secondary" formmethod="post" formnovalidate formaction="' . e($path) . '"'
        . ($confirm !== '' ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . e($label) . '</button>';
    if ($canPush && !DocsTochkaSetup::looksReady()) {
        if (Auth::can('docs_tochka.view')) {
            $payload['html'][] = '<a class="btn-secondary" href="/docs-tochka/status">' . te('docs_tochka.action.setup') . '</a>';
        }
    } elseif ($canPush && $kind === 'invoice') {
        $payload['html'][] = $button('/docs-tochka/push/' . $id, t('docs_tochka.action.push'), t('docs_tochka.action.push_confirm'));
    } elseif ($canPush && DocsTochkaClosingRepository::ready()) {
        $closing = DocsTochkaClosingRepository::forInstance($id);
        foreach (DocsTochkaClosingRepository::KINDS as $c) {
            $again = isset($closing[$c]);
            $payload['html'][] = $button(
                '/docs-tochka/closing/' . $id . '?kind=' . $c,
                t('docs_tochka.closing.' . ($again ? 'recreate.' : 'create.') . $c),
                t($again ? 'docs_tochka.closing.recreate_confirm' : 'docs_tochka.closing.create_confirm')
            );
        }
    }
    if ($kind === 'invoice') {
        $link = DocsTochkaInvoicesRepository::findByInstance($id);
        if ($link !== null && trim((string)$link['document_id']) !== '' && Auth::can('docs_tochka.view')) {
            $payload['html'][] = $button('/docs-tochka/refresh/' . $id, t('docs_tochka.action.refresh'));
        }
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
    $kind = (string)($instance['kind'] ?? '');
    if (!in_array($kind, ['invoice', 'act'], true)) {
        return $payload;
    }
    $id = (int)($instance['id'] ?? 0);
    if ($id < 1 || !DocsTochkaInvoicesRepository::ready()) {
        return $payload;
    }
    $link = $kind === 'invoice' ? DocsTochkaInvoicesRepository::findByInstance($id) : null;
    $closing = DocsTochkaClosingRepository::forInstance($id);
    if (!isset($payload['html']) || !is_array($payload['html'])) {
        $payload['html'] = [];
    }
    $card = DocsTochkaPush::takeCardMessage($id);
    if ($card !== null && ($link === null || (string)$link['last_error'] !== (string)$card['message'])) {
        $payload['html'][] = '<div class="flash ' . (!empty($card['ok']) ? 'flash-ok' : 'flash-warn') . '">'
            . e((string)$card['message']) . '</div>';
    }
    if ($link === null && $closing === []) {
        return $payload;
    }
    Assets::need('docs_tochka');
    ob_start();
    $row = $link;
    $instanceId = $id;
    $canClose = $kind === 'invoice' && $link !== null && trim((string)$link['document_id']) !== ''
        && Auth::can('docs_tochka.push') && (string)($instance['status'] ?? '') !== 'void'
        && DocsTochkaClosingRepository::ready();
    require base_path('modules/docs_tochka/views/_instance_section.php');
    $html = (string)ob_get_clean();
    if ($html !== '') {
        $payload['html'][] = $html;
    }
    return $payload;
});
