<?php
declare(strict_types=1);

/** GET|POST /configurator/settings — consent link and request limit of the public form. */
$message = '';
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $url = trim((string)($_POST['consent_url'] ?? ''));
        if ($url !== '' && !preg_match('#^(https?://|/)[^\s"<>]*$#i', $url)) {
            throw new InvalidArgumentException(t('configurator.settings.err_url'));
        }
        $handoff = trim((string)($_POST['handoff_url'] ?? ''));
        if ($handoff !== '' && ConfiguratorScope::handoffUrl($handoff) === '') {
            throw new InvalidArgumentException(t('configurator.settings.err_handoff'));
        }
        Config::set('configurator', 'consent_url', $url);
        Config::set('configurator', 'handoff_url', $handoff);
        Config::set('configurator', 'rate_per_minute', (string)max(1, min(120, (int)($_POST['rate_per_minute'] ?? 6))));
        $message = t('core.common.saved');
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$hosts = [];
if (ConfiguratorSchema::hostReady()) {
    $st = Database::pdo()->query('SELECT id, host, name, enabled, configurator FROM base_site_hosts ORDER BY is_default DESC, id ASC');
    foreach ($st ? $st->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
        $hosts[] = [
            'id' => (int)$row['id'],
            'host' => (string)$row['host'],
            'name' => (string)$row['name'],
            'enabled' => (int)$row['enabled'] === 1,
            'configurator' => (int)$row['configurator'] === 1,
        ];
    }
}
$catalog = ConfiguratorCatalog::current();
$counts = array_fill_keys(ConfiguratorManifest::ROLES, 0);
foreach ($catalog['modules'] as $m) {
    $counts[(string)$m['role']]++;
}

$state = [
    'consent_url' => (string)Config::get('configurator', 'consent_url', ''),
    'handoff_url' => ConfiguratorHosts::handoffUrl(),
    'rate_per_minute' => ConfiguratorHosts::ratePerMinute(),
    'hosts' => $hosts,
    'sites_enabled' => ModuleManager::isEnabled('sites'),
    'intake_enabled' => ConfiguratorApi::canRequest(),
    'link_available' => ConfiguratorLink::available(),
    'roles' => $counts,
];
if (AgentHttp::wantsJson()) {
    if ($error !== '') {
        AgentHttp::error($error, 400);

        return;
    }
    AgentHttp::emit(['ok' => true] + $state);

    return;
}
View::render('settings', $state + [
    'title' => t('configurator.settings.title'),
    'message' => $message,
    'error' => $error,
], 'layout', 'configurator');
