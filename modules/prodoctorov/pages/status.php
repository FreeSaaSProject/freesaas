<?php
declare(strict_types=1);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::can('prodoctorov.edit')) {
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
    if ($action === 'ping') {
        $res = MedflexClient::ping();
        ProdoctorovRepository::addLog('ping', $res['ok'] ? 'ok' : 'error', $res['message']);
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit($res);
        }
        flash($res['ok'] ? 'ok' : 'err', $res['ok']
            ? t('prodoctorov.flash.ping_ok', ['mode' => $res['mode']])
            : t('prodoctorov.err.sync', ['msg' => $res['message']]));
        redirect('/prodoctorov');
    }

    if ($action === 'push_schedule') {
        $res = ProdoctorovScheduleExporter::pushSchedule();
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit($res);
        }
        flash($res['ok'] ? 'ok' : 'err', $res['ok']
            ? t('prodoctorov.flash.schedule_ok', ['doctors' => (string)$res['doctors'], 'slots' => (string)$res['slots']])
            : t('prodoctorov.err.sync', ['msg' => $res['error']]));
        redirect('/prodoctorov');
    }

    if ($action === 'push_services') {
        $res = ProdoctorovScheduleExporter::pushServices();
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit($res);
        }
        flash($res['ok'] ? 'ok' : 'err', $res['ok']
            ? t('prodoctorov.flash.services_ok', ['services' => (string)$res['services']])
            : t('prodoctorov.err.sync', ['msg' => $res['error']]));
        redirect('/prodoctorov');
    }

    if ($action === 'sync_meta') {
        $res = ProdoctorovScheduleExporter::syncDoctorMeta();
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit($res);
        }
        flash($res['ok'] ? 'ok' : 'err', $res['ok']
            ? t('prodoctorov.flash.meta_ok', ['updated' => (string)$res['updated']])
            : t('prodoctorov.err.sync', ['msg' => $res['error']]));
        redirect('/prodoctorov');
    }

    if ($action === 'save_service') {
        $productId = (int)($body['product_id'] ?? 0);
        $externalId = trim((string)($body['external_id'] ?? ''));
        $enabled = !empty($body['booking_enabled']);
        if ($productId > 0) {
            ProdoctorovRepository::upsertService($productId, $externalId, $enabled);
        }
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit(['ok' => true, 'product_id' => $productId]);
        }
        flash('ok', t('prodoctorov.flash.service_saved'));
        redirect('/prodoctorov');
    }

    if (AgentHttp::wantsJson()) {
        AgentHttp::error(t('prodoctorov.err.action'), 400);
    }
    flash('err', t('prodoctorov.err.action'));
    redirect('/prodoctorov');
}

$config = ProdoctorovConfig::safeSnapshot();
$readiness = ProdoctorovScheduleExporter::readiness();
$doctors = ProdoctorovRepository::listDoctors(false);
$services = ProdoctorovRepository::listServices(false);
$appointmentsCount = ProdoctorovRepository::countAppointments();
$logs = ProdoctorovRepository::recentLogs(20);

$staffMap = [];
foreach (UsersRepository::listEnabledStaff() as $st) {
    $staffMap[(int)$st['id']] = (string)($st['name'] ?: $st['login']);
}

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'config' => $config,
        'readiness' => $readiness,
        'doctors_count' => count($doctors),
        'services_count' => count($services),
        'appointments_count' => $appointmentsCount,
        'logs' => $logs,
    ]);
}

View::render('status', [
    'title' => t('prodoctorov.title.status'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('prodoctorov.menu.status'), 'current' => true],
    ]),
    'config' => $config,
    'readiness' => $readiness,
    'doctors' => $doctors,
    'services' => $services,
    'staffMap' => $staffMap,
    'appointmentsCount' => $appointmentsCount,
    'logs' => $logs,
    'canEdit' => Auth::can('prodoctorov.edit'),
    'canSettings' => Auth::capability('SUPERADMIN_ACCESS'),
], 'layout', 'prodoctorov');
