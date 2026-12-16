<?php
declare(strict_types=1);

$canAdmin = Auth::can('yandex_direct.admin');
$json = AgentHttp::wantsJson();

/** Account JSON/HTML view: never expose the token. */
$publicAccount = static function (array $a): array {
    return [
        'id' => (int)$a['ID'],
        'login' => (string)$a['LOGIN'],
        'name' => (string)$a['NAME'],
        'currency' => (string)$a['CURRENCY'],
        'token_set' => YandexDirectRepository::tokenFor($a) !== '',
        'last_sync_at' => (int)$a['LAST_SYNC_AT'],
        'last_sync_msg' => (string)$a['LAST_SYNC_MSG'],
        'enabled' => (int)$a['ENABLED'] === 1,
    ];
};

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
        $msg = $ok ? t($flashKey) : t('yandex_direct.flash.error', ['err' => (string)($payload['error'] ?? $payload['message'] ?? '')]);
        flash_set($ok ? 'ok' : 'error', $msg);
        redirect('/yandex-direct');
    };

    if ($action === 'save_account') {
        $r = YandexDirectRepository::saveAccount((int)($in['id'] ?? $accountId), $in);
        $reply($r, 'yandex_direct.flash.account_saved');
    }

    if ($action === 'delete_account') {
        $ok = YandexDirectRepository::deleteAccount($accountId);
        $reply(['ok' => $ok, 'error' => $ok ? '' : 'not_found'], 'yandex_direct.flash.account_deleted');
    }

    if ($action === 'sync') {
        $res = YandexDirectSync::syncAll($accountId > 0 ? $accountId : null);
        $reply(
            ['ok' => $res['ok'] && ($res['synced'] + $res['failed']) > 0] + $res + ['error' => $res['message']],
            'yandex_direct.flash.synced'
        );
    }

    if ($action === 'save_month') {
        $r = YandexDirectRepository::upsertMonth(
            $accountId,
            (string)($in['year_month'] ?? ''),
            $in['spend'] ?? 0,
            $in['clicks'] ?? 0,
            $in['impressions'] ?? 0,
            'manual'
        );
        $reply($r, 'yandex_direct.flash.month_saved');
    }

    if ($action === 'import_csv') {
        $text = (string)($in['csv'] ?? '');
        if (!$json && isset($_FILES['csv_file']) && is_uploaded_file((string)($_FILES['csv_file']['tmp_name'] ?? ''))) {
            $text .= "\n" . (string)file_get_contents((string)$_FILES['csv_file']['tmp_name']);
        }
        if (YandexDirectRepository::getAccount($accountId) === null) {
            $reply(['ok' => false, 'error' => 'account_not_found'], 'yandex_direct.flash.csv_imported');
        }
        $r = YandexDirectRepository::importCsv($accountId, $text);
        $reply(
            ['ok' => $r['imported'] > 0, 'error' => $r['imported'] > 0 ? '' : 'nothing_imported'] + $r,
            'yandex_direct.flash.csv_imported'
        );
    }

    if ($action === 'delete_month') {
        $ok = YandexDirectRepository::deleteMonth($accountId, (string)($in['year_month'] ?? ''));
        $reply(['ok' => $ok, 'error' => $ok ? '' : 'not_found'], 'yandex_direct.flash.month_deleted');
    }

    if ($json) {
        AgentHttp::error('unknown_action', 400);
    }
    redirect('/yandex-direct');
}

$accounts = [];
foreach (YandexDirectRepository::listAccounts() as $a) {
    $row = $publicAccount($a);
    $row['months'] = array_map(static function (array $m): array {
        return [
            'year_month' => (string)$m['PERIOD'],
            'spend' => (float)$m['SPEND'],
            'clicks' => (int)$m['CLICKS'],
            'impressions' => (int)$m['IMPRESSIONS'],
            'source' => (string)$m['SOURCE'],
            'synced_at' => (int)$m['SYNCED_AT'],
        ];
    }, YandexDirectRepository::listMonths((int)$a['ID']));
    $accounts[] = $row;
}

if ($json) {
    AgentHttp::emit(['ok' => true, 'accounts' => $accounts, 'sandbox' => YandexDirectConfig::sandbox()]);
}

View::render('index', [
    'title' => t('yandex_direct.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('yandex_direct.menu.index'), 'current' => true],
    ]),
    'canAdmin' => $canAdmin,
    'accounts' => $accounts,
    'schemaReady' => YandexDirectRepository::ready(),
], 'layout', 'yandex_direct');
