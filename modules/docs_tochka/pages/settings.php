<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$message = '';
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $values = $_POST;
        $choice = trim((string)($values['account_choice'] ?? ''));
        $before = DocsTochkaConfig::accountId();
        $manualChanged = (array_key_exists('account_id', $values) && trim((string)$values['account_id']) !== $before)
            || (array_key_exists('customer_code', $values) && trim((string)$values['customer_code']) !== DocsTochkaConfig::customerCode());
        $useChoice = $choice !== '' && !$manualChanged && ($choice !== $before || DocsTochkaConfig::customerCode() === '');
        if ($useChoice) {
            unset($values['account_id'], $values['customer_code']);
        }
        DocsTochkaConfig::save($values);
        if ($useChoice) {
            $connId = DocsTochkaConfig::connectionId();
            DocsTochkaSetup::selectAccount($choice);
            if (array_key_exists('connection_id', $values)) {
                DocsTochkaConfig::save(['connection_id' => $connId]);
            }
        }
        $message = t('core.common.saved');
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$cfg = DocsTochkaConfig::public();
$accounts = DocsTochkaSetup::accounts(DocsTochkaPush::resolveAuth())['items'];
$connections = array_map(static fn(array $c): array => [
    'id' => (int)$c['id'],
    'label' => (string)$c['label'],
], DocsTochkaSetup::connections());
if ($wantsJson) {
    AgentHttp::emit([
        'ok' => $error === '',
        'message' => $message !== '' ? $message : null,
        'error' => $error !== '' ? $error : null,
        'settings' => $cfg,
        'accounts' => $accounts,
        'connections' => $connections,
    ]);
    return;
}

View::render('settings', [
    'title' => t('docs_tochka.menu.settings'),
    'cfg' => $cfg,
    'accounts' => $accounts,
    'connections' => $connections,
    'message' => $message,
    'error' => $error,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('docs.menu.group'), 'href' => '/documents'],
        ['label' => t('docs_tochka.menu.status'), 'href' => '/docs-tochka/status'],
        ['label' => t('docs_tochka.menu.settings'), 'current' => true],
    ]),
], 'layout', 'docs_tochka');
