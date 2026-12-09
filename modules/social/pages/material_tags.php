<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$path = '/social/material-tags';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::can('social.edit')) {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'create') {
            $id = SocialMaterialTagsRepository::create([
                'name' => (string)($_POST['name'] ?? ''),
                'slug' => (string)($_POST['slug'] ?? ''),
                'tag_type' => (string)($_POST['tag_type'] ?? 'other'),
                'notes' => (string)($_POST['notes'] ?? ''),
            ]);
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true, 'id' => $id, 'tag' => SocialMaterialTagsRepository::find($id)]);
            }
            flash('ok', t('social.flash.created'));
        } elseif ($action === 'update') {
            SocialMaterialTagsRepository::update((int)($_POST['id'] ?? 0), [
                'name' => (string)($_POST['name'] ?? ''),
                'slug' => (string)($_POST['slug'] ?? ''),
                'tag_type' => (string)($_POST['tag_type'] ?? 'other'),
                'notes' => (string)($_POST['notes'] ?? ''),
            ]);
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true]);
            }
            flash('ok', t('social.flash.saved'));
        } elseif ($action === 'delete') {
            SocialMaterialTagsRepository::delete((int)($_POST['id'] ?? 0));
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true]);
            }
            flash('ok', t('social.flash.deleted'));
        } elseif ($action === 'merge') {
            $res = SocialMaterialTagsRepository::merge(
                (int)($_POST['source_id'] ?? 0),
                (int)($_POST['target_id'] ?? 0)
            );
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true] + $res);
            }
            flash('ok', t('social.flash.saved'));
        }
    } catch (Throwable $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 400);
        }
        flash('err', $e->getMessage());
    }
    redirect($path);
}

$items = SocialMaterialTagsRepository::listAll([
    'tag_type' => (string)($_GET['tag_type'] ?? ''),
    'q' => (string)($_GET['q'] ?? ''),
]);
if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'items' => $items, 'types' => SocialMaterialTagsRepository::TYPES]);
}

View::render('material_tags', [
    'title' => t('social.material_tags.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('social.menu.material_tags'), 'current' => true],
    ]),
    'items' => $items,
    'canEdit' => Auth::can('social.edit'),
    'tag_type' => (string)($_GET['tag_type'] ?? ''),
    'q' => (string)($_GET['q'] ?? ''),
], 'layout', 'social');
