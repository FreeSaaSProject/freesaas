<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$message = '';
$error = '';

$items = BankConnectionsRepository::listAll();
$enriched = [];
$latestByProvider = [];
$connCountByProvider = [];
foreach ($items as $row) {
    $cid = (int)($row['id'] ?? 0);
    $prov = (string)($row['provider'] ?? '');
    $counts = BankAccountLinksRepository::countsForConnection($cid);
    $row['linked_count'] = $counts['linked'];
    $row['syncing_count'] = $counts['syncing'];
    $row['in_auto_sync'] = $counts['syncing'] > 0 && (string)($row['status'] ?? '') === 'active';
    $enriched[] = $row;
    if ($prov === '') {
        continue;
    }
    $connCountByProvider[$prov] = (int)($connCountByProvider[$prov] ?? 0) + 1;
    if (!isset($latestByProvider[$prov])) {
        $latestByProvider[$prov] = $cid;
    }
}
$items = $enriched;
$setupAll = BanksSetupWizard::allSnapshots();
$hubPanelsPayload = EventBus::emit('banks.hub.panels', ['panels' => []]);
$hubPanels = is_array($hubPanelsPayload['panels'] ?? null) ? $hubPanelsPayload['panels'] : [];

$providers = [];
foreach (BanksConfig::oauthProviders() as $p) {
    $connId = $latestByProvider[$p] ?? 0;
    $setup = $setupAll[$p] ?? ['status' => 'not_started', 'current_step' => ''];
    $configured = BanksConfig::providerConfigured($p);
    $cfgPayload = EventBus::emit('banks.provider.configured', [
        'provider' => $p,
        'configured' => $configured,
    ]);
    if (!empty($cfgPayload['configured'])) {
        $configured = true;
    }
    $providers[] = [
        'id' => $p,
        'label' => BanksConfig::providerLabel($p),
        'configured' => $configured,
        'verified' => BanksConfig::providerVerified($p),
        'connection_id' => $connId,
        'connections_count' => (int)($connCountByProvider[$p] ?? 0),
        'setup_status' => (string)($setup['status'] ?? 'not_started'),
        'setup_step' => (string)($setup['current_step'] ?? ''),
    ];
}

$cronStatus = BanksConfig::autoSyncCronStatus();
$autoSyncOn = BanksConfig::autoSyncEnabled();
$canSettings = Auth::capability('SUPERADMIN_ACCESS');

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'items' => $items,
        'providers' => $providers,
        'setup' => $setupAll,
        'hub_panels' => $hubPanels,
        'auto_sync_enabled' => $autoSyncOn,
        'auto_sync_lookback_days' => BanksConfig::autoSyncLookbackDays(),
        'cron' => $cronStatus,
        'default_move_type_id' => BanksConfig::defaultMoveTypeId(),
        'setup_ui' => '/banks/setup/{provider}',
    ]);
    return;
}

$flash = flash_take();
if ($flash && $message === '' && $error === '') {
    if (($flash['type'] ?? '') === 'ok') {
        $message = (string)$flash['message'];
    } else {
        $error = (string)$flash['message'];
    }
}

$fileLinks = BankAccountLinksRepository::listFileLinks();
$ledgerAccounts = class_exists('LedgerAccountsRepository', false)
    ? LedgerAccountsRepository::names(true)
    : [];

$hubActive = strtolower(trim((string)($_GET['tab'] ?? 'connections')));
if (!in_array($hubActive, ['connections', 'import'], true)) {
    $hubActive = 'connections';
}

View::render('list', [
    'title' => t('banks.list.title'),
    'items' => $items,
    'providers' => $providers,
    'hubPanels' => $hubPanels,
    'canConnect' => Auth::can('banks.connect'),
    'canSync' => Auth::can('banks.sync'),
    'canSettings' => $canSettings,
    'autoSyncOn' => $autoSyncOn,
    'cronStatus' => $cronStatus,
    'fileLinks' => $fileLinks,
    'ledgerAccounts' => $ledgerAccounts,
    'hubActive' => $hubActive,
    'message' => $message,
    'error' => $error,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('banks.menu.list'), 'current' => true],
    ]),
], 'layout', 'banks');
