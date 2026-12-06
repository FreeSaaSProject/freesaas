<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

require_once __DIR__ . '/lib/RemittanceParser.php';
require_once __DIR__ . '/lib/RemittanceAgreementsRepository.php';
require_once __DIR__ . '/lib/RemittanceBatchesRepository.php';
require_once __DIR__ . '/lib/RemittanceMatcher.php';
require_once __DIR__ . '/lib/RemittanceExpected.php';
require_once __DIR__ . '/lib/RemittanceReconcile.php';
require_once __DIR__ . '/lib/RemittanceFeePoster.php';

Assets::register('remittances', [
    'css' => ['remittances.css'],
]);

EventBus::on('bi.datasets', static function ($payload) {
    if (!is_array($payload) || !class_exists('BiDatasetCatalog', false)
        || !Database::tableExists('base_remittance_agreements')
    ) {
        return is_array($payload) ? $payload : ['datasets' => []];
    }
    $list = is_array($payload['datasets'] ?? null) ? $payload['datasets'] : [];
    $list[] = BiDatasetCatalog::define(
        'remittances',
        'Remittance agreements',
        'base_remittance_agreements',
        'remittances',
        [
            'period_field' => null,
            'period_kind' => null,
            'filters' => [],
            'fields' => [
                ['id' => 'id', 'col' => 'ID', 'type' => 'int'],
                ['id' => 'name', 'col' => 'NAME', 'type' => 'string'],
                ['id' => 'fee_percent', 'col' => 'FEE_PERCENT', 'type' => 'float'],
                ['id' => 'fee_posting', 'col' => 'FEE_POSTING', 'type' => 'string'],
                ['id' => 'enabled', 'col' => 'ENABLED', 'type' => 'int'],
            ],
            'joins' => [],
        ]
    );
    $payload['datasets'] = $list;
    return $payload;
});

$pages = [
    '/remittances' => ['permission' => 'remittances.manage', 'methods' => ['GET', 'POST'], 'file' => 'list.php'],
    '/remittances/new' => ['permission' => 'remittances.manage', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/remittances/{id}/edit' => ['permission' => 'remittances.manage', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/remittances/moves/{moveId}/action' => [
        'permission' => 'ledger.edit',
        'methods' => ['POST'],
        'file' => 'move_action.php',
    ],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    ModuleManager::registerRoute($path, [
        'module' => 'remittances',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/remittances/pages/' . $file);
        },
    ]);
}

BulkActions::register('remittances', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'remittances.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        RemittanceMatcher::clearCache();
        return ['done' => RemittanceAgreementsRepository::deleteByIds($ids), 'skipped' => []];
    },
]);

EventBus::on('ledger.moves.badges', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    if (!Auth::can('ledger.view')) {
        return $payload;
    }
    $ids = $payload['ids'] ?? [];
    if (!is_array($ids) || $ids === []) {
        return $payload;
    }
    $badges = RemittanceReconcile::badgesHtml($ids);
    if ($badges === []) {
        return $payload;
    }
    Assets::need('remittances');
    $byId = is_array($payload['by_id'] ?? null) ? $payload['by_id'] : [];
    foreach ($badges as $mid => $html) {
        $mid = (int)$mid;
        $prev = (string)($byId[$mid] ?? '');
        $byId[$mid] = trim($prev . ' ' . $html);
    }
    $payload['by_id'] = $byId;
    return $payload;
});

EventBus::on('banks.moves.ingested', static function ($payload) {
    if (!is_array($payload) || !class_exists('RemittanceFeePoster', false)) {
        return is_array($payload) ? $payload : [];
    }
    $ids = $payload['move_ids'] ?? [];
    if (!is_array($ids) || $ids === []) {
        return $payload;
    }
    $posted = 0;
    foreach ($ids as $mid) {
        $mid = (int)$mid;
        if ($mid < 1) {
            continue;
        }
        $res = RemittanceFeePoster::postForMove($mid);
        if (!empty($res['ok']) && (int)($res['fee_move_id'] ?? 0) > 0) {
            $posted++;
        }
    }
    $payload['remittance_fees_posted'] = $posted;
    return $payload;
});

EventBus::on('ledger.moves.edit.sections', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    if (!Auth::can('ledger.view')) {
        return $payload;
    }
    $moveId = (int)($payload['id'] ?? 0);
    $row = is_array($payload['row'] ?? null) ? $payload['row'] : [];
    if ($moveId < 1) {
        return $payload;
    }
    $html = RemittanceReconcile::editSectionHtml($moveId, $row);
    if ($html === '') {
        return $payload;
    }
    if (!isset($payload['html']) || !is_array($payload['html'])) {
        $payload['html'] = [];
    }
    $payload['html'][] = $html;
    return $payload;
});
