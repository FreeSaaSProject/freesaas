<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$provider = BanksConfig::normalizeProvider((string)($_POST['provider'] ?? $_GET['provider'] ?? ''));

try {
    BanksEgressIp::assertUsableOrThrow();
} catch (Throwable $e) {
    if ($wantsJson) {
        AgentHttp::error($e->getMessage(), 400);
        return;
    }
    flash_set('error', $e->getMessage());
    redirect($provider !== '' ? '/banks/setup/' . rawurlencode($provider) . '?step=egress' : '/banks');
}

$hook = EventBus::emit('banks.probe', [
    'provider' => $provider,
    'handled' => false,
    'result' => null,
]);
if (empty($hook['handled'])) {
    if ($wantsJson) {
        AgentHttp::error(t('banks.probe.unsupported'), 400);
        return;
    }
    flash_set('error', t('banks.probe.unsupported'));
    redirect($provider !== '' ? '/banks/setup/' . rawurlencode($provider) : '/banks');
}

$provider = BanksConfig::normalizeProvider((string)($hook['provider'] ?? $provider));
$result = is_array($hook['result'] ?? null) ? $hook['result'] : [];
if ($wantsJson) {
    if (!empty($result['credentials_ok'])) {
        AgentHttp::emit(['ok' => true] + $result);
        return;
    }
    AgentHttp::error((string)($result['message'] ?? t('banks.err.oauth_token')), 400, $result);
    return;
}

$msg = (string)($result['message'] ?? '');
if (!empty($result['authorize_url'])) {
    $msg .= "\n" . t('banks.probe.next_oauth') . ': ' . (string)$result['authorize_url'];
}
flash_set(!empty($result['credentials_ok']) ? 'ok' : 'error', $msg);
$back = $provider !== '' ? '/banks/setup/' . rawurlencode($provider) : '/banks';
redirect($back);
