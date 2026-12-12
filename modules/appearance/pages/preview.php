<?php
declare(strict_types=1);

if (!class_exists('UserPrefsRepository', false)) {
    http_response_code(400);
    echo t('appearance.err.forbidden');
    return;
}

$uid = Auth::userId();
$action = (string)($_POST['action'] ?? 'set_pack');
$ret = trim((string)($_POST['ret'] ?? '/'));
if ($ret === '' || $ret[0] !== '/') {
    $ret = '/';
}

try {
    if ($action === 'set_pack') {
        $raw = trim((string)($_POST['pack_id'] ?? ''));
        if ($raw === '' || $raw === 'stock' || $raw === 'none') {
            UserPrefsRepository::set($uid, AppearancePacks::PREF_PACK, 'stock');
            $msg = t('appearance.msg.pack_set', ['id' => t('appearance.pack.stock')]);
        } else {
            $pack = AppearanceConfig::safeId($raw);
            if ($pack === '' || AppearancePacks::get($pack) === null) {
                throw new RuntimeException(t('appearance.err.unknown_pack'));
            }
            UserPrefsRepository::set($uid, AppearancePacks::PREF_PACK, $pack);
            $msg = t('appearance.msg.pack_set', ['id' => $pack]);
        }
    } else {
        throw new RuntimeException(t('appearance.err.forbidden'));
    }
} catch (Throwable $e) {
    if (class_exists('AgentHttp', false) && AgentHttp::wantsJson()) {
        AgentHttp::error($e->getMessage(), 400);
    }
    redirect($ret . (strpos($ret, '?') === false ? '?' : '&') . 'error=' . rawurlencode($e->getMessage()));
}

if (class_exists('AgentHttp', false) && AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'message' => $msg, 'resolve' => AppearancePacks::resolve()]);
}

redirect($ret . (strpos($ret, '?') === false ? '?' : '&') . 'msg=' . rawurlencode($msg));
