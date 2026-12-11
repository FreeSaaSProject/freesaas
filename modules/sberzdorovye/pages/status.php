<?php
declare(strict_types=1);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::can('sberzdorovye.edit')) {
        if (AgentHttp::wantsJson()) {
            AgentHttp::error('Forbidden', 403);
        }
        http_response_code(403);
        exit;
    }

    $body = $_POST;
    if (AgentHttp::wantsJson()) {
        $raw = request_raw_body();
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $body = array_merge($body, $decoded);
            }
        }
    }

    $action = trim((string)($body['action'] ?? ''));
    if ($action === 'preview_feed') {
        $res = SberzdorovyeApiHandler::previewFeed();
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit($res);
        }
        flash('ok', t('sberzdorovye.flash.preview_ok', [
            'doctors' => (string)$res['doctors'],
            'services' => (string)$res['services'],
            'slots' => (string)$res['slots'],
        ]));
        redirect('/sberzdorovye');
    }

    if ($action === 'save_service') {
        $productId = (int)($body['product_id'] ?? 0);
        $externalId = trim((string)($body['external_id'] ?? ''));
        $enabled = !empty($body['booking_enabled']);
        if ($productId > 0) {
            SberzdorovyeRepository::upsertService($productId, $externalId, $enabled);
        }
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit(['ok' => true, 'product_id' => $productId]);
        }
        flash('ok', t('sberzdorovye.flash.service_saved'));
        redirect('/sberzdorovye');
    }

    if (AgentHttp::wantsJson()) {
        AgentHttp::error(t('sberzdorovye.err.action'), 400);
    }
    flash('err', t('sberzdorovye.err.action'));
    redirect('/sberzdorovye');
}

$config = SberzdorovyeConfig::safeSnapshot();
$doctors = SberzdorovyeRepository::listDoctors(false);
$services = SberzdorovyeRepository::listServices(false);
$appointmentsCount = SberzdorovyeRepository::countAppointments();
$logs = SberzdorovyeRepository::recentLogs(20);

$staffMap = [];
foreach (UsersRepository::listEnabledStaff() as $st) {
    $staffMap[(int)$st['id']] = (string)($st['name'] ?: $st['login']);
}

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'config' => $config,
        'doctors_count' => count($doctors),
        'services_count' => count($services),
        'appointments_count' => $appointmentsCount,
        'logs' => $logs,
    ]);
}

View::render('status', [
    'title' => t('sberzdorovye.title.status'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('sberzdorovye.menu.status'), 'current' => true],
    ]),
    'config' => $config,
    'doctors' => $doctors,
    'services' => $services,
    'staffMap' => $staffMap,
    'appointmentsCount' => $appointmentsCount,
    'logs' => $logs,
    'canEdit' => Auth::can('sberzdorovye.edit'),
    'canSettings' => Auth::capability('SUPERADMIN_ACCESS'),
], 'layout', 'sberzdorovye');
