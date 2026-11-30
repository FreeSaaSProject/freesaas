<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

$id = (int)(Router::param('id') ?? 0);
$isNew = $id < 1;

$row = [];
if (!$isNew) {
    $found = BranchesRepository::find($id);
    if (!$found) {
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
    $row = $found;
}

$message = '';
$error = '';
$isFirstBranch = $isNew && BranchesRepository::all(false) === [];

if (!$isNew && EntityDelete::tryHandle('branches', $id, '/branches', [
    'stay_path' => '/branches/' . $id . '/edit',
])) {
    return;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $data = BranchesRepository::dataFromPost($_POST, $isNew ? null : $row);
        if ($isNew) {
            $newId = BranchesRepository::create($data);
            BranchCatalog::clearCache();
            $attach = $isFirstBranch && !empty($_POST['attach_existing'])
                && BranchesReadiness::requiredUnassignedCount() > 0;
            if ($wantsJson) {
                AgentHttp::emit([
                    'ok' => true,
                    'id' => $newId,
                    'saved' => true,
                    'attach_pending' => $attach,
                    'item' => BranchesRepository::find($newId),
                ]);
                return;
            }
            if ($attach) {
                redirect('/branches/readiness?target_branch_id=' . $newId . '&autostart=1');
                return;
            }
            redirect('/branches/' . $newId . '/edit?saved=1');
            return;
        }
        BranchesRepository::update($id, $data);
        BranchCatalog::clearCache();
        $row = BranchesRepository::find($id) ?: $row;
        if ($wantsJson) {
            AgentHttp::emit([
                'ok' => true,
                'id' => $id,
                'saved' => true,
                'item' => $row,
            ]);
            return;
        }
        $message = t('core.common.saved');
    } catch (Throwable $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 400);
            return;
        }
        $error = $e->getMessage();
        $row = array_merge($row, $_POST);
        if (isset($_POST['catalog_root_ids'])) {
            $row['catalog_root_ids'] = BranchesRepository::parseRootIds($_POST['catalog_root_ids']);
        }
    }
}

$rootCategories = [];
if (class_exists('CategoriesRepository', false) && Database::tableExists('base_categories')) {
    $cats = CategoriesRepository::list([
        'parent_id' => 0,
        'hidden' => '0',
        'limit' => 500,
        'offset' => 0,
    ]);
    foreach ($cats['items'] ?? [] as $c) {
        $cid = (int)($c['id'] ?? 0);
        if ($cid > 0) {
            $rootCategories[$cid] = (string)($c['name'] ?? ('#' . $cid));
        }
    }
}

$priceOptions = BranchesRepository::priceFieldOptions();

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'is_new' => $isNew,
        'item' => $row,
        'price_field_options' => $priceOptions,
        'root_categories' => $rootCategories,
    ]);
    return;
}

if (isset($_GET['saved']) && $message === '') {
    $message = t('core.common.saved');
}

View::render('edit', [
    'title' => $isNew
        ? t('branches.edit.title_new')
        : t('branches.edit.title', ['name' => (string)($row['name'] ?? ('#' . $id))]),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('branches.menu.list'), 'href' => '/branches'],
        [
            'label' => $isNew
                ? t('branches.edit.heading_new')
                : (string)($row['name'] ?? ('#' . $id)),
            'current' => true,
        ],
    ]),
    'isNew' => $isNew,
    'isFirstBranch' => $isFirstBranch,
    'row' => $row,
    'rootCategories' => $rootCategories,
    'priceOptions' => $priceOptions,
    'message' => $message,
    'error' => $error,
], 'layout', 'branches');
