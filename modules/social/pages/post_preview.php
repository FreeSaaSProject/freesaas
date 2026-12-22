<?php
declare(strict_types=1);

/**
 * Publication preview (read-only). GET = saved post; POST = unsaved editor state (never persisted).
 * `?channel_id=` / posted `channel_id` previews the same content for another channel.
 */
$id = (int)(Router::param('id') ?? 0);
$wantsJson = AgentHttp::wantsJson();
$unsaved = $_SERVER['REQUEST_METHOD'] === 'POST';

header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('Pragma: no-cache');
header('X-Robots-Tag: noindex, nofollow, noarchive');

$data = [];
if ($unsaved) {
    $data = SocialPostForm::fromRequest($_POST);
} elseif ((int)($_GET['channel_id'] ?? 0) > 0) {
    $data = ['channel_id' => (int)$_GET['channel_id']];
}

$error = '';
$preview = null;
try {
    $preview = SocialPreview::forPost($id, $data);
} catch (InvalidArgumentException $e) {
    if ($e->getMessage() === 'post not found') {
        http_response_code(404);
        echo t('social.err.not_found');

        return;
    }
    $error = $e->getMessage();
} catch (Throwable $e) {
    $error = $e->getMessage();
}

if ($wantsJson) {
    if ($preview === null) {
        AgentHttp::error($error !== '' ? $error : 'preview failed', 400);
    }
    AgentHttp::emit($preview);
}

$row = $id > 0 ? SocialPostsRepository::find($id) : null;
$title = (string)($preview['post']['title'] ?? '') !== '' ? (string)$preview['post']['title'] : t('social.post.title_new');

View::render('post_preview', [
    'title' => t('social.preview.title') . ': ' . $title,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('social.menu.calendar'), 'href' => '/social/calendar'],
        $id > 0 ? ['label' => $title, 'href' => '/social/posts/' . $id] : ['label' => $title],
        ['label' => t('social.preview.title'), 'current' => true],
    ]),
    'post_id' => $id,
    'row' => $row,
    'preview' => $preview,
    'error' => $error,
    'unsaved' => $unsaved,
    'posted' => $unsaved ? $_POST : [],
    'channels' => SocialChannelsRepository::listAll(true),
], 'layout', 'social');
