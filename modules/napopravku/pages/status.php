<?php
declare(strict_types=1);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::can('napopravku.edit')) {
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
        $res = NapopravkuRtaClient::ping();
        NapopravkuRepository::addLog('ping', $res['ok'] ? 'ok' : 'error', $res['message']);
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit($res);
        }
        flash($res['ok'] ? 'ok' : 'err', $res['ok']
            ? t('napopravku.flash.ping_ok', ['mode' => $res['mode']])
            : t('napopravku.err.sync', ['msg' => $res['message']]));
        redirect('/napopravku');
    }

    if ($action === 'push_catalog') {
        $res = NapopravkuExporter::pushCatalog();
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit($res);
        }
        flash($res['ok'] ? 'ok' : 'err', $res['ok']
            ? t('napopravku.flash.catalog_ok', [
                'doctors' => (string)$res['doctors'],
                'services' => (string)$res['services'],
            ])
            : t('napopravku.err.sync', ['msg' => $res['error']]));
        redirect('/napopravku');
    }

    if ($action === 'push_schedule') {
        $res = NapopravkuExporter::pushSchedule();
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit($res);
        }
        flash($res['ok'] ? 'ok' : 'err', $res['ok']
            ? t('napopravku.flash.schedule_ok', ['doctors' => (string)$res['doctors'], 'slots' => (string)$res['slots']])
            : t('napopravku.err.sync', ['msg' => $res['error']]));
        redirect('/napopravku');
    }

    if ($action === 'poll_appointments') {
        $res = NapopravkuAppointmentPoller::poll();
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit($res);
        }
        flash($res['ok'] ? 'ok' : 'err', $res['ok']
            ? t('napopravku.flash.poll_ok', ['fetched' => (string)$res['fetched'], 'created' => (string)$res['created']])
            : t('napopravku.err.sync', ['msg' => $res['error']]));
        redirect('/napopravku');
    }

    if ($action === 'save_service') {
        $productId = (int)($body['product_id'] ?? 0);
        $externalId = trim((string)($body['external_id'] ?? ''));
        $enabled = !empty($body['booking_enabled']);
        if ($productId > 0) {
            NapopravkuRepository::upsertService($productId, $externalId, $enabled);
        }
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit(['ok' => true, 'product_id' => $productId]);
        }
        flash('ok', t('napopravku.flash.service_saved'));
        redirect('/napopravku');
    }

    if (AgentHttp::wantsJson()) {
        AgentHttp::error(t('napopravku.err.action'), 400);
    }
    flash('err', t('napopravku.err.action'));
    redirect('/napopravku');
}

$config = NapopravkuConfig::safeSnapshot();
$doctors = NapopravkuRepository::listDoctors(false);
$services = NapopravkuRepository::listServices(false);
$appointmentsCount = NapopravkuRepository::countAppointments();
$logs = NapopravkuRepository::recentLogs(20);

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
    'title' => t('napopravku.title.status'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('napopravku.menu.status'), 'current' => true],
    ]),
    'config' => $config,
    'doctors' => $doctors,
    'services' => $services,
    'staffMap' => $staffMap,
    'appointmentsCount' => $appointmentsCount,
    'logs' => $logs,
    'canEdit' => Auth::can('napopravku.edit'),
    'canSettings' => Auth::capability('SUPERADMIN_ACCESS'),
], 'layout', 'napopravku');
