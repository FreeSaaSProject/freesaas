<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if (!TerminalsConfig::analyticsEnabled()) {
    if ($wantsJson) {
        AgentHttp::error(t('terminals.err.disabled'), 404);
        return;
    }
    http_response_code(404);
    View::render('error', ['title' => t('core.common.not_found'), 'message' => t('terminals.err.disabled')]);
    return;
}

$day = trim((string)($_GET['day'] ?? ''));
$from = trim((string)($_GET['from'] ?? ''));
$to = trim((string)($_GET['to'] ?? ''));
$mark = trim((string)($_GET['mark'] ?? ''));
$q = trim((string)($_GET['q'] ?? ''));
if (!in_array($mark, ['', 'unclassified', 'classified'], true)) {
    $mark = '';
}
// Default to today only when not searching by name (search spans all history).
if ($day === '' && $from === '' && $to === '' && $q === '') {
    $day = date('Y-m-d');
}

$lq = ListQuery::resolve([
    'list_id' => 'terminals_fullstats',
    'allowed' => FullstatsRepository::listSortMap(),
    'default' => 'dtstart',
    'default_dir' => 'desc',
    'per_page' => 50,
]);
$filters = array_merge([
    'day' => $day,
    'from' => $from,
    'to' => $to,
    'mark' => $mark,
    'q' => $q,
], $lq['query']);
if (!empty($lq['show_all'])) {
    $filters['page'] = 'all';
}

$result = FullstatsRepository::list([
    'day' => $day,
    'from' => $from,
    'to' => $to,
    'mark' => $mark,
    'q' => $q,
    'limit' => ListQuery::sqlLimit($lq),
    'offset' => $lq['offset'],
    'order' => $lq['order_sql'],
]);

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'total' => $result['total'],
        'items' => $result['items'],
        'filters' => ['day' => $day, 'from' => $from, 'to' => $to, 'mark' => $mark, 'q' => $q],
    ]);
    return;
}

$loadFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) ? $day : date('Y-m-d');
$loadTo = $loadFrom;
$canEdit = Auth::can('terminals.edit');
$oasisBackfillRemaining = $canEdit
    ? FullstatsRepository::oasisBackfillRemaining()
    : 0;
$normalizeNeeded = $canEdit
    && class_exists('FullstatsNormalize', false)
    && Database::tableExists('base_fullstats')
    && (
        !FullstatsNormalize::isNormalized()
        || FullstatsNormalize::junkRemaining() > 0
    );
$normalizeBackfill = ($normalizeNeeded && FullstatsNormalize::visitColumnsReady())
    ? FullstatsNormalize::backfillRemaining()
    : 0;
$normalizeJunk = $normalizeNeeded ? FullstatsNormalize::junkRemaining() : 0;

View::render('fullstats_list', [
    'title' => t('terminals.menu.fullstats'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('terminals.menu.fullstats'), 'current' => true],
    ]),
    'items' => $result['items'],
    'total' => $result['total'],
    'day' => $day,
    'from' => $from,
    'to' => $to,
    'mark' => $mark,
    'q' => $q,
    'canEdit' => $canEdit,
    'canSync' => Auth::can('terminals.sync'),
    'loadFrom' => $loadFrom,
    'loadTo' => $loadTo,
    'syncEnabled' => TerminalsConfig::syncEnabled(),
    'onecLive' => TerminalsConfig::onecLive(),
    'oasisBackfillRemaining' => $oasisBackfillRemaining,
    'normalizeNeeded' => $normalizeNeeded,
    'normalizeBackfill' => $normalizeBackfill,
    'normalizeJunk' => $normalizeJunk,
    'sort' => $lq['sort'],
    'dir' => $lq['dir'],
    'page' => $lq['page'],
    'perPage' => $lq['per_page'],
    'showAll' => $lq['show_all'],
    'filters' => $filters,
], 'layout', 'terminals');
