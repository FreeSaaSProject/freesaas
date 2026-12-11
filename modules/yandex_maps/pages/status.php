<?php
declare(strict_types=1);

$canEdit = Auth::can('yandex_maps.edit');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canEdit) {
        if (AgentHttp::wantsJson()) {
            AgentHttp::error('forbidden', 403);
        }
        http_response_code(403);
        exit('Forbidden');
    }
    $in = AgentHttp::wantsJson() ? AgentHttp::jsonBody() : $_POST;
    $action = trim((string)($in['action'] ?? ''));

    if ($action === 'ping') {
        $res = YandexPartnerClient::ping();
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit($res, !empty($res['ok']) ? 200 : 502);
        }
        flash_set(!empty($res['ok']) ? 'ok' : 'error', (string)($res['message'] ?? $res['error'] ?? ''));
        redirect('/yandex-maps');
    }

    if ($action === 'push_schedule') {
        $res = YandexScheduleExporter::pushSchedule();
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit($res, !empty($res['ok']) ? 200 : 502);
        }
        flash_set(!empty($res['ok']) ? 'ok' : 'error', (string)($res['message'] ?? $res['error'] ?? 'ok'));
        redirect('/yandex-maps');
    }

    if ($action === 'save_branch') {
        $branchId = max(0, (int)($in['branch_id'] ?? 0));
        YandexMapsRepository::upsertBranch($branchId, [
            'ORG_ID' => (string)($in['org_id'] ?? ''),
            'MAP_URL' => (string)($in['map_url'] ?? ''),
            'WIDGET_HTML' => (string)($in['widget_html'] ?? ''),
            'BOOKING_URL_OVERRIDE' => (string)($in['booking_url_override'] ?? ''),
            'ENABLED' => !empty($in['enabled']) ? 1 : 0,
        ]);
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit(['ok' => true, 'branch_id' => $branchId]);
        }
        flash_set('ok', t('yandex_maps.status.saved_branch'));
        redirect('/yandex-maps');
    }

    if ($action === 'save_service') {
        $productId = (int)($in['product_id'] ?? 0);
        if ($productId > 0) {
            YandexMapsRepository::upsertService($productId, [
                'EXPORT_ENABLED' => !empty($in['export_enabled']) ? 1 : 0,
                'CUSTOM_TITLE' => (string)($in['custom_title'] ?? ''),
                'CUSTOM_DESC' => (string)($in['custom_desc'] ?? ''),
                'EXTERNAL_SERVICE_ID' => (string)($in['external_id'] ?? ''),
            ]);
        }
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit(['ok' => $productId > 0, 'product_id' => $productId], $productId > 0 ? 200 : 400);
        }
        flash_set('ok', t('yandex_maps.status.saved_service'));
        redirect('/yandex-maps');
    }

    if (AgentHttp::wantsJson()) {
        AgentHttp::error('unknown_action', 400);
    }
    redirect('/yandex-maps');
}

$branchesList = [['id' => 0, 'name' => t('yandex_maps.status.branch_default')]];
if (Database::tableExists('base_branches')) {
    $bRows = Database::fetchAll('SELECT ID, NAME FROM base_branches WHERE ENABLED = 1 ORDER BY NAME ASC');
    foreach ($bRows as $b) {
        $branchesList[] = ['id' => (int)$b['ID'], 'name' => (string)$b['NAME']];
    }
}

$savedBranches = [];
foreach (YandexMapsRepository::listBranches() as $br) {
    $savedBranches[(int)$br['ID_BRANCH']] = $br;
}

$products = Database::tableExists('base_goods')
    ? Database::fetchAll('SELECT ID, NAME, PRICE FROM base_goods WHERE ENABLED = 1 AND (IS_MATERIAL = 0 OR IS_MATERIAL IS NULL) ORDER BY NAME ASC LIMIT 200')
    : [];
$serviceMap = YandexMapsRepository::serviceMap();
$logs = YandexMapsRepository::recentLogs(20);

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'config' => YandexMapsConfig::maskedSummary(),
        'feed_url' => YandexMapsConfig::feedUrl(0),
        'booking_url' => YandexMapsConfig::bookingUrl(0),
        'branches' => array_values($savedBranches),
        'services_count' => count($products),
        'logs' => $logs,
    ]);
}

View::render('status', [
    'title' => t('yandex_maps.status.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('yandex_maps.menu.status'), 'current' => true],
    ]),
    'canEdit' => $canEdit,
    'branchesList' => $branchesList,
    'savedBranches' => $savedBranches,
    'products' => $products,
    'serviceMap' => $serviceMap,
    'logs' => $logs,
], 'layout', 'yandex_maps');
