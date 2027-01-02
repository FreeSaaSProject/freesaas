<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/LedgerAccountsRepository.php';
require_once __DIR__ . '/lib/AccountMoveTypesRepository.php';
require_once __DIR__ . '/lib/LedgerReconciliationsRepository.php';
require_once __DIR__ . '/lib/PeriodLockGuard.php';
require_once __DIR__ . '/lib/LedgerAccountAcl.php';
require_once __DIR__ . '/lib/LedgerMoveRevisionsRepository.php';
require_once __DIR__ . '/lib/EffectiveMovesSql.php';
require_once __DIR__ . '/lib/AccountMoveSplitsRepository.php';
require_once __DIR__ . '/lib/LedgerMovesRepository.php';
require_once __DIR__ . '/lib/LedgerAssistantPreview.php';
require_once __DIR__ . '/lib/LedgerBiContrib.php';
require_once __DIR__ . '/lib/LedgerSupplierQuick.php';
require_once __DIR__ . '/lib/LedgerSettings.php';

ModuleManager::registerMenuGroupHome('core.menu.group.finance', '/ledger/moves');

EventBus::on('bi.datasets', [LedgerBiContrib::class, 'onDatasets']);
EventBus::on('bi.recipes', [LedgerBiContrib::class, 'onRecipes']);

EventBus::on('bi.link_targets', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    $targets = is_array($payload['targets'] ?? null) ? $payload['targets'] : [];
    $targets[] = [
        'id' => 'ledger.moves',
        'module' => 'ledger',
        'permission' => 'ledger.view',
        'path' => '/ledger/moves',
        'label' => 'ledger.menu.moves',
        'params' => [
            'date_from' => ['type' => 'date'],
            'date_to' => ['type' => 'date'],
            'year' => ['type' => 'int'],
            'month' => ['type' => 'int'],
            'account_id' => ['type' => 'int'],
            'type_ids' => ['type' => 'int_list'],
            'direction' => ['type' => 'int'],
            'payment_id' => ['type' => 'int'],
            'supplier_id' => ['type' => 'int'],
            'q' => ['type' => 'string'],
        ],
    ];
    $payload['targets'] = $targets;
    return $payload;
});

EventBus::on('assistant.write.preview', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    return LedgerAssistantPreview::onWritePreview($payload);
});

Assets::register('ledger', [
    'css' => ['ledger.css'],
    'js' => ['ledger.js'],
]);

ModuleManager::registerRoute('/ledger/settings', [
    'module' => 'ledger',
    'methods' => ['GET', 'POST'],
    'permission' => 'ledger.edit',
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require base_path('modules/ledger/pages/settings.php');
    },
]);

$pages = [
    '/accounts' => ['permission' => 'ledger.view', 'capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'accounts_list.php'],
    '/accounts/new' => ['permission' => 'ledger.edit', 'capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'accounts_edit.php'],
    '/accounts/{id}/edit' => ['permission' => 'ledger.edit', 'capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'accounts_edit.php'],
    '/account-move-types' => ['permission' => 'ledger.types', 'methods' => ['GET', 'POST'], 'file' => 'types_list.php'],
    '/account-move-types/new' => ['permission' => 'ledger.types', 'methods' => ['GET', 'POST'], 'file' => 'types_edit.php'],
    '/account-move-types/{id}/edit' => ['permission' => 'ledger.types', 'methods' => ['GET', 'POST'], 'file' => 'types_edit.php'],
    '/ledger/moves' => ['permission' => 'ledger.view', 'methods' => ['GET', 'POST'], 'file' => 'moves_list.php'],
    '/ledger/moves/new' => ['permission' => 'ledger.edit', 'methods' => ['GET', 'POST'], 'file' => 'moves_edit.php'],
    '/ledger/moves/preview' => ['permission' => 'ledger.edit', 'methods' => ['GET'], 'file' => 'moves_preview.php'],
    '/ledger/moves/supplier' => ['permission' => 'ledger.edit', 'methods' => ['POST'], 'file' => 'supplier_quick.php'],
    '/ledger/moves/attach-act' => ['permission' => 'ledger.edit', 'methods' => ['GET', 'POST'], 'file' => 'attach_act.php'],
    '/ledger/moves/{id}/edit' => ['permission' => 'ledger.edit', 'methods' => ['GET', 'POST'], 'file' => 'moves_edit.php'],
    '/ledger/transfers/new' => ['permission' => 'ledger.edit', 'methods' => ['GET', 'POST'], 'file' => 'transfers_edit.php'],
    '/ledger/transfers/{id}/edit' => ['permission' => 'ledger.edit', 'methods' => ['GET', 'POST'], 'file' => 'transfers_edit.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'ledger',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/ledger/pages/' . $file);
        },
    ];
    if (!empty($def['capability'])) {
        $route['capability'] = (string)$def['capability'];
    }
    ModuleManager::registerRoute($path, $route);
}

BulkActions::register('ledger_accounts', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'ledger.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => LedgerAccountsRepository::deleteByIds($ids), 'skipped' => []];
    },
]);

BulkActions::register('ledger_types', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'ledger.types.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => AccountMoveTypesRepository::deleteByIds($ids), 'skipped' => []];
    },
]);

BulkActions::register('ledger_moves', 'set_type', [
    'label' => 'ledger.moves.bulk.set_type',
    'group' => 'ledger.moves.bulk.group.setters',
    'permission' => 'ledger.edit',
    'fields' => [
        [
            'name' => 'type_id',
            'type' => 'select',
            'label' => 'ledger.moves.bulk.type',
            'options' => static function (): array {
                return AccountMoveTypesRepository::postingNames();
            },
        ],
    ],
    'run' => static function (array $ids, array $params): array {
        return LedgerMovesRepository::setTypeByIds($ids, (int)($params['type_id'] ?? 0));
    },
]);

BulkActions::register('ledger_moves', 'set_account', [
    'label' => 'ledger.moves.bulk.set_account',
    'group' => 'ledger.moves.bulk.group.setters',
    'permission' => 'ledger.edit',
    'fields' => [
        [
            'name' => 'account_id',
            'type' => 'select',
            'label' => 'ledger.moves.bulk.account',
            'options' => static function (): array {
                return LedgerAccountsRepository::names(true);
            },
        ],
    ],
    'run' => static function (array $ids, array $params): array {
        return LedgerMovesRepository::setAccountByIds($ids, (int)($params['account_id'] ?? 0));
    },
]);

BulkActions::register('ledger_moves', 'set_supplier', [
    'label' => 'ledger.moves.bulk.set_supplier',
    'group' => 'ledger.moves.bulk.group.setters',
    'permission' => 'ledger.edit',
    'fields' => [
        [
            'name' => 'supplier_id',
            'type' => 'select',
            'label' => 'ledger.moves.bulk.supplier',
            'options' => static function (): array {
                if (!ModuleManager::isEnabled('suppliers') || !class_exists('SuppliersRepository')) {
                    return [];
                }
                return SuppliersRepository::names(true);
            },
        ],
    ],
    'run' => static function (array $ids, array $params): array {
        return LedgerMovesRepository::setSupplierByIds($ids, (int)($params['supplier_id'] ?? 0));
    },
]);

if (LedgerSettings::directionsEnabled()) {
    BulkActions::register('ledger_moves', 'set_procedure_type', [
        'label' => 'ledger.moves.bulk.set_procedure_type',
        'group' => 'ledger.moves.bulk.group.setters',
        'permission' => 'ledger.edit',
        'fields' => [
            [
                'name' => 'procedure_type_id',
                'type' => 'select',
                'label' => 'ledger.moves.bulk.procedure_type',
                'options' => static function (): array {
                    return [0 => t('ledger.moves.direction_none')] + LedgerMovesRepository::procedureTypeNames();
                },
            ],
        ],
        'run' => static function (array $ids, array $params): array {
            return LedgerMovesRepository::setProcedureTypeByIds($ids, (int)($params['procedure_type_id'] ?? 0));
        },
    ]);
}

BulkActions::register('ledger_moves', 'confirm', [
    'label' => 'ledger.moves.bulk.confirm',
    'group' => 'ledger.moves.bulk.group.status',
    'permission' => 'ledger.edit',
    'run' => static function (array $ids, array $params): array {
        return ['done' => LedgerMovesRepository::setUnconfirmedByIds($ids, 0), 'skipped' => []];
    },
]);

BulkActions::register('ledger_moves', 'unconfirm', [
    'label' => 'ledger.moves.bulk.unconfirm',
    'group' => 'ledger.moves.bulk.group.status',
    'permission' => 'ledger.edit',
    'run' => static function (array $ids, array $params): array {
        return ['done' => LedgerMovesRepository::setUnconfirmedByIds($ids, 1), 'skipped' => []];
    },
]);

BulkActions::register('ledger_moves', 'copy_enter', [
    'label' => 'ledger.moves.bulk.copy_enter',
    'group' => 'ledger.moves.bulk.group.copy',
    'permission' => 'ledger.edit',
    'max_selection' => 1,
    'run' => static function (array $ids, array $params): array {
        $id = (int)($ids[0] ?? 0);
        if ($id < 1) {
            return ['done' => 0, 'skipped' => []];
        }
        try {
            $newId = LedgerMovesRepository::copyAndEnter($id);
            return [
                'done' => 1,
                'skipped' => [],
                'redirect' => '/ledger/moves/' . $newId . '/edit',
            ];
        } catch (Throwable $e) {
            return [
                'done' => 0,
                'skipped' => [['id' => $id, 'reason' => $e->getMessage()]],
            ];
        }
    },
]);

BulkActions::register('ledger_moves', 'soft_delete', [
    'label' => 'ledger.moves.bulk.soft_delete',
    'group' => 'ledger.moves.bulk.group.delete',
    'permission' => 'ledger.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return LedgerMovesRepository::softDeleteByIds($ids);
    },
]);
BulkActions::register('ledger_moves', 'delete', [
    'label' => 'core.bulk.delete',
    'group' => 'ledger.moves.bulk.group.delete',
    'permission' => 'ledger.delete',
    'confirm' => 'ledger.moves.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return LedgerMovesRepository::softDeleteByIds($ids);
    },
]);

EventBus::on('core.notices.collect', static function ($notices) {
    if (!is_array($notices)) {
        $notices = [];
    }
    if (!Auth::check() || !Auth::can('ledger.view')) {
        return $notices;
    }
    $n = LedgerMovesRepository::countOverduePromises();
    if ($n > 0) {
        $notices[] = [
            'short' => t('ledger.moves.notice.overdue_action') . ':' . $n,
            'href' => '/ledger/moves?promise=3',
            'title' => t('ledger.moves.notice.overdue'),
            'tone' => 'warn',
        ];
    }
    return $notices;
});

Health::register('ledger.fot_types', 'ledger', static function (): array {
    if (!Database::tableExists('base_account_move_types')
        || !Database::columnExists('base_account_move_types', 'FOT_KIND')) {
        return [
            'status' => 'degraded',
            'message' => 'FOT_KIND column missing — run ledger migrations',
        ];
    }
    $missing = [];
    foreach ([1 => 'bank', 2 => 'cash'] as $kind => $label) {
        $st = Database::pdo()->prepare(
            'SELECT 1 FROM base_account_move_types WHERE FOT_KIND = ? AND ENABLED > 0 LIMIT 1'
        );
        $st->execute([$kind]);
        if (!(bool)$st->fetchColumn()) {
            $missing[] = $label . '(FOT_KIND=' . $kind . ')';
        }
    }
    if ($missing !== []) {
        return [
            'status' => 'degraded',
            'message' => 'no enabled move type for: ' . implode(', ', $missing),
            'meta' => ['missing' => $missing],
        ];
    }
    return ['status' => 'ok', 'message' => 'FOT_KIND bank+cash types present'];
}, 'Ledger FOT_KIND on move types');

Health::register('ledger.chart_report', 'ledger', static function (): array {
    if (!Database::tableExists('base_account_move_types')) {
        return ['status' => 'degraded', 'message' => 'base_account_move_types missing — run ledger migrations'];
    }
    $pdo = Database::pdo();
    $typeCount = (int)$pdo->query('SELECT COUNT(*) FROM base_account_move_types')->fetchColumn();
    if ($typeCount < 1) {
        return [
            'status' => 'degraded',
            'message' => 'chart empty — seed Income, Expense, Transfers and report leaves (modules/ledger/docs/ledger-chart.md)',
        ];
    }
    $linkedSql = Database::columnExists('base_account_move_types', 'ID_MOVEMENT_LINKED_ENABLED')
        ? 'ID_MOVEMENT_LINKED_ENABLED'
        : '0';
    $income = (int)$pdo->query(
        "SELECT COUNT(*) FROM base_account_move_types
         WHERE ENABLED > 0 AND PID > 0 AND DIRECTION = 1 AND {$linkedSql} = 0"
    )->fetchColumn();
    $expense = (int)$pdo->query(
        "SELECT COUNT(*) FROM base_account_move_types
         WHERE ENABLED > 0 AND PID > 0 AND DIRECTION = -1 AND {$linkedSql} = 0"
    )->fetchColumn();
    $badTypes = $pdo->query(
        "SELECT t.ID, t.NAME FROM base_account_move_types t
         WHERE t.ENABLED > 0 AND {$linkedSql} = 0
           AND (t.PID = 0 OR t.DIRECTION NOT IN (1, -1))
           AND NOT EXISTS (SELECT 1 FROM base_account_move_types c WHERE c.PID = t.ID)
         ORDER BY t.ID ASC LIMIT 8"
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    // Roots that already have children are folders, even when DIRECTION is 0.
    $badTypes = array_values(array_filter($badTypes, static function (array $row) use ($pdo): bool {
        $id = (int)$row['ID'];
        $st = $pdo->prepare('SELECT PID, DIRECTION FROM base_account_move_types WHERE ID = ?');
        $st->execute([$id]);
        $t = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $pid = (int)($t['PID'] ?? 0);
        $dir = (int)($t['DIRECTION'] ?? 0);
        if ($pid === 0 && ($dir === 0 || $dir === 1 || $dir === -1)) {
            $kids = $pdo->prepare('SELECT 1 FROM base_account_move_types WHERE PID = ? LIMIT 1');
            $kids->execute([$id]);
            if ($kids->fetchColumn()) {
                return false;
            }
            // Empty root folder is allowed; a root with no children and a posting direction is a flat leaf.
            return $dir !== 0;
        }
        return true;
    }));
    $orphanMoves = 0;
    if (Database::tableExists('base_account_moves')) {
        $orphanMoves = (int)$pdo->query(
            "SELECT COUNT(*) FROM base_account_moves m
             INNER JOIN base_account_move_types t ON t.ID = m.ID_TYPE
             WHERE m.DELETED = 0 AND m.ID_MOVEMENT_LINKED = 0
               AND (t.PID = 0 OR t.DIRECTION NOT IN (1, -1))"
        )->fetchColumn();
    }
    $problems = [];
    if ($income < 1) {
        $problems[] = 'no enabled income leaf';
    }
    if ($expense < 1) {
        $problems[] = 'no enabled expense leaf';
    }
    if ($badTypes !== []) {
        $problems[] = 'flat or undirected types: ' . implode(', ', array_map(
            static fn (array $r): string => '#' . (int)$r['ID'],
            $badTypes
        ));
    }
    if ($orphanMoves > 0) {
        $problems[] = $orphanMoves . ' moves on types reports skip';
    }
    if ($problems !== []) {
        return [
            'status' => 'degraded',
            'message' => implode('; ', $problems),
            'meta' => ['income_leaves' => $income, 'expense_leaves' => $expense, 'orphan_moves' => $orphanMoves],
        ];
    }
    return ['status' => 'ok', 'message' => 'report leaves present, income=' . $income . ' expense=' . $expense];
}, 'Ledger chart visible to cash-flow and P&L');

Health::register('ledger.transfer_type', 'ledger', static function (): array {
    if (!Database::tableExists('base_accounts') || !Database::tableExists('base_account_move_types')) {
        return ['status' => 'ok', 'message' => 'ledger tables missing'];
    }
    $accounts = (int)Database::pdo()->query('SELECT COUNT(*) FROM base_accounts WHERE ENABLED > 0')->fetchColumn();
    if ($accounts < 2) {
        return ['status' => 'ok', 'message' => 'fewer than two enabled accounts'];
    }
    if (!Database::columnExists('base_account_move_types', 'ID_MOVEMENT_LINKED_ENABLED')) {
        return ['status' => 'degraded', 'message' => 'transfer flag column missing — run ledger migrations'];
    }
    $linked = (int)Database::pdo()->query(
        'SELECT COUNT(*) FROM base_account_move_types WHERE ENABLED > 0 AND ID_MOVEMENT_LINKED_ENABLED > 0'
    )->fetchColumn();
    if ($linked < 1) {
        return ['status' => 'degraded', 'message' => 'no enabled paired-transfer type'];
    }
    return ['status' => 'ok', 'message' => 'paired-transfer types=' . $linked];
}, 'Ledger paired-transfer type');

EventBus::on('core.entity_link', static function ($p) {
    if (!is_array($p) || !empty($p['path'])) {
        return $p;
    }
    $id = (int)($p['entity_id'] ?? 0);
    if ($id < 1 || ($p['module'] ?? '') !== 'ledger') {
        return $p;
    }
    if (($p['entity'] ?? '') === 'move') {
        $p['path'] = '/ledger/moves/' . $id . '/edit';
    } elseif (($p['entity'] ?? '') === 'account') {
        $p['path'] = '/accounts/' . $id . '/edit';
    }
    return $p;
});

EventBus::on('ledger.moves.saved', static function ($p) {
    if (is_array($p)) {
        EventBus::emit('activity.record', [
            'module' => 'ledger',
            'entity' => 'move',
            'op' => !empty($p['is_new']) ? 'create' : 'update',
            'entity_id' => (int)($p['id'] ?? 0),
        ]);
    }
    return $p;
});
EventBus::on('ledger.moves.deleted', static function ($p) {
    if (!is_array($p)) {
        return $p;
    }
    $ids = is_array($p['ids'] ?? null) ? $p['ids'] : [];
    if ($ids === [] && isset($p['id'])) {
        $ids = [(int)$p['id']];
    }
    foreach ($ids as $id) {
        $id = (int)$id;
        if ($id > 0) {
            EventBus::emit('activity.record', [
                'module' => 'ledger',
                'entity' => 'move',
                'op' => 'delete',
                'entity_id' => $id,
            ]);
        }
    }
    return $p;
});
EventBus::on('activity.list_target', static function ($p) {
    if (!is_array($p) || (($p['module'] ?? '') !== '' && ($p['entity'] ?? '') !== '')) {
        return $p;
    }
    $list = (string)($p['list_id'] ?? '');
    if ($list === 'ledger_moves') {
        $p['module'] = 'ledger';
        $p['entity'] = 'move';
    } elseif ($list === 'ledger_accounts') {
        $p['module'] = 'ledger';
        $p['entity'] = 'account';
    } elseif ($list === 'ledger_types') {
        $p['module'] = 'ledger';
        $p['entity'] = 'type';
    }
    return $p;
});
