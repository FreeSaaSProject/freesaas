<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$id = (int)(Router::param('id') ?? 0);
$post = $id > 0 ? VideoPostsRepository::find($id) : null;
if ($post === null) {
    if ($wantsJson) {
        AgentHttp::error(t('core.common.not_found'), 404);
        return;
    }
    http_response_code(404);
    echo t('core.common.not_found');
    return;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $alertId = (int)($_POST['alert_id'] ?? 0);
    if ($action === 'ack' && $alertId > 0) {
        $res = VideoAlertsRepository::ack($alertId, Auth::userId(), (string)($_POST['outcome'] ?? 'accepted'), 'kiosk');
        if ($wantsJson) {
            AgentHttp::emit($res);
            return;
        }
        flash_set('ok', t('video.ack.flash'));
        redirect('/video/posts/' . $id . '/kiosk');
    }
}

$card = VideoPostsRepository::card($post);
$open = [];
foreach (VideoAlertsRepository::openUnacked(30) as $a) {
    if ((int)($a['POST_ID'] ?? 0) === $id || (int)($a['CAMERA_ID'] ?? 0) > 0) {
        $cam = VideoCamerasRepository::find((int)$a['CAMERA_ID']);
        if ($cam && (int)$cam['POST_ID'] === $id) {
            $open[] = $a;
        }
    }
}

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'post' => $card,
        'open_alerts' => $open,
    ]);
    return;
}

View::render('post_kiosk', [
    'title' => t('video.kiosk.title', ['name' => (string)$post['NAME']]),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('video.menu.posts'), 'href' => '/video/posts'],
        ['label' => (string)$post['NAME'], 'href' => '/video/posts/' . $id],
        ['label' => t('video.kiosk.short'), 'current' => true],
    ]),
    'card' => $card,
    'open' => $open,
    'postId' => $id,
], 'layout', 'video');
