<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    if ($action === 'retry') {
        SocialOutboxRepository::retry($id);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'outbox' => SocialOutboxRepository::find($id)]);
        }
        flash('ok', t('social.flash.retried'));
    } elseif ($action === 'mark') {
        SocialOutboxRepository::markManualSent($id, (string)($_POST['external_url'] ?? ''));
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'outbox' => SocialOutboxRepository::find($id)]);
        }
        flash('ok', t('social.flash.marked'));
    }
    $ret = '/social/outbox';
    $qs = [];
    if (!empty($_POST['show_sent'])) {
        $qs['show_sent'] = '1';
    }
    if ((int)($_POST['channel_id'] ?? 0) > 0) {
        $qs['channel_id'] = (string)(int)$_POST['channel_id'];
    }
    if ($qs !== []) {
        $ret .= '?' . http_build_query($qs);
    }
    redirect($ret);
}

$showSent = !empty($_GET['show_sent']);
$channelId = (int)($_GET['channel_id'] ?? 0);
$statusFilter = trim((string)($_GET['delivery_status'] ?? ''));
$filters = [];
if ($channelId > 0) {
    $filters['channel_id'] = $channelId;
}
if ($statusFilter !== '' && in_array($statusFilter, SocialOutboxRepository::STATUSES, true)) {
    $filters['delivery_status'] = $statusFilter;
} elseif (!$showSent) {
    $filters['exclude_sent'] = true;
}

$items = SocialOutboxRepository::listEnriched($filters, 100);
$channels = SocialChannelsRepository::listAll();

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'items' => $items,
        'filters' => [
            'show_sent' => $showSent,
            'channel_id' => $channelId,
            'delivery_status' => $statusFilter,
        ],
    ]);
}

View::render('outbox', [
    'title' => t('social.outbox.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('social.menu.outbox'), 'current' => true],
    ]),
    'items' => $items,
    'channels' => $channels,
    'show_sent' => $showSent,
    'channel_id' => $channelId,
    'delivery_status' => $statusFilter,
], 'layout', 'social');
