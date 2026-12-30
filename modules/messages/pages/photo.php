<?php
declare(strict_types=1);

$uid = MessagesOwner::userId();
$id = (int)Router::param('id');
$row = MessagesPhotos::owned($uid, $id);
if ($row === null) {
    http_response_code(404);
    echo e(t('messages.err.not_found'));
    return;
}

$turn = class_exists('AssistantHarness', false) ? AssistantHarness::turn() : null;
if (AgentHttp::wantsJson() || $turn !== null) {
    $image = MessagesPhotos::modelImage($row);
    $sees = $turn !== null && class_exists('LlmConfig', false) && LlmConfig::seesImages($turn['profile']);
    $payload = [
        'ok' => true,
        'id' => $id,
        'name' => (string)$row['NAME'],
        'url' => '/messages/photo/' . $id,
        'note' => t('messages.agent.untrusted'),
    ];
    if ($turn !== null) {
        $payload['model_files'] = ($sees && $image !== '')
            ? [['type' => 'image_url', 'image_url' => ['url' => $image]]]
            : [t('messages.photo.unseen')];
    } elseif ($image !== '') {
        $payload['image'] = $image;
    }
    AgentHttp::emit($payload);
}

$thumb = !empty($_GET['thumb']);
$path = MessagesPhotos::filePath($row, $thumb);
if ($path === '' || !is_file($path)) {
    http_response_code(404);
    echo e(t('messages.err.not_found'));
    return;
}
$mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($path);
if (strpos($mime, 'image/') !== 0) {
    $mime = 'application/octet-stream';
}
header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=120');
header('Content-Length: ' . (string)filesize($path));
readfile($path);
exit;
