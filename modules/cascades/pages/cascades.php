<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * /cascades — каскады отправки и журнал запусков.
 * Смотреть и отменять запуски — wahelp.send; настраивать каскады и каскад Wahelp — wahelp.admin.
 * GET ?edit=ID|new — форма; ?view=log[&status=] — журнал. POST action=save|delete|wahelp_config|cancel.
 */

if (!CascadeProvider::available()) {
    if (AgentHttp::wantsJson() || AgentHttp::capturing()) {
        AgentHttp::error(t('cascades.unavailable'), 503);
    }
    View::render('unavailable', ['title' => t('cascades.cas.title')], 'layout', 'cascades');
    return;
}
if (!Auth::can('wahelp.send')) {
    http_response_code(403);
    return;
}
$wantsJson = AgentHttp::wantsJson();
$canEdit = Auth::can('wahelp.admin');
$error = '';
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $back = '/cascades';
    try {
        // Агенту — только остановка запуска. Правка, включение, удаление каскадов и каскад Wahelp — человек.
        if (AgentHttp::capturing() && $action !== 'cancel') {
            http_response_code(403);
            return;
        }
        WahelpUi::agentOnly($action, ['cancel']);
        if (!CascadeRunner::ready()) {
            throw new RuntimeException(t('cascades.err.migrate'));
        }
        if ($action === 'start') {
            CascadeRunner::start((int)($_POST['id'] ?? 0), (string)($_POST['phone'] ?? ''), 0, 0,
                (string)($_POST['text'] ?? ''), 0, (int)Auth::userId());
            redirect('/cascades?view=log');
            return;
        } elseif ($action === 'cancel') {
            CascadeRunner::cancel((int)($_POST['run'] ?? 0));
            $message = t('cascades.cas.canceled');
            $back = '/cascades?view=log';
        } else {
            if (!$canEdit) {
                throw new RuntimeException(t('cascades.err.no_admin_right'));
            }
            if ($action === 'save') {
                $steps = [];
                $chs = (array)($_POST['step_ch'] ?? []);
                $waits = (array)($_POST['step_wait'] ?? []);
                $untils = (array)($_POST['step_until'] ?? []);
                foreach (array_values($chs) as $k => $ch) {
                    $steps[] = ['ch' => (string)$ch, 'wait' => (int)(array_values($waits)[$k] ?? 0), 'until' => (string)(array_values($untils)[$k] ?? 'delivered')];
                }
                $id = CascadeRunner::save(
                    (int)($_POST['id'] ?? 0),
                    (string)($_POST['name'] ?? ''),
                    (string)($_POST['mode'] ?? 'wait'),
                    $steps,
                    (string)($_POST['wahelp_name'] ?? ''),
                    !empty($_POST['enabled']),
                    (int)Auth::userId()
                );
                if ($wantsJson) {
                    AgentHttp::emit(['ok' => true, 'id' => $id]);
                }
                $message = t('cascades.flash.saved');
            } elseif ($action === 'delete') {
                CascadeRunner::delete((int)($_POST['id'] ?? 0));
                $message = t('cascades.cas.deleted');
            } elseif ($action === 'wahelp_config') {
                // Порядок каналов каскада Wahelp «по умолчанию» — меняется в самом Wahelp для всего проекта.
                $cfg = WahelpApi::cascadeConfig();
                $order = [];
                foreach ((array)($_POST['wh_ch'] ?? []) as $chId => $on) {
                    if ($on === '1') {
                        $order[(int)$chId] = (int)($_POST['wh_pos'][$chId] ?? 99);
                    }
                }
                asort($order);
                $cfg['default'] = array_map('intval', array_keys($order));
                $cfg['prioritize_last_active_chat'] = !empty($_POST['last_active']);
                WahelpApi::saveCascadeConfig($cfg);
                $message = t('cascades.cas.wahelp_saved');
            } else {
                throw new InvalidArgumentException(t('core.common.not_found'));
            }
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
        if ($wantsJson) {
            AgentHttp::error($error, 400);
        }
    }
    if ($wantsJson) {
        AgentHttp::emit(['ok' => true]);
    }
    if ($error === '' || $action !== 'save') {
        WahelpUi::flash($message, $error);
        redirect($back);
    }
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    [$message, $error] = WahelpUi::takeFlash();
}

$view = (string)($_GET['view'] ?? '');
$channels = array_values(array_filter(WahelpStore::channels(), static fn(array $c): bool => (int)$c['active'] === 1));
$channelMap = WahelpStore::channelMap();

if ($view === 'log') {
    $status = (string)($_GET['status'] ?? '');
    if (!in_array($status, ['', 'running', 'done', 'unconfirmed', 'failed', 'canceled'], true)) {
        $status = '';
    }
    $page = max(1, (int)($_GET['page'] ?? 1));
    $runs = CascadeRunner::runs(['status' => $status, 'client' => (int)($_GET['client'] ?? 0), 'limit' => 50, 'offset' => ($page - 1) * 50]);
    $logs = CascadeRunner::logsFor(array_map(static fn(array $r): int => (int)$r['id'], $runs['items']));
    if ($wantsJson) {
        AgentHttp::emit(['ok' => true, 'total' => $runs['total'], 'items' => array_map(static fn(array $r): array => [
            'id' => (int)$r['id'], 'cascade' => (string)$r['cascade_name'], 'status' => (string)$r['status'],
            'client_id' => (int)$r['client_id'], 'phone' => (string)$r['phone'], 'result' => (string)$r['result'],
            'created_at' => (int)$r['created_at'], 'finished_at' => (int)$r['finished_at'],
            'log' => array_map(static fn(array $l): array => ['step' => (int)$l['step'], 'channel' => (string)$l['channel'], 'action' => (string)$l['action'], 'note' => (string)$l['note'], 'at' => (int)$l['created_at']], $logs[(int)$r['id']] ?? []),
        ], $runs['items'])]);
    }
    View::render('cascade_log', [
        'title' => t('cascades.cas.log_title'),
        'breadcrumbs' => WahelpUi::crumbs(),
        'tab' => 'cascades',
        'runs' => $runs['items'],
        'total' => $runs['total'],
        'page' => $page,
        'logs' => $logs,
        'status' => $status,
        'message' => $message,
        'error' => $error,
        'staffNames' => WahelpStore::staff(),
    ], 'layout', 'cascades');
    return;
}

$items = CascadeRunner::all();
if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'items' => array_map(static fn(array $c): array => [
        'id' => (int)$c['id'], 'name' => (string)$c['name'], 'mode' => (string)$c['mode'], 'enabled' => (int)$c['enabled'] === 1,
        'steps' => CascadeRunner::steps($c), 'wahelp_name' => (string)$c['wahelp_name'],
    ], $items)]);
}

$edit = null;
$editKey = (string)($_GET['edit'] ?? '');
if ($canEdit && $editKey !== '') {
    $edit = $editKey === 'new'
        ? ['id' => 0, 'name' => '', 'mode' => 'wait', 'steps' => '[]', 'wahelp_name' => '', 'enabled' => 1]
        : CascadeRunner::find((int)$editKey);
}
if ($error !== '' && $canEdit && ($_POST['action'] ?? '') === 'save') {
    $posted = [];
    foreach (array_values((array)($_POST['step_ch'] ?? [])) as $k => $ch) {
        $posted[] = ['ch' => $ch === 'sms' ? 'sms' : (int)$ch, 'wait' => (int)(array_values((array)($_POST['step_wait'] ?? []))[$k] ?? 0), 'until' => (string)(array_values((array)($_POST['step_until'] ?? []))[$k] ?? 'delivered')];
    }
    $edit = [
        'id' => (int)($_POST['id'] ?? 0), 'name' => (string)($_POST['name'] ?? ''), 'mode' => (string)($_POST['mode'] ?? 'wait'),
        'steps' => json_encode($posted), 'wahelp_name' => (string)($_POST['wahelp_name'] ?? ''), 'enabled' => !empty($_POST['enabled']) ? 1 : 0,
    ];
}

// Каскад самого Wahelp (порядок каналов «по умолчанию») — для админа.
$wahelpCfg = null;
$wahelpCfgError = '';
if ($canEdit && $edit === null && WahelpConfig::configured()) {
    try {
        $wahelpCfg = WahelpApi::cascadeConfig();
    } catch (Throwable $e) {
        $wahelpCfgError = $e->getMessage();
    }
}

View::render('cascades', [
    'title' => t('cascades.cas.title'),
    'breadcrumbs' => WahelpUi::crumbs(),
    'tab' => 'cascades',
    'items' => $items,
    'edit' => $edit,
    'canEdit' => $canEdit,
    'channels' => $channels,
    'channelMap' => $channelMap,
    'smsAvailable' => CascadeRunner::smsAvailable(),
    'wahelpCfg' => $wahelpCfg,
    'wahelpCfgError' => $wahelpCfgError,
    'message' => $message,
    'error' => $error,
    'ready' => CascadeRunner::ready(),
], 'layout', 'cascades');
