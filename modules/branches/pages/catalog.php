<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

$id = (int)(Router::param('id') ?? 0);
$branch = BranchesRepository::find($id);
if (!$branch) {
    if ($wantsJson) {
        AgentHttp::error(t('branches.err.not_found', ['id' => $id]), 404);
        return;
    }
    http_response_code(404);
    View::render('error', [
        'title' => t('core.common.not_found'),
        'message' => t('branches.err.not_found', ['id' => $id]),
    ]);
    return;
}

if (!BranchContext::canAccessBranch($id, false) && !Auth::isSuperAdmin()) {
    if ($wantsJson) {
        AgentHttp::error(t('branches.err.forbidden'), 403);
        return;
    }
    http_response_code(403);
    View::render('error', [
        'title' => t('core.common.forbidden'),
        'message' => t('branches.err.forbidden'),
    ]);
    return;
}

$message = '';
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $action = trim((string)($_POST['action'] ?? 'save'));
        if ($action === 'reset') {
            BranchProductsRepository::resetBranch($id);
            $message = t('branches.catalog.reset_done');
        } elseif ($action === 'save') {
            BranchProductsRepository::saveMatrixForBranch($id, $_POST);
            $message = t('branches.catalog.saved');
        }
        if ($wantsJson) {
            AgentHttp::emit([
                'ok' => true,
                'branch_id' => $id,
                'action' => $action,
                'saved' => true,
            ]);
            return;
        }
    } catch (Throwable $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 400);
            return;
        }
        $error = $e->getMessage();
    }
}

$q = trim((string)($_GET['q'] ?? ''));
$products = [];
$catNames = [];
if (class_exists('CategoriesRepository', false) && Database::tableExists('base_categories')) {
    $catNames = CategoriesRepository::names();
}
if (class_exists('ProductsRepository', false) && Database::tableExists('base_products')) {
    $res = ProductsRepository::list([
        'q' => $q,
        'enabled' => '1',
        'is_material' => '0',
        'order' => 'p.category ASC, p.num ASC, p.name ASC',
        'limit' => 1000,
        'offset' => 0,
    ]);
    $products = $res['items'] ?? [];
}

$overrides = BranchProductsRepository::forBranch($id);
$priceField = (string)($branch['price_field'] ?? 'price');
$rows = [];
foreach ($products as $p) {
    $pid = (int)($p['id'] ?? 0);
    if ($pid < 1) {
        continue;
    }
    $ov = $overrides[$pid] ?? ['state' => BranchProductsRepository::STATE_INHERIT, 'price_override' => null];
    $basePrice = isset($p[$priceField]) && (float)$p[$priceField] > 0
        ? (float)$p[$priceField]
        : (float)($p['price'] ?? 0);
    $rows[] = [
        'id' => $pid,
        'name' => (string)($p['name'] ?? ''),
        'category_id' => (int)($p['category'] ?? 0),
        'category_name' => (string)($catNames[(int)($p['category'] ?? 0)] ?? ''),
        'base_price' => $basePrice,
        'state' => (int)$ov['state'],
        'price_override' => $ov['price_override'],
        'effective_allowed' => BranchCatalog::isProductAllowed($p, $id),
        'effective_price' => BranchCatalog::effectivePrice($p, $id),
    ];
}

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'branch' => $branch,
        'items' => $rows,
        'total' => count($rows),
    ]);
    return;
}

View::render('catalog', [
    'title' => t('branches.catalog.title', ['name' => (string)$branch['name']]),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('branches.menu.list'), 'href' => '/branches'],
        ['label' => (string)$branch['name'], 'href' => '/branches/' . $id . '/edit'],
        ['label' => t('branches.catalog.breadcrumb'), 'current' => true],
    ]),
    'branch' => $branch,
    'rows' => $rows,
    'q' => $q,
    'message' => $message,
    'error' => $error,
], 'layout', 'branches');
