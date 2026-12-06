<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/AbcdConfig.php';
require_once __DIR__ . '/lib/AbcdCost.php';
require_once __DIR__ . '/lib/AbcdClassifier.php';
require_once __DIR__ . '/lib/AbcdEngine.php';
require_once __DIR__ . '/lib/AbcdServiceCalc.php';

Assets::register('abcd', [
    'css' => ['abcd.css'],
]);

$pages = [
    '/abcd' => [
        'permission' => 'abcd.view',
        'methods' => ['GET'],
        'file' => 'matrix.php',
    ],
    '/abcd/services/{id}' => [
        'permission' => 'abcd.view',
        'methods' => ['GET'],
        'file' => 'service.php',
    ],
    '/abcd/settings' => [
        'permission' => 'abcd.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'settings.php',
    ],
    '/abcd/reconcile' => [
        'permission' => 'abcd.view',
        'methods' => ['GET'],
        'file' => 'reconcile.php',
    ],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'abcd',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/abcd/pages/' . $file);
        },
    ];
    if (!empty($def['capability'])) {
        $route['capability'] = $def['capability'];
    }
    ModuleManager::registerRoute($path, $route);
}

EventBus::on('procedures.edit.sections', static function (array $payload): array {
    if (!Auth::can('abcd.view')) {
        return $payload;
    }
    $row = is_array($payload['row'] ?? null) ? $payload['row'] : [];
    $id = (int)($payload['id'] ?? $row['id'] ?? 0);
    if ($id < 1) {
        return $payload;
    }
    Assets::need('abcd');
    $snap = AbcdEngine::forProcedure($row);
    ob_start();
    $abcdSnap = $snap;
    require base_path('modules/abcd/views/_proc_panel.php');
    $payload['html'] = (string)($payload['html'] ?? '') . (string)ob_get_clean();
    return $payload;
});

EventBus::on('procedures.list.row', static function ($payload) {
    if (!is_array($payload) || !Auth::can('abcd.view')) {
        return $payload;
    }
    $row = is_array($payload['row'] ?? null) ? $payload['row'] : [];
    $goodId = (int)($row['id_good'] ?? 0);
    if ($goodId < 1) {
        return $payload;
    }
    $snap = AbcdEngine::forProcedure($row);
    $class = (string)($snap['class'] ?? '');
    if ($class === '') {
        return $payload;
    }
    $badge = '<span class="abcd-badge abcd-badge-' . e(strtolower($class)) . '" title="'
        . te('abcd.matrix.quad.' . $class) . '">' . e(AbcdClassifier::label($class)) . '</span>';
    $payload['html_after_id'] = (string)($payload['html_after_id'] ?? '') . ' ' . $badge;
    return $payload;
});

EventBus::on('budget.sheet.blocks', static function (array $payload): array {
    if (!Auth::can('abcd.view')) {
        return $payload;
    }
    $ym = (string)($payload['ym'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
        $ym = date('Y-m');
    }
    $href = '/abcd?ym=' . rawurlencode($ym);
    $html = '<p class="abcd-budget-link muted"><a href="' . e($href) . '">'
        . e(t('abcd.budget.link', ['ym' => $ym])) . '</a></p>';
    $list = is_array($payload['html'] ?? null) ? $payload['html'] : [];
    $list[] = $html;
    $payload['html'] = $list;
    return $payload;
});
