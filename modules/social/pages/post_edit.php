<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$isNew = $id < 1;
$row = $isNew ? null : SocialPostsRepository::find($id);
if (!$isNew && $row === null) {
    http_response_code(404);
    echo t('social.err.not_found');
    return;
}

$wantsJson = AgentHttp::wantsJson();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $publishAtRaw = trim((string)($_POST['publish_at'] ?? ''));
    $publishAt = 0;
    if ($publishAtRaw !== '') {
        $publishAt = ctype_digit($publishAtRaw) ? (int)$publishAtRaw : (int)strtotime($publishAtRaw);
    }
    $hashtags = array_map('intval', (array)($_POST['hashtag_ids'] ?? []));
    $media = [];
    $assetIds = array_filter(array_map('intval', explode(',', (string)($_POST['asset_ids'] ?? ''))));
    $mediaIds = array_filter(array_map('intval', explode(',', (string)($_POST['media_attachment_ids'] ?? ''))));
    $sort = 0;
    foreach ($mediaIds as $mid) {
        $media[] = ['media_attachment_id' => $mid, 'asset_id' => 0, 'sort' => $sort++];
    }
    foreach ($assetIds as $aid) {
        $media[] = ['media_attachment_id' => 0, 'asset_id' => $aid, 'sort' => $sort++];
    }
    $data = [
        'material_id' => (int)($_POST['material_id'] ?? 0),
        'channel_id' => (int)($_POST['channel_id'] ?? 0),
        'locale' => (string)($_POST['locale'] ?? ''),
        'format' => (string)($_POST['format'] ?? 'text'),
        'title' => (string)($_POST['title'] ?? ''),
        'author_name' => (string)($_POST['author_name'] ?? ''),
        'body' => (string)($_POST['body'] ?? ''),
        'html_body' => (string)($_POST['html_body'] ?? ''),
        'seo_title' => (string)($_POST['seo_title'] ?? ''),
        'seo_description' => (string)($_POST['seo_description'] ?? ''),
        'slug' => (string)($_POST['slug'] ?? ''),
        'content_status' => (string)($_POST['content_status'] ?? 'draft'),
        'publish_at' => $publishAt,
        'timezone' => (string)($_POST['timezone'] ?? 'UTC'),
        'utm_source' => (string)($_POST['utm_source'] ?? ''),
        'utm_medium' => (string)($_POST['utm_medium'] ?? ''),
        'utm_campaign' => (string)($_POST['utm_campaign'] ?? ''),
        'hashtag_ids' => $hashtags,
        'media' => $media,
    ];
    if ($isNew) {
        $id = SocialPostsRepository::create($data);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'id' => $id, 'post' => SocialPostsRepository::find($id)]);
        }
        flash('ok', t('social.flash.created'));
    } else {
        SocialPostsRepository::update($id, $data);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'post' => SocialPostsRepository::find($id)]);
        }
        flash('ok', t('social.flash.saved'));
    }
    redirect('/social/posts/' . $id);
}

$prefillMaterial = (int)($_GET['material_id'] ?? ($row['material_id'] ?? 0));
$materials = SocialMaterialsRepository::list([], 200, 0)['items'];
$channels = SocialChannelsRepository::listAll(true);
$hashtags = SocialHashtagsRepository::listAll();
$assets = SocialAssetStore::listAll(100);

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'is_new' => $isNew,
        'post' => $row,
        'materials' => $materials,
        'channels' => array_map(static fn ($c) => SocialChannelsRepository::publicDto($c), $channels),
        'hashtags' => $hashtags,
        'assets' => $assets,
    ]);
}

View::render('post_edit', [
    'title' => $isNew ? t('social.post.title_new') : t('social.post.title_edit'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('social.menu.calendar'), 'href' => '/social/calendar'],
        ['label' => $isNew ? t('social.post.title_new') : (string)($row['title'] ?? ''), 'current' => true],
    ]),
    'row' => $row,
    'is_new' => $isNew,
    'prefill_material' => $prefillMaterial,
    'materials' => $materials,
    'channels' => $channels,
    'hashtags' => $hashtags,
    'assets' => $assets,
], 'layout', 'social');
