<?php
declare(strict_types=1);

$canAdmin = Auth::can('google_ads.admin');
$json = AgentHttp::wantsJson();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = $json ? AgentHttp::jsonBody() : $_POST;
    if (!$canAdmin) {
        if ($json) {
            AgentHttp::error('forbidden', 403);
        }
        http_response_code(403);
        exit('Forbidden');
    }
    $action = trim((string)($in['action'] ?? ''));
    $accountId = (int)($in['account_id'] ?? 0);
    $reply = static function (array $payload, string $flashKey) use ($json): void {
        $ok = !empty($payload['ok']);
        if ($json) {
            AgentHttp::emit($payload, $ok ? 200 : 400);
        }
        flash_set(
            $ok ? 'ok' : 'error',
            $ok ? t($flashKey) : t('google_ads.flash.error', ['err' => (string)($payload['error'] ?? '')])
        );
        redirect('/google-ads');
    };

    if ($action === 'save_account') {
        $reply(GoogleAdsRepository::saveAccount((int)($in['id'] ?? $accountId), $in), 'google_ads.flash.account_saved');
    }

    if ($action === 'delete_account') {
        $ok = GoogleAdsRepository::deleteAccount($accountId);
        $reply(['ok' => $ok, 'error' => $ok ? '' : 'not_found'], 'google_ads.flash.account_deleted');
    }

    if ($action === 'save_month') {
        $reply(
            GoogleAdsRepository::upsertMonth(
                $accountId,
                (string)($in['year_month'] ?? ''),
                $in['spend'] ?? '',
                $in['clicks'] ?? 0,
                $in['impressions'] ?? 0,
                'manual'
            ),
            'google_ads.flash.month_saved'
        );
    }

    if ($action === 'delete_month') {
        $ok = GoogleAdsRepository::deleteMonth($accountId, (string)($in['year_month'] ?? ''));
        $reply(['ok' => $ok, 'error' => $ok ? '' : 'not_found'], 'google_ads.flash.month_deleted');
    }

    if ($json) {
        AgentHttp::error('unknown_action', 400);
    }
    redirect('/google-ads');
}

$accounts = [];
foreach (GoogleAdsRepository::listAccounts() as $a) {
    $accounts[] = [
        'id' => (int)$a['ID'],
        'customer_id' => (string)$a['CUSTOMER_ID'],
        'name' => (string)$a['NAME'],
        'currency' => (string)$a['CURRENCY'],
        'last_ingest_at' => (int)$a['LAST_INGEST_AT'],
        'enabled' => (int)$a['ENABLED'] === 1,
        'months' => array_map(static function (array $m): array {
            return [
                'year_month' => (string)$m['PERIOD'],
                'spend' => (float)$m['SPEND'],
                'clicks' => (int)$m['CLICKS'],
                'impressions' => (int)$m['IMPRESSIONS'],
                'source' => (string)$m['SOURCE'],
                'synced_at' => (int)$m['SYNCED_AT'],
            ];
        }, GoogleAdsRepository::listMonths((int)$a['ID'])),
    ];
}

if ($json) {
    AgentHttp::emit(['ok' => true, 'ingest' => GoogleAdsConfig::maskedSummary(), 'accounts' => $accounts]);
}

View::render('index', [
    'title' => t('google_ads.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('google_ads.menu.index'), 'current' => true],
    ]),
    'canAdmin' => $canAdmin,
    'canSettings' => Auth::capability('SUPERADMIN_ACCESS'),
    'accounts' => $accounts,
    'ingestUrl' => GoogleAdsConfig::ingestUrl(),
    'secretSet' => GoogleAdsConfig::ingestSecret() !== '',
    'defaultCurrency' => GoogleAdsConfig::defaultCurrency(),
    'schemaReady' => GoogleAdsRepository::ready(),
], 'layout', 'google_ads');
