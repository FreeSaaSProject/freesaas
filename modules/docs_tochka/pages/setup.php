<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$action = (string)($_POST['action'] ?? '');
$message = t('core.common.saved');
$authorizeUrl = '';

try {
    if ($action === 'grant') {
        $conn = DocsTochkaSetup::connection();
        if ($conn === null) {
            throw new RuntimeException(t('docs_tochka.err.connection'));
        }
        if (!Auth::can('banks.connect')) {
            throw new RuntimeException(t('docs_tochka.err.banks_connect'));
        }
        DocsTochkaSetup::autoSelectAccount();
        $started = BankOAuth::reauthorize((int)$conn['id'], '/docs-tochka/status');
        $authorizeUrl = (string)$started['url'];
    } elseif ($action === 'select_account') {
        DocsTochkaSetup::selectAccount(trim((string)($_POST['account_id'] ?? '')));
    } elseif ($action === 'save_jwt') {
        $jwt = trim((string)($_POST['invoice_jwt'] ?? ''));
        if ($jwt === '') {
            throw new InvalidArgumentException(t('docs_tochka.err.jwt_empty'));
        }
        DocsTochkaConfig::save(['invoice_jwt' => $jwt]);
        DocsTochkaSetup::autoSelectAccount();
    } elseif ($action === 'clear_jwt') {
        DocsTochkaConfig::save(['invoice_jwt_clear' => 1]);
    } elseif ($action === 'recheck') {
        DocsTochkaSetup::autoSelectAccount();
        $message = t('docs_tochka.wizard.rechecked');
    } else {
        throw new InvalidArgumentException(t('docs_tochka.err.action'));
    }
} catch (Throwable $e) {
    if ($wantsJson) {
        AgentHttp::error($e->getMessage(), 400);
        return;
    }
    flash_set('error', $e->getMessage());
    redirect('/docs-tochka/status');
}

if ($authorizeUrl !== '') {
    if ($wantsJson) {
        AgentHttp::emit(['ok' => true, 'authorize_url' => $authorizeUrl]);
        return;
    }
    redirect($authorizeUrl);
}
if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'message' => $message, 'status' => DocsTochkaSetup::snapshot()]);
    return;
}
flash_set('ok', $message);
redirect('/docs-tochka/status');
