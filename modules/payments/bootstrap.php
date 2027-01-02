<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/PaymentsRepository.php';
require_once __DIR__ . '/lib/PaymentMoveLinksRepository.php';
require_once __DIR__ . '/lib/PaymentMoveAllocUi.php';
require_once __DIR__ . '/lib/DayPayroll.php';
require_once __DIR__ . '/lib/SalaryVisibility.php';
require_once __DIR__ . '/lib/ShiftSalaryBotPlugin.php';
require_once __DIR__ . '/lib/DayPayrollBotPlugin.php';
require_once __DIR__ . '/lib/PaymentsAssistantPreview.php';

ModuleManager::registerMenuGroupHome('core.menu.group.accounting', '/payments');

EventBus::on('bi.datasets', static function ($payload) {
    if (!is_array($payload) || !class_exists('BiDatasetCatalog', false)
        || !Database::tableExists('base_payments')
    ) {
        return is_array($payload) ? $payload : ['datasets' => []];
    }
    $list = is_array($payload['datasets'] ?? null) ? $payload['datasets'] : [];
    $list[] = BiDatasetCatalog::define('payments', 'Staff payments', 'base_payments', 'payments', [
        'period_field' => 'DT',
        'period_kind' => 'inclusive_dt',
        'filters' => ['operator' => 'ID_USER'],
        'fields' => [
            ['id' => 'id', 'col' => 'ID', 'type' => 'int', 'agg' => true],
            ['id' => 'dt', 'col' => 'DT', 'type' => 'datetime'],
            ['id' => 'summ', 'col' => 'SUM', 'type' => 'float', 'agg' => true],
            ['id' => 'id_user', 'col' => 'ID_USER', 'type' => 'int'],
            ['id' => 'account', 'col' => 'ACCOUNT', 'type' => 'int'],
            ['id' => 'direction', 'col' => 'DIRECTION', 'type' => 'string'],
        ],
        'joins' => [
            ['dataset' => 'users_staff', 'left' => 'id_user', 'right' => 'id'],
        ],
    ]);
    $payload['datasets'] = $list;
    return $payload;
});

// Day payroll (cash payout) requests/cancels notify the issuers on shift via the notify module.
EventBus::on('notify.catalog', static function ($payload) {
    $payload = is_array($payload) ? $payload : [];
    $base = [
        'module' => 'payments',
        'entity' => 'day_payroll',
        'fields' => [],
        'vars' => ['name', 'sum', 'date'],
        'subjects' => ['issuer'],
        'anchor' => '',
        'outcomes' => [],
    ];
    $payload['events'][] = $base + [
        'id' => 'payments.day_payroll_requested',
        'label' => 'payments.notify.event.day_payroll_requested',
        'default_template' => 'payments.bot.day_pay.notify_req',
    ];
    $payload['events'][] = $base + [
        'id' => 'payments.day_payroll_cancelled',
        'label' => 'payments.notify.event.day_payroll_cancelled',
        'default_template' => 'payments.bot.day_pay.notify_cancel',
    ];
    return $payload;
});

// Invite to clear unread gate on calendar day footers (salary bits already gated via can_money).
EventBus::on('calendar.day.stats', static function ($payload) {
    if (!is_array($payload) || SalaryVisibility::canSeeSalary()) {
        return $payload;
    }
    $hasMoneyCap = Auth::capability('SUPERADMIN_ACCESS') || Auth::capability('EVT_MONEY_DATA');
    if (!$hasMoneyCap) {
        return $payload;
    }
    $invite = SalaryVisibility::inviteHtml();
    if ($invite === '') {
        return $payload;
    }
    $days = is_array($payload['days'] ?? null) ? $payload['days'] : [];
    $targetDate = '';
    foreach ($days as $date => $day) {
        if (!is_array($day) || !empty($day['is_future'])) {
            continue;
        }
        if (!empty($day['is_today'])) {
            $targetDate = (string)$date;
            break;
        }
        if ($targetDate === '') {
            $targetDate = (string)$date;
        }
    }
    if ($targetDate !== '' && isset($days[$targetDate]) && is_array($days[$targetDate])) {
        $day = $days[$targetDate];
        $sections = is_array($day['sections'] ?? null) ? $day['sections'] : [];
        array_unshift($sections, [
            'id' => 'payments.salary_gate',
            'module' => 'payments',
            'order' => 1,
            'html' => $invite,
        ]);
        $day['sections'] = $sections;
        $payload['days'][$targetDate] = $day;
    }
    return $payload;
});

EventBus::on('assistant.write.preview', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    return PaymentsAssistantPreview::onWritePreview($payload);
});

EventBus::on('assistant.system.hints', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    $ids = is_array($payload['op_ids'] ?? null) ? $payload['op_ids'] : [];
    $hints = is_array($payload['hints'] ?? null) ? $payload['hints'] : [];
    foreach ($ids as $id => $_true) {
        if ($id === 'payments' || strpos((string)$id, 'payments.') === 0) {
            $hints[] = t('payments.assistant.hint_fot');
            break;
        }
    }
    $payload['hints'] = $hints;
    return $payload;
});

StatusesRepository::registerFieldGroup([
    'title' => 'payments.statuses.group',
    'when' => 'payments',
    'fields' => [
        ['key' => 'PAY_DAILY', 'label' => 'payments.statuses.field.PAY_DAILY', 'type' => 'checkbox'],
        ['key' => 'PAY_MONTHLY_NO_CALENDAR', 'label' => 'payments.statuses.field.PAY_MONTHLY_NO_CALENDAR', 'type' => 'checkbox'],
    ],
]);

Assets::register('payments', [
    'css' => ['payments.css'],
    'js' => ['payments_alloc.js'],
]);

$pages = [
    '/payments' => ['permission' => 'payments.view', 'methods' => ['GET', 'POST'], 'file' => 'list.php'],
    '/payments/settings' => [
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'settings.php',
    ],
    '/payments/new' => ['permission' => 'payments.edit', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/payments/transfer/new' => ['permission' => 'payments.edit', 'methods' => ['GET', 'POST'], 'file' => 'transfer.php'],
    '/payments/{id}/edit' => ['permission' => 'payments.edit', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/payments/move-links/{moveId}' => ['permission' => 'payments.edit', 'methods' => ['POST'], 'file' => 'move_links.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'payments',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/payments/pages/' . $file);
        },
    ];
    if (!empty($def['capability'])) {
        $route['capability'] = $def['capability'];
    }
    if (!empty($def['permission'])) {
        $route['permission'] = $def['permission'];
    }
    ModuleManager::registerRoute($path, $route);
}

BulkActions::register('payments', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'payments.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        $res = PaymentsRepository::deleteByIds($ids);
        return ['done' => $res['done'], 'skipped' => $res['skipped']];
    },
]);

BulkActions::register('payments', 'account0', [
    'label' => 'payments.bulk.set_account_0',
    'permission' => 'payments.edit',
    'run' => static function (array $ids, array $params): array {
        return ['done' => PaymentsRepository::setAccountByIds($ids, 0), 'skipped' => []];
    },
]);

BulkActions::register('payments', 'account1', [
    'label' => 'payments.bulk.set_account_1',
    'permission' => 'payments.edit',
    'run' => static function (array $ids, array $params): array {
        if (!PaymentsRepository::ledgerEnabled()) {
            $skipped = [];
            foreach ($ids as $id) {
                $skipped[] = ['id' => (int)$id, 'reason' => t('payments.flash.dps_stub')];
            }
            return ['done' => 0, 'skipped' => $skipped];
        }
        return ['done' => PaymentsRepository::setAccountByIds($ids, 1), 'skipped' => []];
    },
]);

BulkActions::register('payments', 'account2', [
    'label' => 'payments.bulk.set_account_2',
    'permission' => 'payments.edit',
    'run' => static function (array $ids, array $params): array {
        if (!PaymentsRepository::ledgerEnabled()) {
            $skipped = [];
            foreach ($ids as $id) {
                $skipped[] = ['id' => (int)$id, 'reason' => t('payments.flash.dps_stub')];
            }
            return ['done' => 0, 'skipped' => $skipped];
        }
        return ['done' => PaymentsRepository::setAccountByIds($ids, 2), 'skipped' => []];
    },
]);

BulkActions::register('payments', 'accept', [
    'label' => 'payments.bulk.accept',
    'permission' => 'payments.edit',
    'run' => static function (array $ids, array $params): array {
        return ['done' => PaymentsRepository::acceptByIds($ids), 'skipped' => []];
    },
]);

BulkActions::register('payments', 'create_dps', [
    'label' => 'payments.bulk.create_dps',
    'permission' => 'payments.edit',
    'run' => static function (array $ids, array $params): array {
        return PaymentsRepository::createDpsByIds($ids);
    },
]);

BulkActions::register('payments', 'resync_day', [
    'label' => 'payments.bulk.resync_day',
    'capability' => 'SUPERADMIN_ACCESS',
    'confirm' => 'payments.bulk.resync_confirm',
    'run' => static function (array $ids, array $params): array {
        return DayPayroll::resyncAccrualsByIds($ids, Auth::userId());
    },
]);

if (ModuleManager::isConfigEnabled('ledger')) {
    BulkActions::register('ledger_moves', 'ack_fot', [
        'label' => 'payments.bulk.ack_fot',
        'group' => 'ledger.moves.bulk.group.status',
        'permission' => 'payments.edit',
        'confirm' => 'payments.bulk.ack_fot_confirm',
        'run' => static function (array $ids, array $params): array {
            if (!class_exists('LedgerMovesRepository', false) || !Auth::can('ledger.edit')) {
                $skipped = [];
                foreach ($ids as $id) {
                    $skipped[] = ['id' => (int)$id, 'reason' => t('ledger.err.forbidden')];
                }
                return ['done' => 0, 'skipped' => $skipped];
            }
            return LedgerMovesRepository::setFotAllocAckByIds($ids, true);
        },
    ]);
}

EventBus::on('core.bulk.check_item', static function (array $payload): array {
    if (!empty($payload['blocked'])) {
        return $payload;
    }
    if ((string)($payload['list_id'] ?? '') === 'core_users'
        && (string)($payload['action'] ?? '') === 'delete') {
        $id = (int)($payload['id'] ?? 0);
        if ($id > 0 && Database::tableExists('base_payments') && Database::columnExists('base_payments', 'ID_USER')) {
            $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_payments WHERE ID_USER = ?');
            $st->execute([$id]);
            $n = (int)$st->fetchColumn();
            if ($n > 0) {
                $payload['blocked'] = true;
                $payload['reason'] = t('payments.users.err.in_use', ['n' => $n]);
            }
        }
        return $payload;
    }
    if ((string)($payload['list_id'] ?? '') === 'ledger_moves'
        && (string)($payload['action'] ?? '') === 'ack_fot') {
        if (!Auth::can('ledger.edit') || !Auth::can('payments.edit')) {
            $payload['blocked'] = true;
            $payload['reason'] = t('ledger.err.forbidden');
            return $payload;
        }
        $id = (int)($payload['id'] ?? 0);
        if ($id < 1 || !class_exists('LedgerMovesRepository', false)) {
            $payload['blocked'] = true;
            $payload['reason'] = t('payments.alloc.err.bad');
            return $payload;
        }
        $row = LedgerMovesRepository::find($id);
        if ($row === null || (int)($row['deleted'] ?? 0) > 0) {
            $payload['blocked'] = true;
            $payload['reason'] = t('ledger.moves.err.not_found', ['id' => $id]);
            return $payload;
        }
        $type = AccountMoveTypesRepository::find((int)$row['type_id']);
        if (!LedgerMovesRepository::isFotType($type)) {
            $payload['blocked'] = true;
            $payload['reason'] = t('payments.alloc.err.not_fot');
            return $payload;
        }
        if (!empty($row['fot_alloc_ack'])) {
            $payload['blocked'] = true;
            $payload['reason'] = t('payments.alloc.err.already_acked');
            return $payload;
        }
        if (class_exists('PaymentMoveLinksRepository', false) && PaymentMoveLinksRepository::ready()) {
            $linked = PaymentMoveLinksRepository::linkedSumsByMoveIds([$id]);
            $moveSum = abs((float)($row['summ'] ?? 0));
            $linkedSum = (float)($linked[$id] ?? 0.0);
            if (!PaymentMoveLinksRepository::isAllocMismatch($moveSum, $linkedSum)) {
                $payload['blocked'] = true;
                $payload['reason'] = t('payments.alloc.err.no_mismatch');
                return $payload;
            }
        }
        return $payload;
    }
    if ((string)($payload['list_id'] ?? '') !== 'payments'
        || (string)($payload['action'] ?? '') !== 'resync_day') {
        return $payload;
    }
    $id = (int)($payload['id'] ?? 0);
    if ($id < 1) {
        return $payload;
    }
    $row = PaymentsRepository::find($id);
    if ($row === null) {
        $payload['blocked'] = true;
        $payload['reason'] = t('payments.bulk.resync_not_found');
        return $payload;
    }
    if (!DayPayroll::isAccrualDescr((string)($row['descr'] ?? ''))
        || (int)($row['direction'] ?? 0) <= 0) {
        $payload['blocked'] = true;
        $payload['reason'] = t('payments.bulk.resync_not_accrual');
    }
    return $payload;
});

EventBus::on('ledger.moves.edit.sections', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $moveId = (int)($payload['id'] ?? 0);
    $row = is_array($payload['row'] ?? null) ? $payload['row'] : [];
    $type = is_array($payload['type'] ?? null) ? $payload['type'] : null;
    $html = PaymentMoveAllocUi::sectionHtml($moveId, $row, $type);
    if ($html !== '') {
        Assets::need('payments');
        if (!isset($payload['html']) || !is_array($payload['html'])) {
            $payload['html'] = [];
        }
        $payload['html'][] = $html;
    }
    return $payload;
});

EventBus::on('ledger.moves.deleted', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $ids = $payload['ids'] ?? [];
    if (is_array($ids) && $ids !== []) {
        PaymentMoveLinksRepository::unlinkByMoveIds($ids);
    }
    return $payload;
});

EventBus::on('ledger.moves.badges', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $ids = $payload['ids'] ?? [];
    if (!is_array($ids) || $ids === []) {
        return $payload;
    }
    Assets::need('payments');
    $byId = is_array($payload['by_id'] ?? null) ? $payload['by_id'] : [];

    $staff = PaymentMoveLinksRepository::staffBadgesHtmlByMoveIds($ids);
    foreach ($staff as $mid => $html) {
        $mid = (int)$mid;
        $prev = (string)($byId[$mid] ?? '');
        $byId[$mid] = trim($prev . ' ' . $html);
    }

    // FOT sum vs linked settlements — warn chip when remainder ≠ 0 (also drives bank_review inbox).
    $typeByMove = is_array($payload['type_by_move'] ?? null) ? $payload['type_by_move'] : [];
    $sumByMove = is_array($payload['sum_by_move'] ?? null) ? $payload['sum_by_move'] : [];
    $typeMeta = class_exists('AccountMoveTypesRepository', false)
        ? AccountMoveTypesRepository::leafMeta()
        : [];
    $fotMoveIds = [];
    foreach ($typeByMove as $mid => $tid) {
        $mid = (int)$mid;
        $tid = (int)$tid;
        if ($mid < 1 || $tid < 1) {
            continue;
        }
        $fotKind = array_key_exists($tid, $typeMeta)
            ? (int)($typeMeta[$tid]['fot_kind'] ?? 0)
            : (int)((AccountMoveTypesRepository::find($tid)['fot_kind'] ?? 0));
        if ($fotKind > 0) {
            $fotMoveIds[] = $mid;
        }
    }
    if ($fotMoveIds !== []) {
        $fotAckByMove = is_array($payload['fot_ack_by_move'] ?? null) ? $payload['fot_ack_by_move'] : [];
        $linked = PaymentMoveLinksRepository::linkedSumsByMoveIds($fotMoveIds);
        foreach ($fotMoveIds as $mid) {
            $moveSum = abs((float)($sumByMove[$mid] ?? 0));
            $linkedSum = (float)($linked[$mid] ?? 0.0);
            if (!PaymentMoveLinksRepository::isAllocMismatch($moveSum, $linkedSum)) {
                continue;
            }
            $delta = round($moveSum - $linkedSum, 2);
            $title = t('payments.badge.alloc_mismatch_hint', [
                'move' => I18n::number($moveSum, 2),
                'linked' => I18n::number($linkedSum, 2),
                'delta' => I18n::number($delta, 2),
            ]);
            if (!empty($fotAckByMove[$mid])) {
                $chip = '<span class="payments-alloc-chip payments-alloc-chip-ok" title="'
                    . e($title . ' — ' . t('payments.badge.alloc_acked_hint')) . '">'
                    . e(t('payments.badge.alloc_acked')) . '</span>';
            } else {
                $chip = '<span class="payments-alloc-chip payments-alloc-chip-warn" title="'
                    . e($title) . '">' . e(t('payments.badge.alloc_mismatch')) . '</span>';
            }
            $prev = (string)($byId[$mid] ?? '');
            $byId[$mid] = trim($prev . ' ' . $chip);
        }
    }

    $payload['by_id'] = $byId;
    return $payload;
});

EventBus::on('core.notices.collect', static function ($notices) {
    if (!is_array($notices)) {
        $notices = [];
    }
    if (!Auth::check() || !Auth::can('ledger.view') || !Auth::can('payments.view')) {
        return $notices;
    }
    // Prefer banks inbox when banks is on (includes FOT mismatch); else own notice.
    if (ModuleManager::isEnabled('banks') && class_exists('BankTxMapRepository', false)) {
        return $notices;
    }
    $n = PaymentMoveLinksRepository::countFotAllocMismatches();
    if ($n > 0) {
        $notices[] = [
            'short' => t('payments.notice.alloc_action') . ':' . $n,
            'href' => '/ledger/moves?bank_review=1',
            'title' => t('payments.notice.alloc'),
            'tone' => 'warn',
        ];
    }
    return $notices;
});

$registerPaymentsBots = static function (): void {
    ShiftSalaryBotPlugin::register();
    DayPayrollBotPlugin::register();
};
if (ModuleManager::isEnabled('bots')) {
    $registerPaymentsBots();
}
EventBus::on('bots.ready', static function ($payload) use ($registerPaymentsBots) {
    $registerPaymentsBots();
    return is_array($payload) ? $payload : [];
});
