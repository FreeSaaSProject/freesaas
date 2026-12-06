<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$q = trim((string)($_GET['q'] ?? ''));
$lq = ListQuery::resolve([
    'list_id' => 'ledger_types',
    'allowed' => AccountMoveTypesRepository::listSortMap(),
    'default' => 'tree',
    'default_dir' => 'asc',
    'per_page' => 100,
]);
$filters = array_merge(['q' => $q], $lq['query']);
if (!empty($lq['show_all'])) {
    $filters['page'] = 'all';
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    && Auth::can('ledger.types')
    && (string)($_POST['action'] ?? '') === 'toggle_enabled'
) {
    $tid = (int)($_POST['id'] ?? 0);
    $enabled = !empty($_POST['enabled']);
    if ($tid > 0) {
        if (!$enabled) {
            $counts = AccountMoveTypesRepository::moveCountsByTypeIds([$tid]);
            if ((int)($counts[$tid] ?? 0) > 0) {
                if ($wantsJson) {
                    AgentHttp::error(t('ledger.types.err.disable_has_moves'), 409);
                    return;
                }
                flash_set('warn', t('ledger.types.err.disable_has_moves'));
                redirect(ListQuery::url('/account-move-types', $filters, []));
            }
        }
        AccountMoveTypesRepository::setEnabled($tid, $enabled);
        if ($wantsJson) {
            AgentHttp::emit([
                'ok' => true,
                'action' => 'toggle_enabled',
                'id' => $tid,
                'enabled' => $enabled ? 1 : 0,
            ]);
            return;
        }
        flash_set('ok', $enabled ? t('ledger.types.enabled_on') : t('ledger.types.enabled_off'));
        redirect(ListQuery::url('/account-move-types', $filters, []));
    }
}

BulkActions::tryHandle('ledger_types', '/account-move-types', $filters);
$result = AccountMoveTypesRepository::list([
    'q' => $q,
    'limit' => ListQuery::sqlLimit($lq),
    'offset' => $lq['offset'],
    'order' => $lq['order_sql'],
]);
$names = AccountMoveTypesRepository::names();
$accounts = LedgerAccountsRepository::names();
if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'total' => $result['total'],
        'items' => $result['items'],
        'filters' => ['q' => $q],
    ]);
    return;
}
$flash = flash_take();
$bulkFlash = BulkActions::consumeFlash();
$flashOk = '';
$flashWarn = '';
if ($flash) {
    if (($flash['type'] ?? '') === 'ok') {
        $flashOk = (string)$flash['message'];
    } else {
        $flashWarn = (string)$flash['message'];
    }
}
View::render('types_list', [
    'title' => t('ledger.menu.move_types'),
    'breadcrumbs' => Breadcrumbs::withHome([['label' => t('ledger.menu.move_types'), 'current' => true]]),
    'items' => $result['items'],
    'total' => $result['total'],
    'q' => $q,
    'names' => $names,
    'accounts' => $accounts,
    'canEdit' => Auth::can('ledger.types'),
    'sort' => $lq['sort'],
    'dir' => $lq['dir'],
    'page' => $lq['page'],
    'perPage' => $lq['per_page'],
    'showAll' => $lq['show_all'],
    'filters' => $filters,
    'bulkFlash' => $bulkFlash,
    'flashOk' => $flashOk,
    'flashWarn' => $flashWarn,
], 'layout', 'ledger');
