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
    $data = SocialPostForm::fromRequest($_POST);
    if ($isNew) {
        $id = SocialPostsRepository::create($data);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'id' => $id, 'post' => SocialPostsRepository::find($id)]);
        }
        flash('ok', t('social.flash.created'));
    } else {
        try {
            SocialWorkflow::updatePost($id, $data);
        } catch (SocialScheduleException $e) {
            if ($wantsJson) {
                AgentHttp::error($e->getMessage(), 409, ['code' => $e->reason(), 'outbox_id' => $e->outboxId()]);
            }
            flash('error', $e->getMessage());
            redirect('/social/posts/' . $id . '/edit');
        } catch (InvalidArgumentException $e) {
            if ($wantsJson) {
                AgentHttp::error($e->getMessage(), 400);
            }
            flash('error', $e->getMessage());
            redirect('/social/posts/' . $id . '/edit');
        }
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
