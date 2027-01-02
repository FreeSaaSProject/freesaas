<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/BranchesSchema.php';
require_once __DIR__ . '/lib/BranchesRepository.php';
require_once __DIR__ . '/lib/StaffBranchesRepository.php';
require_once __DIR__ . '/lib/StaffBranchesUi.php';
require_once __DIR__ . '/lib/BranchProductsRepository.php';
require_once __DIR__ . '/lib/BranchContext.php';
require_once __DIR__ . '/lib/BranchCatalog.php';
require_once __DIR__ . '/lib/BranchesReadiness.php';
require_once __DIR__ . '/lib/BranchesReadinessJob.php';
require_once __DIR__ . '/lib/BranchesBiContrib.php';

Assets::register('branches', [
    'css' => ['css/branches.css'],
    'js' => ['js/branches.js'],
]);

LongJob::register(BranchesReadinessJob::TYPE, [
    'module' => 'branches',
    'permission' => 'branches.edit',
    'defaults' => ['tick_seconds' => 20, 'chunk' => 5000],
    'contexts' => [
        'ui' => ['tick_seconds' => 20],
        'cli' => ['tick_seconds' => 90],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [BranchesReadinessJob::class, 'onStart'],
    'tick' => [BranchesReadinessJob::class, 'tick'],
]);

if (class_exists('StatusesRepository', false)) {
    StatusesRepository::registerFieldGroup([
        'title' => 'branches.statuses.group',
        'when' => 'branches',
        'fields' => [
            ['key' => 'BRANCHES_ALL', 'label' => 'branches.statuses.field.BRANCHES_ALL', 'type' => 'checkbox'],
        ],
    ]);
}

if (!class_exists('AppRuntime', false) || AppRuntime::isAdmin()) {
    $pages = [
        '/branches' => ['permission' => 'branches.view', 'methods' => ['GET', 'POST'], 'file' => 'list.php'],
        '/branches/new' => ['permission' => 'branches.edit', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
        '/branches/{id}/edit' => ['permission' => 'branches.edit', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
        '/branches/readiness' => ['permission' => 'branches.edit', 'methods' => ['GET', 'POST'], 'file' => 'readiness.php'],
        '/branches/{id}/catalog' => ['permission' => 'branches.edit', 'methods' => ['GET', 'POST'], 'file' => 'catalog.php'],
        '/branches/switch' => ['permission' => null, 'methods' => ['GET', 'POST'], 'file' => 'switch.php'],
    ];

    foreach ($pages as $path => $def) {
        $file = (string)$def['file'];
        $route = [
            'module' => 'branches',
            'methods' => $def['methods'],
            'handler' => static function () use ($file): void {
                require base_path('modules/branches/pages/' . $file);
            },
        ];
        if (!empty($def['permission'])) {
            $route['permission'] = $def['permission'];
        }
        ModuleManager::registerRoute($path, $route);
    }

    BulkActions::register('branches', 'delete', [
        'label' => 'core.bulk.delete',
        'permission' => 'branches.delete',
        'confirm' => 'core.bulk.confirm_delete',
        'run' => static function (array $ids, array $params): array {
            return ['done' => BranchesRepository::deleteByIds($ids), 'skipped' => []];
        },
    ]);
}

EventBus::on('core.bulk.check_item', static function (array $payload): array {
    if (($payload['list_id'] ?? '') !== 'branches' || ($payload['action'] ?? '') !== 'delete') {
        return $payload;
    }
    $id = (int)($payload['id'] ?? 0);
    if ($id > 0 && BranchesRepository::countReferences($id) > 0) {
        $payload['block'] = t('branches.bulk.in_use');
    }
    return $payload;
});

EventBus::on('core.layout.gate', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    if (BranchContext::isActive()) {
        Assets::need('branches');
    }
    return $payload;
});

EventBus::on('core.layout.rail', static function ($payload) {
    if (!is_array($payload) || !Auth::check() || !BranchContext::isActive()) {
        return is_array($payload) ? $payload : [];
    }
    $names = BranchesRepository::names(true);
    $allowedBranches = [];
    foreach (BranchContext::allowedBranchIds() as $bid) {
        if (isset($names[$bid])) {
            $allowedBranches[$bid] = $names[$bid];
        }
    }
    $canViewAll = BranchContext::canViewAll();
    if (!$canViewAll && count($allowedBranches) <= 1 && $allowedBranches === []) {
        return $payload;
    }
    $currentBranchId = BranchContext::currentBranchId();
    $hasNetworkAccess = BranchContext::hasNetworkAccess();
    $uri = (string)($_SERVER['REQUEST_URI'] ?? ($payload['path'] ?? '/'));
    $returnTo = ($uri !== '' && $uri[0] === '/' && strpos($uri, '//') !== 0) ? $uri : '/';

    ob_start();
    require __DIR__ . '/views/_rail_switcher.php';
    $html = (string)ob_get_clean();
    if ($html !== '') {
        $before = is_array($payload['before'] ?? null) ? $payload['before'] : [];
        $before['_branches_switcher'] = ($before['_branches_switcher'] ?? '') . $html;
        $payload['before'] = $before;
    }
    return $payload;
});

EventBus::on('core.users.list.query', [StaffBranchesUi::class, 'onUsersQuery']);
EventBus::on('core.users.list', [StaffBranchesUi::class, 'onUsersList']);
EventBus::on('core.staff.rows', [StaffBranchesUi::class, 'onStaffRows']);
EventBus::on('core.staff.labels', [StaffBranchesUi::class, 'onStaffLabels']);

EventBus::on('core.user_edit.sections', static function ($payload) {
    if (!is_array($payload) || !BranchesRepository::tableReady()) {
        return $payload;
    }
    $branches = BranchesRepository::all(false);
    if ($branches === []) {
        return $payload;
    }
    $uid = (int)($payload['id'] ?? ($payload['user']['id'] ?? 0));
    $assigned = $uid > 0 ? StaffBranchesRepository::branchIdsForUser($uid) : [];
    $selectedMap = array_fill_keys($assigned, true);
    $defaultBranchId = $uid > 0 ? StaffBranchesRepository::defaultBranchIdForUser($uid) : 0;
    $allByRole = $uid > 0 && BranchContext::hasNetworkAccess($uid);

    ob_start();
    require __DIR__ . '/views/_user_edit_branches.php';
    $payload['html'] = ($payload['html'] ?? '') . (string)ob_get_clean();
    return $payload;
});

EventBus::on('core.user_edit.save', static function ($payload) {
    if (!is_array($payload) || !StaffBranchesRepository::tableReady()) {
        return $payload;
    }
    $uid = (int)($payload['id'] ?? ($payload['user']['id'] ?? 0));
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    if ($uid < 1) {
        return $payload;
    }
    if (!array_key_exists('branches_user_section', $post) && !array_key_exists('staff_branch_ids', $post)) {
        return $payload;
    }
    // Only superadmin or network-level staff may alter branch assignments.
    if (!Auth::isSuperAdmin() && !BranchContext::hasNetworkAccess()) {
        return $payload;
    }
    $ids = is_array($post['staff_branch_ids'] ?? null)
        ? array_map('intval', $post['staff_branch_ids'])
        : [];
    $def = isset($post['staff_default_branch_id']) ? (int)$post['staff_default_branch_id'] : 0;
    StaffBranchesRepository::saveForUser($uid, $ids, $def);
    return $payload;
});

EventBus::on('core.user_edit.profile', static function ($payload) {
    if (!is_array($payload) || empty($payload['can_see_sensitive']) || !BranchesRepository::tableReady()) {
        return $payload;
    }
    $user = is_array($payload['user'] ?? null) ? $payload['user'] : [];
    $uid = (int)($user['id'] ?? 0);
    if ($uid < 1 || BranchesRepository::all(false) === []) {
        return $payload;
    }
    if (BranchContext::hasNetworkAccess($uid)) {
        $branchesSummary = t('branches.user_edit.all_by_role');
    } else {
        $names = BranchesRepository::names(false);
        $labels = [];
        foreach (StaffBranchesRepository::branchIdsForUser($uid) as $bid) {
            if (isset($names[$bid])) {
                $labels[] = $names[$bid];
            }
        }
        $branchesSummary = $labels !== [] ? implode(', ', $labels) : t('branches.user_edit.none');
    }
    ob_start();
    require __DIR__ . '/views/_user_profile_branches.php';
    $payload['html_flags'] = ($payload['html_flags'] ?? '') . (string)ob_get_clean();
    return $payload;
});

EventBus::on('catalog.product_edit.sections', static function ($payload) {
    if (!is_array($payload) || !BranchesRepository::tableReady() || !BranchProductsRepository::tableReady()) {
        return $payload;
    }
    $all = BranchesRepository::all(false);
    if ($all === []) {
        return $payload;
    }
    $branches = [];
    foreach ($all as $b) {
        if (BranchContext::canAccessBranch((int)$b['id'], false) || Auth::isSuperAdmin()) {
            $branches[] = $b;
        }
    }
    if ($branches === []) {
        return $payload;
    }
    $productId = (int)($payload['product_id'] ?? 0);
    $overrides = $productId > 0 ? BranchProductsRepository::forProduct($productId) : [];

    ob_start();
    require __DIR__ . '/views/_product_edit_branches.php';
    $payload['html'] = ($payload['html'] ?? '') . (string)ob_get_clean();
    return $payload;
});

EventBus::on('catalog.product_edit.save', static function ($payload) {
    if (!is_array($payload) || !BranchProductsRepository::tableReady()) {
        return $payload;
    }
    $productId = (int)($payload['product_id'] ?? 0);
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    if ($productId < 1) {
        return $payload;
    }
    if (!array_key_exists('branches_product_section', $post)
        && !array_key_exists('branch_state', $post)
        && !array_key_exists('branch_price', $post)
    ) {
        return $payload;
    }
    BranchProductsRepository::saveFromProductPost($productId, $post);
    return $payload;
});

EventBus::on('sites.host_edit.sections', static function ($payload) {
    if (!is_array($payload) || !BranchesRepository::tableReady()) {
        return $payload;
    }
    $branchOptions = BranchesRepository::names(false);
    if ($branchOptions === []) {
        return $payload;
    }
    $row = is_array($payload['row'] ?? null) ? $payload['row'] : [];
    $selectedBranchId = (int)($row['id_branch'] ?? 0);
    $canEdit = !empty($payload['can_edit']);
    ob_start();
    require __DIR__ . '/views/_host_edit_branch.php';
    $payload['html'] = ($payload['html'] ?? '') . (string)ob_get_clean();
    return $payload;
});

EventBus::on('sites.host_edit.save', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
    if (array_key_exists('id_branch', $post)) {
        $bid = max(0, (int)$post['id_branch']);
        if ($bid > 0 && BranchesRepository::find($bid) === null) {
            $bid = 0;
        }
        $data['id_branch'] = $bid;
        $payload['data'] = $data;
    }
    return $payload;
});

EventBus::on('sites.cart.booking', static function ($payload) {
    if (!is_array($payload) || !BranchContext::isActive()) {
        return $payload;
    }
    $hostBranchId = 0;
    if (class_exists('SitesHostContext', false)) {
        $hostBranchId = (int)(SitesHostContext::current()['id_branch'] ?? 0);
    }
    $selected = BranchContext::storefrontBranchId();
    $branchesList = [];
    if ($hostBranchId < 1) {
        foreach (BranchesRepository::all(true) as $b) {
            $branchesList[] = [
                'id' => (int)$b['id'],
                'name' => (string)$b['name'],
                'address' => (string)$b['address'],
                'tel' => (string)$b['tel'],
            ];
        }
    }
    $payload['host_branch_id'] = $hostBranchId;
    $payload['selected_branch_id'] = $selected;
    $payload['needs_branch_select'] = ($hostBranchId < 1 && count($branchesList) > 0);
    $payload['branches'] = $branchesList;
    return $payload;
});

EventBus::on('sites.cart.prepare', static function ($payload) {
    if (!is_array($payload) || !BranchContext::isActive()) {
        return $payload;
    }
    $hostBranchId = class_exists('SitesHostContext', false)
        ? (int)(SitesHostContext::current()['id_branch'] ?? 0)
        : 0;
    if ($hostBranchId > 0) {
        return $payload;
    }
    $branches = BranchesRepository::all(true);
    if (count($branches) < 2 && ($branches === [] || BranchContext::storefrontBranchId() > 0)) {
        if (count($branches) === 1 && BranchContext::storefrontBranchId() < 1) {
            BranchContext::setStorefrontBranchId((int)$branches[0]['id']);
        }
        if (count($branches) < 2) {
            return $payload;
        }
    }
    if (empty($payload['lines'])) {
        return $payload;
    }
    $selected = BranchContext::storefrontBranchId();
    $html = '<form method="post" action="/cart" class="form-row-inline" style="margin:0.75rem 0">'
        . Csrf::field()
        . '<input type="hidden" name="sites_branch_select" value="1">'
        . '<label>' . e(t('branches.cart.select_branch')) . ' '
        . '<select name="branch_id" onchange="this.form.submit()">'
        . '<option value="0">—</option>';
    foreach ($branches as $b) {
        $bid = (int)$b['id'];
        $lbl = (string)$b['name'];
        if (trim((string)$b['address']) !== '') {
            $lbl .= ' (' . trim((string)$b['address']) . ')';
        }
        $sel = ($selected === $bid) ? ' selected' : '';
        $html .= '<option value="' . $bid . '"' . $sel . '>' . e($lbl) . '</option>';
    }
    $html .= '</select></label>'
        . '<noscript><button type="submit" class="btn-secondary">' . e(t('branches.switcher.apply')) . '</button></noscript>'
        . '</form>';
    $payload['html'] = (string)($payload['html'] ?? '') . $html;
    return $payload;
});

EventBus::on('sites.checkout.before', static function ($payload) {
    if (!is_array($payload) || !BranchContext::isActive()) {
        return $payload;
    }
    if (isset($_POST['branch_id']) && (int)$_POST['branch_id'] > 0) {
        $hostBranchId = class_exists('SitesHostContext', false)
            ? (int)(SitesHostContext::current()['id_branch'] ?? 0)
            : 0;
        if ($hostBranchId < 1) {
            BranchContext::setStorefrontBranchId((int)$_POST['branch_id']);
        }
    }
    $effBranch = BranchContext::storefrontBranchId();
    $branches = BranchesRepository::all(true);
    if (count($branches) === 1 && $effBranch < 1) {
        $effBranch = (int)$branches[0]['id'];
        BranchContext::setStorefrontBranchId($effBranch);
    }
    if (!empty($payload['booking']) && count($branches) > 1 && $effBranch < 1) {
        $payload['error'] = t('branches.cart.branch_required');
        return $payload;
    }
    return $payload;
});

EventBus::on('booking.book.before', static function ($payload) {
    if (!is_array($payload) || !BranchContext::isActive()) {
        return $payload;
    }
    $input = is_array($payload['input'] ?? null) ? $payload['input'] : [];
    $orderPayload = is_array($payload['payload'] ?? null) ? $payload['payload'] : [];

    $branchId = isset($input['branch_id']) ? (int)$input['branch_id'] : (int)($input['id_branch'] ?? 0);
    $isStorefront = class_exists('AppRuntime', false) && !AppRuntime::isAdmin();
    if ($branchId < 1) {
        $branchId = $isStorefront
            ? BranchContext::storefrontBranchId()
            : BranchContext::currentBranchId();
    }
    // Fallback: derive branch from operator's shift on the booked day when unambiguous.
    $opId = (int)($orderPayload['id_cosmetolog'] ?? ($input['operator_id'] ?? 0));
    $dtStart = (int)($orderPayload['dt_event'] ?? ($input['dt_start'] ?? 0));
    if ($branchId < 1 && $opId > 0 && $dtStart > 0 && class_exists('WorkweeksRepository', false)) {
        $dayStart = (int)strtotime(date('Y-m-d', $dtStart) . ' 00:00:00');
        $shift = WorkweeksRepository::findByDayOperator($dayStart, $opId);
        if (is_array($shift) && (int)($shift['id_branch'] ?? 0) > 0) {
            $branchId = (int)$shift['id_branch'];
        }
    }

    if (!$isStorefront && Auth::check() && $branchId > 0 && !BranchContext::canAccessBranch($branchId, false)) {
        $payload['error'] = t('branches.err.forbidden');
        return $payload;
    }
    if ($branchId > 0) {
        $pids = is_array($input['product_ids'] ?? null) ? $input['product_ids'] : [];
        foreach ($pids as $pid) {
            $pid = (int)$pid;
            if ($pid > 0 && !BranchCatalog::isProductAllowed($pid, $branchId)) {
                $payload['error'] = t('branches.err.product_disabled');
                return $payload;
            }
        }
    }

    $orderPayload['id_branch'] = max(0, $branchId);
    $payload['payload'] = $orderPayload;
    return $payload;
});

EventBus::on('ledger.moves.list.toolbar', static function ($payload) {
    if (!is_array($payload) || !BranchContext::isActive() || !BranchContext::canViewAll()) {
        return $payload;
    }
    $cur = BranchContext::currentBranchId();
    if ($cur > 0) {
        $b = BranchesRepository::find($cur);
        if ($b !== null) {
            Assets::need('branches');
            $chunks = is_array($payload['html'] ?? null) ? $payload['html'] : [];
            $chunks[] = '<span class="branch-badge">' . e((string)$b['name']) . '</span>';
            $payload['html'] = $chunks;
        }
    }
    return $payload;
});

EventBus::on('ledger.moves.validate', static function ($payload) {
    if (!is_array($payload) || !BranchContext::isActive() || !Auth::check()) {
        return $payload;
    }
    if (!BranchesSchema::hasBranchColumn('base_accounts')) {
        return $payload;
    }
    $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
    $accId = (int)($data['account_id'] ?? 0);
    if ($accId < 1) {
        return $payload;
    }
    $st = Database::pdo()->prepare('SELECT ID_BRANCH FROM base_accounts WHERE ID = ? LIMIT 1');
    $st->execute([$accId]);
    $accBranch = (int)$st->fetchColumn();
    $isTransferCredit = (int)($data['direction'] ?? 0) === 1
        && ((int)($data['account_to'] ?? 0) > 0 || (int)($data['linked_id'] ?? 0) > 0);
    if ($accBranch === 0 && !$isTransferCredit && !BranchContext::canViewAll()) {
        $anyAssigned = (int)Database::pdo()->query('SELECT COUNT(*) FROM base_accounts WHERE ID_BRANCH > 0')->fetchColumn() > 0;
        if ($anyAssigned) {
            $payload['error'] = t('branches.err.forbidden');
            return $payload;
        }
    }
    if ($accBranch > 0 && !BranchContext::canAccessBranch($accBranch, false)) {
        $payload['error'] = t('branches.err.forbidden');
    }
    return $payload;
});

EventBus::on('ledger.accounts.badges', static function ($payload) {
    if (!is_array($payload) || !BranchesRepository::tableReady() || !BranchesSchema::hasBranchColumn('base_accounts')) {
        return $payload;
    }
    $ids = array_values(array_filter(array_map('intval', (array)($payload['ids'] ?? [])), static fn (int $v): bool => $v > 0));
    if ($ids === []) {
        return $payload;
    }
    $names = BranchesRepository::names(false);
    if ($names === []) {
        return $payload;
    }
    Assets::need('branches');
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = Database::pdo()->prepare("SELECT ID, ID_BRANCH FROM base_accounts WHERE ID IN ($ph)");
    $st->execute($ids);
    $byId = is_array($payload['by_id'] ?? null) ? $payload['by_id'] : [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $aid = (int)$r['ID'];
        $bid = (int)$r['ID_BRANCH'];
        if ($bid > 0 && isset($names[$bid])) {
            $byId[$aid] = ($byId[$aid] ?? '') . ' <span class="branch-badge">' . e($names[$bid]) . '</span>';
        }
    }
    $payload['by_id'] = $byId;
    return $payload;
});

EventBus::on('core.notices.collect', static function ($notices) {
    if (!is_array($notices)) {
        $notices = [];
    }
    if (!Auth::check() || !Auth::can('branches.edit') || !BranchContext::isActive()) {
        return $notices;
    }
    $n = BranchesReadiness::requiredUnassignedCount();
    if ($n > 0) {
        $notices[] = [
            'short' => t('branches.notice.short') . ':' . $n,
            'href' => '/branches/readiness',
            'title' => t('branches.notice.title', ['n' => $n]),
            'tone' => 'warn',
        ];
    }
    return $notices;
});

EventBus::on('ledger.moves.badges', static function ($payload) {
    if (!is_array($payload) || !BranchContext::isActive() || !BranchesSchema::hasBranchColumn('base_accounts')) {
        return $payload;
    }
    $ids = array_values(array_filter(array_map('intval', (array)($payload['ids'] ?? [])), static fn (int $v): bool => $v > 0));
    if ($ids === []) {
        return $payload;
    }
    $names = BranchesRepository::names(false);
    if ($names === []) {
        return $payload;
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = Database::pdo()->prepare(
        "SELECT m.ID AS mid, a.ID_BRANCH AS bid
         FROM base_account_moves m
         JOIN base_accounts a ON a.ID = m.ID_ACCOUNT
         WHERE m.ID IN ($ph)"
    );
    $st->execute($ids);
    $byId = is_array($payload['by_id'] ?? null) ? $payload['by_id'] : [];
    Assets::need('branches');
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $mid = (int)$r['mid'];
        $bid = (int)$r['bid'];
        $label = $bid > 0 ? ($names[$bid] ?? '') : t('branches.badge.shared');
        if ($label === '') {
            continue;
        }
        $cls = $bid > 0 ? 'branch-badge' : 'branch-badge branch-badge-shared';
        $byId[$mid] = trim(($byId[$mid] ?? '') . ' <span class="' . $cls . '">' . e($label) . '</span>');
    }
    $payload['by_id'] = $byId;
    return $payload;
});

EventBus::on('bi.datasets', [BranchesBiContrib::class, 'onDatasets']);
EventBus::on('bi.recipes', [BranchesBiContrib::class, 'onRecipes']);
