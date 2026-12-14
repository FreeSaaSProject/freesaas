<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$message = '';
$error = '';
$legacyApiKeyPlain = '';
$legacyApiKeyJustGenerated = false;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'legacy_api_key_generate') {
            $legacyApiKeyPlain = LikespaConfig::generateLegacyApiKey();
            $legacyApiKeyJustGenerated = true;
            $message = t('likespa.settings.legacy_api_key.generated');
            if ($wantsJson) {
                AgentHttp::emit([
                    'ok' => true,
                    'legacy_api_key' => $legacyApiKeyPlain,
                    'legacy_api_key_set' => true,
                    'legacy_api_key_masked' => LikespaConfig::legacyApiKeyMasked(),
                ]);
                return;
            }
        } else {
            LikespaConfig::saveFromPost($_POST);
            SystemFlyerPromo::saveFromPost($_POST);
            if (array_key_exists('free_ticket_threshold', $_POST)) {
                FreeTicket::saveThreshold((int)$_POST['free_ticket_threshold']);
            }
            if ($wantsJson) {
                AgentHttp::emit([
                    'ok' => true,
                    'saved' => true,
                    'free_ticket_threshold' => FreeTicket::threshold(),
                    'cfg' => LikespaConfig::formValues(),
                    'flyer_promo' => SystemFlyerPromo::load(),
                    'legacy_api_key_masked' => LikespaConfig::legacyApiKeyMasked(),
                ]);
                return;
            }
            $message = t('core.common.saved');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
        if ($wantsJson) {
            AgentHttp::error($error, 400);
            return;
        }
    }
}

$cfg = LikespaConfig::formValues();
$flyerPromo = SystemFlyerPromo::load();
$staffDebtsBraceletUsers = [];
if (class_exists(StaffBraceletsRepository::class, false) && StaffBraceletsRepository::tableReady()) {
    $staffDebtsBraceletUsers = StaffBraceletsRepository::listAll();
}

$legacyApiBase = rtrim((string)Config::get('app', 'base_url', ''), '/');
if ($legacyApiBase === '') {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((string)($_SERVER['SERVER_PORT'] ?? '') === '443');
    $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($host !== '') {
        $legacyApiBase = ($https ? 'https' : 'http') . '://' . $host;
    }
}

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'cfg' => $cfg,
        'flyer_promo' => $flyerPromo,
        'free_ticket_threshold' => FreeTicket::threshold(),
        'staff_debts_exclude_user_ids' => LikespaConfig::staffDebtsExcludeUserIds(),
        'staff_debts_bracelet_users' => $staffDebtsBraceletUsers,
        'legacy_api_key_masked' => LikespaConfig::legacyApiKeyMasked(),
        'legacy_api_base' => $legacyApiBase,
    ]);
    return;
}

View::render('settings', [
    'title' => t('likespa.menu.settings'),
    'message' => $message,
    'error' => $error,
    'cfg' => $cfg,
    'flyerPromo' => $flyerPromo,
    'freeTicketThreshold' => FreeTicket::threshold(),
    'statusOptions' => SystemFlyerPromo::statusOptions(),
    'procedureTypeOptions' => SystemFlyerPromo::procedureTypeOptions(),
    'staffDebtsBraceletUsers' => $staffDebtsBraceletUsers,
    'staffDebtsExcludeIds' => array_fill_keys(LikespaConfig::staffDebtsExcludeUserIds(), true),
    'legacyApiKeyPlain' => $legacyApiKeyPlain,
    'legacyApiKeyJustGenerated' => $legacyApiKeyJustGenerated,
    'legacyApiKeyMasked' => LikespaConfig::legacyApiKeyMasked(),
    'legacyApiBase' => $legacyApiBase,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('likespa.menu.settings'), 'current' => true],
    ]),
], 'layout', 'likespa');
