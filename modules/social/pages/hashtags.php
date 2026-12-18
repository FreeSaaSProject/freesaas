<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'create') {
        $id = SocialHashtagsRepository::create([
            'name' => (string)($_POST['name'] ?? ''),
            'slug' => (string)($_POST['slug'] ?? ''),
            'notes' => (string)($_POST['notes'] ?? ''),
            'name_ru' => (string)($_POST['name_ru'] ?? ''),
            'name_en' => (string)($_POST['name_en'] ?? ''),
        ]);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'id' => $id, 'hashtag' => SocialHashtagsRepository::find($id)]);
        }
        flash('ok', t('social.flash.created'));
    } elseif ($action === 'update') {
        $id = (int)($_POST['id'] ?? 0);
        SocialHashtagsRepository::update($id, [
            'name' => (string)($_POST['name'] ?? ''),
            'slug' => (string)($_POST['slug'] ?? ''),
            'notes' => (string)($_POST['notes'] ?? ''),
            'name_ru' => (string)($_POST['name_ru'] ?? ''),
            'name_en' => (string)($_POST['name_en'] ?? ''),
        ]);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'id' => $id, 'hashtag' => SocialHashtagsRepository::find($id)]);
        }
        flash('ok', t('social.flash.saved'));
    } elseif ($action === 'delete') {
        SocialHashtagsRepository::delete((int)($_POST['id'] ?? 0));
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true]);
        }
        flash('ok', t('social.flash.deleted'));
    }
    redirect('/social/hashtags');
}

$items = SocialHashtagsRepository::listAll();
if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'items' => $items]);
}

View::render('hashtags', [
    'title' => t('social.hashtags.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('social.menu.hashtags'), 'current' => true],
    ]),
    'items' => $items,
], 'layout', 'social');
