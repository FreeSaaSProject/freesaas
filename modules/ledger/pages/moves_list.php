<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$q = trim((string)($_GET['q'] ?? ''));
$accountId = (int)($_GET['account_id'] ?? 0);
if ($accountId > 0) {
    try {
        LedgerAccountAcl::assertCanView($accountId);
    } catch (InvalidArgumentException $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 403);
            return;
        }
        flash_set('warn', $e->getMessage());
        redirect('/ledger/moves');
        return;
    }
}
$year = (int)($_GET['year'] ?? 0);
$month = (int)($_GET['month'] ?? 0);
$paymentId = (int)($_GET['payment_id'] ?? ($_GET['payment'] ?? 0));
$supplierId = (int)($_GET['supplier_id'] ?? 0);
// Several types at once: checkboxes `type_ids[]`, a comma list «5,7» (links, agents) and the legacy single `type_id`
// all fold into one set. The direction (1 income / -1 expense) and an inclusive date range.
$typeRaw = $_GET['type_ids'] ?? '';
$typeParts = is_array($typeRaw) ? $typeRaw : explode(',', trim((string)$typeRaw));
$typeParts[] = (string)(int)($_GET['type_id'] ?? 0);
$typeList = array_values(array_unique(array_filter(
    array_map('intval', $typeParts),
    static function (int $id): bool {
        return $id > 0;
    }
)));
sort($typeList);
$typeIds = implode(',', $typeList);
// One chosen type also pre-fills «Add».
$typeId = count($typeList) === 1 ? $typeList[0] : 0;
$direction = (int)($_GET['direction'] ?? 0);
$direction = $direction > 0 ? 1 : ($direction < 0 ? -1 : 0);
$dateFrom = (string)($_GET['date_from'] ?? '');
$dateFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) ? $dateFrom : '';
$dateTo = (string)($_GET['date_to'] ?? '');
$dateTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) ? $dateTo : '';
$promise = (int)($_GET['promise'] ?? 0);
if (!in_array($promise, [0, 1, 2, 3], true)) {
    $promise = 0;
}
$unconfirmed = (int)($_GET['unconfirmed'] ?? 0);
if (!in_array($unconfirmed, [0, 1, 2], true)) {
    $unconfirmed = 0;
}
$bankReview = (int)($_GET['bank_review'] ?? 0);
if (!in_array($bankReview, [0, 1, 2, 3], true)) {
    $bankReview = 0;
}
$isSplit = !empty($_GET['is_split']) ? 1 : 0;
$accrual = !empty($_GET['accrual']) ? 1 : 0;
$remitReview = (int)($_GET['remit_review'] ?? 0);
if (!in_array($remitReview, [0, 1, 2, 3, 4], true)) {
    $remitReview = 0;
}
$banksModuleOn = ModuleManager::isEnabled('banks') && class_exists('BanksConfig', false);
$bankReviewCount = LedgerMovesRepository::countNeedsReview(1);
$bankReviewCountSupplier = LedgerMovesRepository::countNeedsReview(2);
$bankReviewCountFot = LedgerMovesRepository::countNeedsReview(3);
// Inbox filter («Банк»): show when banks is configured and/or there is something to clear.
$banksFilterAvailable = $bankReviewCount > 0
    || $bankReview > 0
    || ($banksModuleOn && BanksConfig::defaultMoveTypeId() > 0);

$lq = ListQuery::resolve([
    'list_id' => 'ledger_moves',
    'allowed' => LedgerMovesRepository::listSortMap(),
    'default' => 'dt',
    'default_dir' => 'desc',
    'per_page' => 50,
]);
$filters = array_merge([
    'q' => $q,
    'account_id' => $accountId > 0 ? (string)$accountId : '',
    'type_ids' => $typeIds,
    'direction' => $direction !== 0 ? (string)$direction : '',
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'year' => $year > 0 ? (string)$year : '',
    'month' => $month > 0 ? (string)$month : '',
    'payment_id' => $paymentId > 0 ? (string)$paymentId : '',
    'supplier_id' => $supplierId > 0 ? (string)$supplierId : '',
    'promise' => $promise > 0 ? (string)$promise : '',
    'unconfirmed' => $unconfirmed > 0 ? (string)$unconfirmed : '',
    'bank_review' => $bankReview > 0 ? (string)$bankReview : '',
    'is_split' => $isSplit > 0 ? '1' : '',
    'accrual' => $accrual > 0 ? '1' : '',
    'remit_review' => $remitReview > 0 ? (string)$remitReview : '',
], $lq['query']);
if (!empty($lq['show_all'])) {
    $filters['page'] = 'all';
}
BulkActions::tryHandle('ledger_moves', '/ledger/moves', $filters);

$reconListUrl = ListQuery::url('/ledger/moves', $filters, []);
$reconError = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (int)($_POST['set_supplier_move_id'] ?? 0) > 0) {
    if (!Auth::can('ledger.edit')) {
        if ($wantsJson) {
            AgentHttp::error(t('ledger.err.forbidden'), 403);
        }
        http_response_code(403);
        View::render('error', ['title' => t('core.common.forbidden'), 'message' => t('ledger.err.forbidden')]);
        return;
    }
    try {
        $setMoveId = (int)$_POST['set_supplier_move_id'];
        $setSupplierId = (int)($_POST['set_supplier_id'] ?? 0);
        LedgerMovesRepository::setSupplierId($setMoveId, $setSupplierId);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'move_id' => $setMoveId, 'supplier_id' => $setSupplierId]);
            return;
        }
        flash_set('ok', t('ledger.moves.supplier_set_ok'));
        redirect($reconListUrl);
    } catch (Throwable $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 400);
        }
        flash_set('warn', $e->getMessage());
        redirect($reconListUrl);
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (int)($_POST['fot_ack_move_id'] ?? 0) > 0) {
    if (!Auth::can('ledger.edit') || !Auth::can('payments.edit')) {
        if ($wantsJson) {
            AgentHttp::error(t('ledger.err.forbidden'), 403);
        }
        http_response_code(403);
        View::render('error', ['title' => t('core.common.forbidden'), 'message' => t('ledger.err.forbidden')]);
        return;
    }
    try {
        $ackMoveId = (int)$_POST['fot_ack_move_id'];
        $acked = !empty($_POST['fot_alloc_ack']);
        LedgerMovesRepository::setFotAllocAck($ackMoveId, $acked);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'move_id' => $ackMoveId, 'fot_alloc_ack' => $acked ? 1 : 0]);
            return;
        }
        flash_set('ok', $acked ? t('payments.alloc.ack_ok') : t('payments.alloc.unack_ok'));
        redirect($reconListUrl);
    } catch (Throwable $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 400);
        }
        flash_set('warn', $e->getMessage());
        redirect($reconListUrl);
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (string)($_POST['recon_action'] ?? '') !== '') {
    $action = (string)$_POST['recon_action'];
    $reconPermOk = $action === 'period_lock'
        ? Auth::can('ledger.period_lock')
        : Auth::can('ledger.reconcile');
    if (!$reconPermOk) {
        if ($wantsJson) {
            AgentHttp::error(t('ledger.err.forbidden'), 403);
        }
    } else {
        try {
            $reconAccountId = (int)($_POST['recon_account_id'] ?? 0);
            $reconId = 0;
            if ($action === 'save') {
                $raw = LedgerReconciliationsRepository::normalizeBankBalance((string)($_POST['bank_balance'] ?? ''));
                if ($raw === '' || !is_numeric($raw)) {
                    throw new InvalidArgumentException(t('ledger.recon.err.bank'));
                }
                $reconId = LedgerReconciliationsRepository::create($reconAccountId, (float)$raw, Auth::userId());
            } elseif ($action === 'update') {
                $raw = LedgerReconciliationsRepository::normalizeBankBalance((string)($_POST['bank_balance'] ?? ''));
                if ($raw === '' || !is_numeric($raw)) {
                    throw new InvalidArgumentException(t('ledger.recon.err.bank'));
                }
                $reconId = (int)($_POST['recon_id'] ?? 0);
                LedgerReconciliationsRepository::updateBank($reconId, $reconAccountId, (float)$raw);
            } elseif ($action === 'delete') {
                $reconId = (int)($_POST['recon_id'] ?? 0);
                LedgerReconciliationsRepository::deleteToday($reconId, $reconAccountId);
            } elseif ($action === 'disable') {
                $reconId = (int)($_POST['recon_id'] ?? 0);
                LedgerReconciliationsRepository::disable(
                    $reconId,
                    (string)($_POST['reason'] ?? ''),
                    Auth::userId()
                );
            } elseif ($action === 'period_lock') {
                $reconId = (int)($_POST['recon_id'] ?? 0);
                $locked = (int)($_POST['period_locked'] ?? 0) > 0;
                LedgerReconciliationsRepository::setPeriodLocked($reconId, $locked, Auth::userId());
            } else {
                throw new InvalidArgumentException(t('ledger.recon.err.action'));
            }
            if ($wantsJson) {
                AgentHttp::emit([
                    'ok' => true,
                    'action' => $action,
                    'recon_id' => $reconId,
                    'account_id' => $reconAccountId,
                    'recon_today' => LedgerReconciliationsRepository::latestToday($reconAccountId),
                ]);
                return;
            }
            redirect($reconListUrl);
        } catch (Throwable $e) {
            if ($wantsJson) {
                AgentHttp::error($e->getMessage(), 400);
            }
            $reconError = $e->getMessage();
        }
    }
}

$listOpts = [
    'q' => $q,
    'account_id' => $accountId,
    'type_ids' => $typeIds,
    'direction' => $direction,
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'year' => $year,
    'month' => $month,
    'payment_id' => $paymentId,
    'supplier_id' => $supplierId,
    'promise' => $promise,
    'unconfirmed' => $unconfirmed,
    'bank_review' => $bankReview,
    'is_split' => $isSplit,
    'accrual' => $accrual,
    'remit_review' => $remitReview,
];
$orderDir = strtoupper((string)$lq['dir']) === 'ASC' ? 'ASC' : 'DESC';
$result = LedgerMovesRepository::list($listOpts + [
    'limit' => ListQuery::sqlLimit($lq),
    'offset' => $lq['offset'],
    'order' => $lq['order_sql'] . ', m.ID ' . $orderDir,
]);

$accounts = LedgerAccountsRepository::names();
$typeMeta = AccountMoveTypesRepository::leafMeta();
$types = [];
$typeActIn = [];
$typeSupplier = [];
$typeFot = [];
foreach ($typeMeta as $tid => $meta) {
    $types[(int)$tid] = (string)$meta['name'];
    $typeActIn[(int)$tid] = !empty($meta['act_in_enabled']);
    $typeSupplier[(int)$tid] = !empty($meta['supplier_enabled']);
    $typeFot[(int)$tid] = (int)($meta['fot_kind'] ?? 0) > 0;
}
foreach ($result['items'] as $it) {
    $tid = (int)($it['type_id'] ?? 0);
    if ($tid < 1 || isset($typeActIn[$tid])) {
        continue;
    }
    $t = AccountMoveTypesRepository::find($tid);
    if ($t) {
        $types[$tid] = (string)$t['name'];
        $typeActIn[$tid] = !empty($t['act_in_enabled']);
        $typeSupplier[$tid] = !empty($t['supplier_enabled']);
        $typeFot[$tid] = (int)($t['fot_kind'] ?? 0) > 0;
    }
}
$stickersEnabled = ModuleManager::isEnabled('stickers') && class_exists('Acts2InRepository');
$suppliers = [];
$suppliersAll = [];
if (class_exists('SuppliersRepository')) {
    $suppliers = SuppliersRepository::names(true);
    $suppliersAll = SuppliersRepository::names(false);
}

// Balance-after column always (running over current filters).
// Reconciliations («сведения») only when a single account is selected AND no other
// list filters — otherwise the row balance is a filtered subset and deltas are wrong
// (same gate as legacy oper show_account_moves $onlyAccountFilter).
$showBalanceCol = true;
$onlyAccountFilter = $accountId > 0
    && $q === ''
    && $typeList === []
    && $direction === 0
    && $dateFrom === ''
    && $dateTo === ''
    && $year < 1
    && $month < 1
    && $paymentId < 1
    && $supplierId < 1
    && $promise < 1
    && $unconfirmed < 1
    && $bankReview < 1;
$showRecon = $onlyAccountFilter;
$balance = $showRecon ? LedgerMovesRepository::accountBalance($accountId) : null;
$runningBalances = LedgerMovesRepository::runningBalances($listOpts);
$reconToday = null;
$recsByMoveId = [];
$orphanRecs = []; // no moves at all for filters — still show historical recons
$firstMoveId = 0; // only the globally newest move (not merely first row of a deep page)
if ($showRecon) {
    $reconToday = LedgerReconciliationsRepository::latestToday($accountId);
    $newestGlobalId = LedgerMovesRepository::newestMoveId($listOpts);
    if ($result['items'] !== []) {
        $pageNewestId = (int)$result['items'][0]['id'];
        // Recon edit / «add today» only on the true newest DPS, never on deep pages.
        if ($newestGlobalId !== null && $newestGlobalId === $pageNewestId) {
            $firstMoveId = $pageNewestId;
        }
        $pageIds = [];
        $minDt = 0;
        foreach ($result['items'] as $it) {
            $mid = (int)$it['id'];
            $pageIds[$mid] = true;
            $dt = (int)($it['dt'] ?? 0);
            if ($minDt === 0 || ($dt > 0 && $dt < $minDt)) {
                $minDt = $dt;
            }
        }
        $recons = LedgerReconciliationsRepository::listActiveSince($accountId, $minDt);
        $todayYmd = date('Y-m-d');
        // Attach only if the rightful owner (newest DPS with DT <= recon DT globally)
        // is on this page. If newer DPS exist on other pages — do not glue recons here.
        // Exception: today's open recon always sticks to the globally newest DPS so create/edit
        // stay on the top row after new moves arrive (otherwise edit is stuck on an older row).
        foreach ($recons as $rec) {
            $recDt = (int)$rec['dt'];
            $isRecToday = date('Y-m-d', $recDt) === $todayYmd;
            if ($isRecToday && $newestGlobalId !== null && isset($pageIds[$newestGlobalId])) {
                $targetId = $newestGlobalId;
            } else {
                $targetId = LedgerMovesRepository::newestMoveIdOnOrBefore($listOpts, $recDt);
            }
            if ($targetId === null || !isset($pageIds[$targetId])) {
                continue;
            }
            if (!isset($recsByMoveId[$targetId])) {
                $recsByMoveId[$targetId] = [];
            }
            $recsByMoveId[$targetId][] = $rec;
        }
    } elseif ((int)$result['total'] === 0) {
        // No movements for filters — still allow viewing past recons / starting today's.
        $orphanRecs = LedgerReconciliationsRepository::listActiveSince($accountId, 0);
        if (count($orphanRecs) > 20) {
            $orphanRecs = array_slice($orphanRecs, -20);
        }
    }
}

$newQs = [];
if ($accountId > 0) {
    $newQs['account_id'] = (string)$accountId;
}
if ($typeId > 0) {
    $newQs['type_id'] = (string)$typeId;
}
if ($supplierId > 0) {
    $newQs['supplier_id'] = (string)$supplierId;
}
if ($paymentId > 0) {
    $newQs['payment_id'] = (string)$paymentId;
}
$newHref = '/ledger/moves/new' . ($newQs !== [] ? ('?' . http_build_query($newQs)) : '');

$moveIds = [];
$typeByMove = [];
foreach ($result['items'] as $it) {
    $mid = (int)($it['id'] ?? 0);
    if ($mid > 0) {
        $moveIds[] = $mid;
        $typeByMove[$mid] = (int)($it['type_id'] ?? 0);
    }
}
$sumByMove = [];
$fotAckByMove = [];
foreach ($result['items'] as $it) {
    $mid = (int)($it['id'] ?? 0);
    if ($mid > 0) {
        $sumByMove[$mid] = abs((float)($it['summ'] ?? 0));
        $fotAckByMove[$mid] = !empty($it['fot_alloc_ack']) ? 1 : 0;
    }
}
$badgePayload = EventBus::emit('ledger.moves.badges', [
    'ids' => $moveIds,
    'type_by_move' => $typeByMove,
    'sum_by_move' => $sumByMove,
    'fot_ack_by_move' => $fotAckByMove,
    'surface' => 'list',
    'by_id' => [],
]);
$moveBadges = is_array($badgePayload['by_id'] ?? null) ? $badgePayload['by_id'] : [];
if ($moveBadges !== []) {
    if (ModuleManager::isEnabled('banks')) {
        Assets::need('banks');
    }
    if (ModuleManager::isEnabled('payments')) {
        Assets::need('payments');
    }
}

$supplierSuggestByMove = [];
$needSuggest = [];
foreach ($result['items'] as $it) {
    $mid = (int)($it['id'] ?? 0);
    if ($mid < 1) {
        continue;
    }
    $tid = (int)($it['type_id'] ?? 0);
    if ((int)($it['supplier_id'] ?? 0) > 0) {
        continue;
    }
    if (empty($typeSupplier[$tid])) {
        continue;
    }
    $needSuggest[] = [
        'id' => $mid,
        'type_id' => $tid,
        'account_id' => (int)($it['account_id'] ?? 0),
        'summ' => (float)($it['summ'] ?? 0),
    ];
}
if ($needSuggest !== []) {
    $supplierSuggestByMove = LedgerMovesRepository::suggestSuppliersForMoves($needSuggest, 3);
}

$canCreateSupplier = $needSuggest !== [] && LedgerSupplierQuick::allowed();
$supplierDrafts = [];
$supplierQuickIds = [];
if ($canCreateSupplier) {
    $descrByMove = [];
    $lockedTo = [];
    foreach ($result['items'] as $it) {
        $mid = (int)($it['id'] ?? 0);
        if (!isset($supplierSuggestByMove[$mid]) || LedgerMovesRepository::isTransferMove($it)) {
            continue;
        }
        $acc = (int)($it['account_id'] ?? 0);
        if (!array_key_exists($acc, $lockedTo)) {
            $lockedTo[$acc] = PeriodLockGuard::lockedToTs($acc);
        }
        $dt = (int)($it['dt'] ?? 0);
        if ($lockedTo[$acc] !== null && $dt > 0 && $dt <= $lockedTo[$acc]) {
            continue;
        }
        $supplierQuickIds[$mid] = true;
        $descrByMove[$mid] = (string)($it['descr'] ?? '');
    }
    $supplierDrafts = LedgerSupplierQuick::drafts($descrByMove);
    $canCreateSupplier = $supplierQuickIds !== [];
}

/** @var array<int,'ack'|'unack'> $fotAckActions */
$fotAckActions = [];
if (ModuleManager::isEnabled('payments')
    && class_exists('PaymentMoveLinksRepository', false)
    && PaymentMoveLinksRepository::ready()
    && Database::columnExists('base_account_moves', 'FOT_ALLOC_ACK')) {
    $fotIds = [];
    foreach ($result['items'] as $it) {
        $mid = (int)($it['id'] ?? 0);
        $tid = (int)($it['type_id'] ?? 0);
        if ($mid > 0 && !empty($typeFot[$tid])) {
            $fotIds[] = $mid;
        }
    }
    if ($fotIds !== []) {
        $linked = PaymentMoveLinksRepository::linkedSumsByMoveIds($fotIds);
        foreach ($result['items'] as $it) {
            $mid = (int)($it['id'] ?? 0);
            if (!in_array($mid, $fotIds, true)) {
                continue;
            }
            $moveSum = abs((float)($it['summ'] ?? 0));
            $linkedSum = (float)($linked[$mid] ?? 0.0);
            if (!PaymentMoveLinksRepository::isAllocMismatch($moveSum, $linkedSum)) {
                continue;
            }
            $fotAckActions[$mid] = !empty($it['fot_alloc_ack']) ? 'unack' : 'ack';
        }
    }
}

$extraFiltersPayload = EventBus::emit('ledger.moves.list.filters', [
    'filters' => $filters,
    'html' => '',
]);
$extraFiltersHtml = is_array($extraFiltersPayload) ? (string)($extraFiltersPayload['html'] ?? '') : '';

$extraFormsPayload = EventBus::emit('ledger.moves.list.forms', ['html' => '']);
$extraFormsHtml = is_array($extraFormsPayload) ? (string)($extraFormsPayload['html'] ?? '') : '';

$listToolbarHtml = '';
if ($accountId > 0) {
    $toolbarPayload = EventBus::emit('ledger.moves.list.toolbar', [
        'account_id' => $accountId,
        'filters' => $filters,
        'html' => [],
    ]);
    $chunks = is_array($toolbarPayload['html'] ?? null) ? $toolbarPayload['html'] : [];
    $listToolbarHtml = implode('', array_map('strval', $chunks));
}

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'total' => $result['total'],
        'items' => $result['items'],
        'filters' => [
            'q' => $q,
            'account_id' => $accountId,
            'type_id' => $typeId,
            'type_ids' => $typeIds,
            'direction' => $direction,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'year' => $year,
            'month' => $month,
            'payment_id' => $paymentId,
            'supplier_id' => $supplierId,
            'promise' => $promise,
            'unconfirmed' => $unconfirmed,
            'bank_review' => $bankReview,
            'is_split' => $isSplit,
            'accrual' => $accrual,
            'remit_review' => $remitReview,
        ],
        'balance' => $balance,
        'running_balances' => $runningBalances,
        'show_recon' => $showRecon,
        'recon_today' => $reconToday,
        'recs_by_move_id' => $recsByMoveId,
        'orphan_recs' => $orphanRecs,
        'can_recon' => Auth::can('ledger.reconcile'),
        'can_period_lock' => Auth::can('ledger.period_lock'),
        'can_edit' => Auth::can('ledger.edit'),
        'badges' => $moveBadges,
        'supplier_suggestions' => $supplierSuggestByMove,
        'supplier_drafts' => $supplierDrafts === [] ? new stdClass() : $supplierDrafts,
        'toolbar' => $listToolbarHtml !== '',
    ]);
    return;
}

$pageFlash = flash_take();

View::render('moves_list', [
    'title' => t('ledger.menu.moves'),
    'breadcrumbs' => Breadcrumbs::withHome([['label' => t('ledger.menu.moves'), 'current' => true]]),
    'items' => $result['items'],
    'total' => $result['total'],
    'q' => $q,
    'accountId' => $accountId,
    'typeId' => $typeId,
    'typeIds' => $typeIds,
    'direction' => $direction,
    'dateFrom' => $dateFrom,
    'dateTo' => $dateTo,
    'year' => $year,
    'month' => $month,
    'paymentId' => $paymentId,
    'supplierId' => $supplierId,
    'promise' => $promise,
    'unconfirmed' => $unconfirmed,
    'bankReview' => $bankReview,
    'isSplit' => $isSplit,
    'accrual' => $accrual,
    'remitReview' => $remitReview,
    'banksFilterAvailable' => $banksFilterAvailable,
    'bankReviewCount' => $bankReviewCount,
    'bankReviewCountSupplier' => $bankReviewCountSupplier,
    'bankReviewCountFot' => $bankReviewCountFot,
    'canFotAck' => Auth::can('ledger.edit') && Auth::can('payments.edit'),
    'accounts' => $accounts,
    'types' => $types,
    'typeActIn' => $typeActIn,
    'typeSupplier' => $typeSupplier,
    'typeFot' => $typeFot,
    'stickersEnabled' => $stickersEnabled,
    'suppliers' => $suppliers,
    'suppliersAll' => $suppliersAll,
    'balance' => $balance,
    'runningBalances' => $runningBalances,
    'showBalanceCol' => $showBalanceCol,
    'showRecon' => $showRecon,
    'reconToday' => $reconToday,
    'recsByMoveId' => $recsByMoveId,
    'orphanRecs' => $orphanRecs,
    'firstMoveId' => $firstMoveId,
    'newHref' => $newHref,
    'canEdit' => Auth::can('ledger.edit'),
    'canRecon' => Auth::can('ledger.reconcile'),
    'canPeriodLock' => Auth::can('ledger.period_lock'),
    'years' => range((int)date('Y'), (int)date('Y') - 8),
    'sort' => $lq['sort'],
    'dir' => $lq['dir'],
    'page' => $lq['page'],
    'perPage' => $lq['per_page'],
    'showAll' => $lq['show_all'],
    'filters' => $filters,
    'bulkFlash' => BulkActions::consumeFlash(),
    'reconError' => $reconError,
    'moveBadges' => $moveBadges,
    'supplierSuggestByMove' => $supplierSuggestByMove,
    'canCreateSupplier' => $canCreateSupplier,
    'supplierQuickIds' => $supplierQuickIds,
    'supplierDrafts' => $supplierDrafts,
    'fotAckActions' => $fotAckActions,
    'listToolbarHtml' => $listToolbarHtml,
    'extraFiltersHtml' => $extraFiltersHtml,
    'extraFormsHtml' => $extraFormsHtml,
    'pageFlash' => $pageFlash,
], 'layout', 'ledger');
