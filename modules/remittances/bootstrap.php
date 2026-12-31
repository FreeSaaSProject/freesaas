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

if (ModuleManager::isConfigEnabled('ledger')) {
    BulkActions::register('ledger_moves', 'ack_remit', [
        'label' => 'remittances.bulk.ack',
        'group' => 'ledger.moves.bulk.group.status',
        'permission' => 'ledger.edit',
        'confirm' => 'remittances.bulk.ack_confirm',
        'run' => static function (array $ids, array $params): array {
            if (!Auth::can('ledger.edit') && !Auth::can('remittances.manage')) {
                $skipped = [];
                foreach ($ids as $id) {
                    $skipped[] = ['id' => (int)$id, 'reason' => t('remittances.err.forbidden')];
                }
                return ['done' => 0, 'skipped' => $skipped];
            }
            return RemittanceBatchesRepository::setAckByIds($ids, true);
        },
    ]);
}

EventBus::on('core.bulk.check_item', static function (array $payload): array {
    if (!empty($payload['blocked'])) {
        return $payload;
    }
    if ((string)($payload['list_id'] ?? '') !== 'ledger_moves'
        || (string)($payload['action'] ?? '') !== 'ack_remit'
    ) {
        return $payload;
    }
    if (!Auth::can('ledger.edit') && !Auth::can('remittances.manage')) {
        $payload['blocked'] = true;
        $payload['reason'] = t('remittances.err.forbidden');
        return $payload;
    }
    $id = (int)($payload['id'] ?? 0);
    $reason = RemittanceBatchesRepository::ackBlockReason($id);
    if ($reason !== '') {
        $payload['blocked'] = true;
        $payload['reason'] = $reason;
    }
    return $payload;
});

BulkActions::register('remittances', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'remittances.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        RemittanceMatcher::clearCache();
        return ['done' => RemittanceAgreementsRepository::deleteByIds($ids), 'skipped' => []];
    },
]);

EventBus::on('core.notices.collect', static function ($notices) {
    if (!is_array($notices)) {
        $notices = [];
    }
    if (!Auth::check() || !Auth::can('ledger.view') || !RemittanceBatchesRepository::tableReady()) {
        return $notices;
    }
    $n = RemittanceBatchesRepository::countReview(1);
    if ($n > 0) {
        $notices[] = [
            'short' => t('remittances.notice.action') . ':' . $n,
            'href' => '/ledger/moves?remit_review=1',
            'title' => t('remittances.notice.review'),
            'tone' => 'warn',
        ];
    }
    return $notices;
});

EventBus::on('ledger.moves.list.where', static function ($payload) {
    if (!is_array($payload)) {
        return ['opts' => [], 'where' => [], 'params' => []];
    }
    $opts = is_array($payload['opts'] ?? null) ? $payload['opts'] : [];
    $kind = (int)($opts['remit_review'] ?? 0);
    if (!in_array($kind, [1, 2, 3, 4], true)) {
        return $payload;
    }
    $built = RemittanceBatchesRepository::reviewWhere($kind, 'm');
    $where = is_array($payload['where'] ?? null) ? $payload['where'] : [];
    $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];
    $where[] = '(' . $built['sql'] . ')';
    foreach ($built['params'] as $p) {
        $params[] = $p;
    }
    $payload['where'] = $where;
    $payload['params'] = $params;
    return $payload;
});

EventBus::on('ledger.moves.list.filters', static function ($payload) {
    if (!is_array($payload)) {
        return ['filters' => [], 'html' => ''];
    }
    if (!Auth::can('ledger.view') || !RemittanceBatchesRepository::tableReady()) {
        return $payload;
    }
    $filters = is_array($payload['filters'] ?? null) ? $payload['filters'] : [];
    $kind = (int)($filters['remit_review'] ?? 0);
    $need = RemittanceBatchesRepository::countReview(1);
    $mismatch = RemittanceBatchesRepository::countReview(2);
    $unparsed = RemittanceBatchesRepository::countReview(3);
    $acked = RemittanceBatchesRepository::countReview(4);
    if ($need < 1 && $kind < 1 && $acked < 1) {
        return $payload;
    }
    Assets::need('remittances');
    ob_start();
    ?>
    <label class="lf"><span class="lf-t"><?= te('remittances.filter.review') ?></span>
      <select name="remit_review">
        <option value="0"><?= te('remittances.filter.review_all') ?></option>
        <option value="1"<?= $kind === 1 ? ' selected' : '' ?>><?= e(t('remittances.filter.review_need_n', ['n' => $need])) ?></option>
        <option value="2"<?= $kind === 2 ? ' selected' : '' ?>><?= e(t('remittances.filter.review_mismatch_n', ['n' => $mismatch])) ?></option>
        <option value="3"<?= $kind === 3 ? ' selected' : '' ?>><?= e(t('remittances.filter.review_unparsed_n', ['n' => $unparsed])) ?></option>
        <option value="4"<?= $kind === 4 ? ' selected' : '' ?>><?= e(t('remittances.filter.review_acked_n', ['n' => $acked])) ?></option>
      </select>
    </label>
    <?php
    $payload['html'] = (string)($payload['html'] ?? '') . (string)ob_get_clean();
    return $payload;
});

EventBus::on('ledger.moves.list.forms', static function ($payload) {
    if (!is_array($payload)) {
        return ['html' => ''];
    }
    $payload['html'] = (string)($payload['html'] ?? '') . RemittanceReconcile::listAckFormsHtml();
    return $payload;
});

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
    $withListAck = (($payload['surface'] ?? '') === 'list');
    $badges = RemittanceReconcile::badgesHtml($ids, $withListAck);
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
