<?php
declare(strict_types=1);

require_once base_path('modules/news/lib/LikesRepository.php');

$wantsJson = AgentHttp::wantsJson();

$type = (int)($_GET['type'] ?? 2); // default: заявки
if ($type === 0) {
    if ($wantsJson) {
        AgentHttp::error('type=0 is not a list; use type=1|2|3|4', 400);
        return;
    }
    redirect('/news?type=2');
}
$status = isset($_GET['status']) && $_GET['status'] !== '' ? (int)$_GET['status'] : -1;
$q = trim((string)($_GET['q'] ?? ''));
$pid = (int)($_GET['pid'] ?? 0);
$unread = isset($_GET['unread']) && (string)$_GET['unread'] === '1' && $type >= 1 && $type <= 3;
$unsigned = isset($_GET['unsigned']) && (string)$_GET['unsigned'] === '1' && $type >= 1 && $type <= 3;
$overdue = isset($_GET['overdue']) && (string)$_GET['overdue'] === '1' && $type === 2;
$mine = isset($_GET['mine']) && (string)$_GET['mine'] === '1' && $type === 2;
if ($unread || $unsigned || $overdue) {
    $pid = 0; // flat list across folders (oper ANSTYPE=1 / 2 / overdue)
}

if ($pid > 0) {
    $folderRow = NewsRepository::find($pid);
    if (!$folderRow || !NewsRepository::canView($folderRow, Auth::userId())) {
        if ($wantsJson) {
            AgentHttp::error(t('core.news.err.folder_denied'), 404);
            return;
        }
        http_response_code(404);
        View::render('error', [
            'title' => t('core.common.not_found'),
            'message' => t('core.news.err.folder_denied'),
        ]);
        return;
    }
}

$lq = ListQuery::resolve([
    'list_id' => 'news',
    'allowed' => NewsRepository::listSortMap($type),
    'default' => 'date',
    'default_dir' => 'desc',
    'per_page' => 40,
]);

$explicitSort = isset($_GET['sort']) && (string)$_GET['sort'] !== '';
$order = $explicitSort ? $lq['order_sql'] : '';

$result = NewsRepository::list([
    'type' => $type,
    'status' => $status,
    'q' => $q,
    'pid' => $pid,
    'unread' => $unread,
    'unsigned' => $unsigned,
    'overdue' => $overdue,
    'resp_user_id' => $mine ? (int)Auth::userId() : 0,
    'limit' => ListQuery::sqlLimit($lq),
    'offset' => $lq['offset'],
    'order' => $order,
    'user_id' => Auth::userId(),
]);

$crumbsRaw = $pid > 0 ? NewsRepository::breadcrumbs($pid) : [];
$counts = NewsRepository::countsByType(Auth::userId());

$itemIds = array_map(static function ($n) {
    return (int)$n['ID'];
}, $result['items']);
$likeCounts = LikesRepository::counts('base_news', $itemIds);
$commentCounts = NewsRepository::commentCounts($itemIds);
$viewerCounts = NewsRepository::viewerCounts($itemIds);
$checklistProgress = class_exists('NewsChecklistRepository', false)
    ? NewsChecklistRepository::progressBatch($itemIds)
    : [];
$feedChipsPayload = EventBus::emit('core.news.feed_chips', [
    'ids' => $itemIds,
    'chips' => [],
]);
$feedChips = is_array($feedChipsPayload) && is_array($feedChipsPayload['chips'] ?? null)
    ? $feedChipsPayload['chips']
    : [];

$filters = array_merge([
    'type' => $type,
    'status' => $overdue ? '' : ($status >= 0 ? $status : ''),
    'q' => $q,
    'pid' => $pid > 0 ? $pid : '',
    'unread' => $unread ? 1 : '',
    'unsigned' => $unsigned ? 1 : '',
    'overdue' => $overdue ? 1 : '',
    'mine' => $mine ? 1 : '',
    'per_page' => $lq['per_page'],
], $explicitSort ? ['sort' => $lq['sort'], 'dir' => $lq['dir']] : []);
if (!empty($lq['show_all'])) {
    $filters['page'] = 'all';
}

if ($type >= 1 && $type <= 4) {
    $typeLabel = t('core.news.tab.' . $type);
} elseif ($type === 0) {
    $typeLabel = t('core.news.type_all');
} else {
    $typeLabel = t('core.news.tab.2');
}

// Type crumb keeps status/q but never flat filters (unread/unsigned/overdue).
$typeCrumbQs = array_filter([
    'type' => $type,
    'status' => $overdue ? '' : ($status >= 0 ? $status : ''),
    'q' => $q,
], static function ($v) {
    return $v !== '' && $v !== null;
});
$typeHref = '/news?' . http_build_query($typeCrumbQs);
$flatFilter = $unread || $unsigned || $overdue;
$atTypeRoot = $pid <= 0 && !$flatFilter;

$breadcrumbs = [
    [
        'label' => t('core.menu.news'),
        'href' => '/news',
        'no_up' => true,
    ],
    [
        'label' => $typeLabel,
        'href' => ($pid > 0 || $flatFilter) ? $typeHref : null,
        'current' => $atTypeRoot,
        'no_up' => true,
    ],
];
if ($unread) {
    $breadcrumbs[] = [
        'label' => t('core.news.filter_unread_crumb'),
        'current' => true,
        'plain' => true,
    ];
} elseif ($unsigned) {
    $breadcrumbs[] = [
        'label' => t('core.news.filter_unsigned_crumb'),
        'current' => true,
        'plain' => true,
    ];
} elseif ($overdue) {
    $breadcrumbs[] = [
        'label' => t('core.news.filter_overdue_crumb'),
        'current' => true,
        'plain' => true,
    ];
}
foreach ($crumbsRaw as $c) {
    $cid = (int)$c['ID'];
    $isCurrent = $cid === $pid;
    $crumbQs = array_filter([
        'type' => (int)$c['TYPE'],
        'status' => $status >= 0 ? $status : '',
        'q' => $q,
        'pid' => $cid,
    ], static function ($v) {
        return $v !== '' && $v !== null;
    });
    if ($explicitSort) {
        $crumbQs['sort'] = $lq['sort'];
        $crumbQs['dir'] = $lq['dir'];
    }
    $breadcrumbs[] = [
        'label' => (string)$c['NAME'],
        'href' => $isCurrent ? null : '/news?' . http_build_query($crumbQs),
        'current' => $isCurrent,
    ];
}
$breadcrumbs = Breadcrumbs::withHome($breadcrumbs);

if ($wantsJson) {
    $items = NewsRepository::listForAgent($result['items']);
    foreach ($items as &$it) {
        $nid = (int)$it['id'];
        $it['likes'] = (int)($likeCounts[$nid] ?? 0);
        $it['comments'] = (int)($commentCounts[$nid] ?? 0);
        $it['viewers'] = (int)($viewerCounts[$nid] ?? 0);
        $it['gcal_linked'] = !empty($feedChips[$nid]) ? 1 : 0;
        $cp = $checklistProgress[$nid] ?? null;
        if (is_array($cp) && (int)($cp['total'] ?? 0) > 0) {
            $it['checklist_progress'] = [
                'done' => (int)$cp['done'],
                'total' => (int)$cp['total'],
                'pct' => (int)$cp['pct'],
            ];
        }
    }
    unset($it);
    AgentHttp::emit([
        'ok' => true,
        'total' => $result['total'],
        'items' => $items,
        'folders' => NewsRepository::listForAgent($result['folders']),
        'folder' => $pid > 0 ? NewsRepository::forAgent($folderRow ?? null) : null,
        'filters' => [
            'type' => $type,
            'status' => $overdue ? null : ($status >= 0 ? $status : null),
            'q' => $q,
            'pid' => $pid > 0 ? $pid : null,
            'unread' => $unread ? 1 : 0,
            'unsigned' => $unsigned ? 1 : 0,
            'overdue' => $overdue ? 1 : 0,
        ],
        'counts' => $counts,
        'tabs' => NewsRepository::typeTabs(),
        'statuses' => NewsRepository::statuses(),
        'page' => $lq['page'],
        'per_page' => $lq['per_page'],
        'show_all' => $lq['show_all'],
        'sort' => $explicitSort ? $lq['sort'] : '',
        'dir' => $lq['dir'],
    ]);
}

View::render('news', [
    'title' => t('core.menu.news'),
    'items' => $result['items'],
    'folders' => $result['folders'],
    'total' => $result['total'],
    'type' => $type,
    'status' => $status,
    'q' => $q,
    'pid' => $pid,
    'unread' => $unread,
    'unsigned' => $unsigned,
    'overdue' => $overdue,
    'mine' => $mine,
    'breadcrumbs' => $breadcrumbs,
    'breadcrumbs_aria' => t('core.news.folder_aria'),
    'counts' => $counts,
    'tabs' => NewsRepository::typeTabs(),
    'statuses' => NewsRepository::statuses(),
    'likeCounts' => $likeCounts,
    'commentCounts' => $commentCounts,
    'viewerCounts' => $viewerCounts,
    'checklistProgress' => $checklistProgress,
    'feedChips' => $feedChips,
    'sort' => $explicitSort ? $lq['sort'] : '',
    'dir' => $lq['dir'],
    'page' => $lq['page'],
    'perPage' => $lq['per_page'],
    'showAll' => $lq['show_all'],
    'filters' => $filters,
], 'layout', 'news');
