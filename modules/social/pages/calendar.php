<?php
declare(strict_types=1);

$channelId = (int)($_GET['channel_id'] ?? 0);
$locale = trim((string)($_GET['locale'] ?? ''));
$status = trim((string)($_GET['content_status'] ?? ''));
$driver = trim((string)($_GET['driver'] ?? ''));
$from = strtotime((string)($_GET['from'] ?? date('Y-m-01'))) ?: strtotime(date('Y-m-01'));
$to = strtotime((string)($_GET['to'] ?? date('Y-m-t 23:59:59'))) ?: time();

$list = SocialPostsRepository::list([
    'calendar' => true,
    'channel_id' => $channelId,
    'locale' => $locale,
    'content_status' => $status,
    'driver' => $driver,
    'from_ts' => $from,
    'to_ts' => $to,
], 300, 0);

$byDay = [];
foreach ($list['items'] as $p) {
    $day = date('Y-m-d', (int)$p['publish_at']);
    $byDay[$day][] = $p;
}
ksort($byDay);
$channels = SocialChannelsRepository::listAll(true);

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'items' => $list['items'],
        'total' => $list['total'],
        'by_day' => $byDay,
        'filters' => [
            'channel_id' => $channelId,
            'locale' => $locale,
            'content_status' => $status,
            'driver' => $driver,
            'from' => date('Y-m-d', $from),
            'to' => date('Y-m-d', $to),
        ],
    ]);
}

View::render('calendar', [
    'title' => t('social.calendar.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('social.menu.calendar'), 'current' => true],
    ]),
    'items_by_day' => $byDay,
    'channels' => $channels,
    'filters' => [
        'channel_id' => $channelId,
        'locale' => $locale,
        'content_status' => $status,
        'driver' => $driver,
        'from' => date('Y-m-d', $from),
        'to' => date('Y-m-d', $to),
    ],
], 'layout', 'social');
