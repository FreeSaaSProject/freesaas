<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$row = SocialMaterialsRepository::find($id);
if ($row === null) {
    http_response_code(404);
    echo t('social.err.not_found');
    return;
}
$posts = SocialPostsRepository::forMaterial($id);
$relations = SocialMaterialRelationsRepository::forMaterial($id);
$series = SocialSeriesRepository::seriesForMaterial($id);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::can('social.edit')) {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'relation_create') {
        $res = SocialMaterialRelationsRepository::create([
            'source_material_id' => (int)($_POST['source_material_id'] ?? $id),
            'target_material_id' => (int)($_POST['target_material_id'] ?? 0),
            'relation_type' => (string)($_POST['relation_type'] ?? 'related'),
            'notes' => (string)($_POST['notes'] ?? ''),
        ]);
        if (AgentHttp::wantsJson()) {
            if (empty($res['ok'])) {
                AgentHttp::error((string)($res['error'] ?? 'failed'), 400);
            }
            AgentHttp::emit(['ok' => true] + $res);
        }
        if (empty($res['ok'])) {
            flash('err', (string)($res['error'] ?? t('social.err.not_found')));
        } else {
            flash('ok', t('social.flash.created'));
        }
        redirect('/social/materials/' . $id);
    }
    if ($action === 'relation_delete') {
        SocialMaterialRelationsRepository::delete((int)($_POST['relation_id'] ?? 0));
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit(['ok' => true]);
        }
        flash('ok', t('social.flash.deleted'));
        redirect('/social/materials/' . $id);
    }
}

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'material' => $row,
        'posts' => $posts,
        'relations' => $relations,
        'series' => $series,
    ]);
}

View::render('material_view', [
    'title' => (string)$row['title'],
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('social.menu.backlog'), 'href' => '/social/backlog'],
        ['label' => (string)$row['title'], 'current' => true],
    ]),
    'row' => $row,
    'posts' => $posts,
    'relations' => $relations,
    'series' => $series,
    'canEdit' => Auth::can('social.edit'),
], 'layout', 'social');
