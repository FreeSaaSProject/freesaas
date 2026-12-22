<?php
declare(strict_types=1);

$canManage = Auth::can('onec.manage') && Auth::capability('SUPERADMIN_ACCESS');
$connections = [];
foreach (OnecConnectionsRepository::all() as $c) {
    if (!$canManage) {
        unset($c['username'], $c['base_url']); // credentials and the internal address are for the director only
    }
    $cfg = OnecConfigurations::get((string)$c['config_id']);
    $runs = OnecStateRepository::runs((int)$c['id'], 1);
    $c['config_label'] = $cfg !== null ? t($cfg->labelKey()) : '';
    $c['draft'] = $cfg !== null && $cfg->draft();
    $c['entities_enabled'] = $cfg !== null ? OnecSync::enabledEntities($c, $cfg) : [];
    $c['state'] = OnecStateRepository::all((int)$c['id']);
    $c['last_run'] = $runs[0] ?? null;
    $c['lan_blocked'] = !empty($c['allow_private']) && !OnecSync::lanAllowed($c);
    $connections[] = $c;
}

$configs = [];
foreach (OnecConfigurations::ids() as $id) {
    $cfg = OnecConfigurations::get($id);
    if ($cfg !== null) {
        $configs[] = ['id' => $id, 'label' => t($cfg->labelKey()), 'draft' => $cfg->draft(), 'module' => OnecConfigurations::moduleOf($id), 'valid' => OnecConfigurations::validate($cfg) === []];
    }
}

$payload = [
    'ok' => true,
    'data_mode' => ImportDataMode::mode(),
    'configurations' => $configs,
    'connections' => $connections,
];

if (AgentHttp::wantsJson()) {
    AgentHttp::emit($payload);

    return;
}

View::render('index', [
    'title' => t('onec.title'),
    'breadcrumbs' => Breadcrumbs::withHome([['label' => t('onec.title'), 'current' => true]]),
    'payload' => $payload,
    'canManage' => $canManage,
    'canSync' => Auth::can('onec.sync'),
    'csrf' => class_exists('Csrf', false) ? Csrf::token() : '',
], 'layout', 'onec');
