<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
if (!LedgerSupplierQuick::allowed()) {
    if ($wantsJson) {
        AgentHttp::error(t('ledger.err.forbidden'), 403);
        return;
    }
    http_response_code(403);
    View::render('error', ['title' => t('core.common.forbidden'), 'message' => t('ledger.err.forbidden')]);
    return;
}

try {
    $res = LedgerSupplierQuick::create($_POST);
} catch (Throwable $e) {
    if ($wantsJson) {
        AgentHttp::error($e->getMessage(), 400);
        return;
    }
    flash_set('warn', $e->getMessage());
    redirect(NavContext::backOr('/ledger/moves'));
    return;
}

$key = $res['created'] ? 'ledger.supplier_quick.created' : 'ledger.supplier_quick.reused';
$message = t($key, ['name' => $res['name']]);
if (!$res['attached']) {
    $message .= '. ' . t('ledger.supplier_quick.save_hint');
}
if (!$wantsJson || !empty($_POST['flash'])) {
    flash_set('ok', $message);
}
if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'id' => $res['supplier_id'], 'message' => $message] + $res);
    return;
}
redirect(NavContext::backOr('/ledger/moves'));
