<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'upload' && Auth::can('social.edit')) {
        try {
            $uploaded = SocialAssetStore::upload($_FILES['file'] ?? [], (string)($_POST['title'] ?? ''));
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true, 'asset' => $uploaded]);
            }
            flash('ok', t('social.flash.uploaded'));
        } catch (Throwable $e) {
            if ($wantsJson) {
                AgentHttp::error($e->getMessage(), 400);
            }
            flash('error', $e->getMessage());
        }
    } elseif ($action === 'delete' && Auth::can('social.edit')) {
        SocialAssetStore::delete((int)($_POST['id'] ?? 0));
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true]);
        }
        flash('ok', t('social.flash.deleted'));
    }
    redirect('/social/assets');
}

$items = SocialAssetStore::listAll(200);
if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'items' => $items]);
}

View::render('assets', [
    'title' => t('social.assets.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('social.menu.assets'), 'current' => true],
    ]),
    'items' => $items,
], 'layout', 'social');
