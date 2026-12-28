<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = trim((string)($_POST['action'] ?? $_GET['action'] ?? ''));
$provider = BanksConfig::normalizeProvider((string)($_POST['provider'] ?? $_GET['provider'] ?? ''));

if ($method === 'GET' && ($action === 'download' || isset($_GET['download']))) {
    $hook = EventBus::emit('banks.csr.download', [
        'provider' => $provider,
        'handled' => false,
        'status' => null,
        'filename' => '',
        'path' => '',
    ]);
    $st = is_array($hook['status'] ?? null) ? $hook['status'] : [];
    if (empty($hook['handled']) || empty($st['readable'])) {
        if ($wantsJson) {
            AgentHttp::error(t('banks.err.csr_missing'), 404);
            return;
        }
        flash_set('error', t('banks.err.csr_missing'));
        redirect($provider !== '' ? '/banks/settings?tab=' . rawurlencode($provider) : '/banks/settings');
    }
    $name = trim((string)($hook['filename'] ?? 'Company.csr'));
    header('Content-Type: application/pkcs10');
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $name) . '"');
    header('Content-Length: ' . (string)($st['bytes'] ?? 0));
    header('X-Content-Type-Options: nosniff');
    readfile((string)($hook['path'] ?? $st['path'] ?? ''));
    exit;
}

if ($method !== 'POST') {
    $hook = EventBus::emit('banks.csr.status', [
        'provider' => $provider,
        'handled' => false,
        'csr' => null,
    ]);
    if ($wantsJson) {
        AgentHttp::emit(['ok' => true, 'csr' => $hook['csr'] ?? null]);
        return;
    }
    $tab = (string)($hook['provider'] ?? $provider);
    redirect($tab !== '' ? '/banks/settings?tab=' . rawurlencode($tab) : '/banks/settings');
}

try {
    $in = $wantsJson ? AgentOps::requestInput() : $_POST;
    $hook = EventBus::emit('banks.csr.generate', [
        'provider' => $provider !== '' ? $provider : BanksConfig::normalizeProvider((string)($in['provider'] ?? '')),
        'input' => [
            'organization' => (string)($in['organization'] ?? $in['org'] ?? ''),
            'inn' => (string)($in['inn'] ?? ''),
            'common_name' => (string)($in['common_name'] ?? $in['cn'] ?? ''),
            'email' => (string)($in['email'] ?? ''),
            'client_id' => (string)($in['client_id'] ?? ''),
            'force' => !empty($in['force']) || (string)($in['force'] ?? '') === '1',
        ],
        'handled' => false,
        'generated' => null,
        'csr' => null,
    ]);
    if (empty($hook['handled'])) {
        throw new RuntimeException(t('banks.csr.unsupported'));
    }
    if ($wantsJson) {
        AgentHttp::emit([
            'ok' => true,
            'csr' => $hook['csr'] ?? null,
            'generated' => $hook['generated'] ?? null,
            'download_path' => '/banks/settings/csr?action=download',
        ]);
        return;
    }
    $generated = is_array($hook['generated'] ?? null) ? $hook['generated'] : [];
    flash_set('ok', t('banks.csr.generated', [
        'file' => (string)($generated['csr_filename'] ?? 'CSR'),
        'subject' => (string)($generated['subject'] ?? ''),
    ]));
} catch (Throwable $e) {
    if ($wantsJson) {
        AgentHttp::error($e->getMessage(), 400);
        return;
    }
    flash_set('error', $e->getMessage());
}

$tab = BanksConfig::normalizeProvider((string)($_POST['provider'] ?? $provider));
redirect($tab !== '' ? '/banks/settings?tab=' . rawurlencode($tab) : '/banks/settings');
