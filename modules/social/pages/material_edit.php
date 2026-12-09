<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$isNew = $id < 1;
$row = $isNew ? null : SocialMaterialsRepository::find($id);
if (!$isNew && $row === null) {
    http_response_code(404);
    echo t('social.err.not_found');
    return;
}

$wantsJson = AgentHttp::wantsJson();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = [
        'title' => (string)($_POST['title'] ?? ''),
        'description' => (string)($_POST['description'] ?? ''),
        'summary' => (string)($_POST['summary'] ?? ''),
        'source_text' => (string)($_POST['source_text'] ?? ''),
        'sources' => (string)($_POST['sources'] ?? ''),
        'editorial_notes' => (string)($_POST['editorial_notes'] ?? ''),
        'editorial_status' => (string)($_POST['editorial_status'] ?? 'unreviewed'),
        'editorial_reason' => (string)($_POST['editorial_reason'] ?? ''),
        'author_name' => (string)($_POST['author_name'] ?? ''),
        'status' => (string)($_POST['status'] ?? 'idea'),
        'priority' => (int)($_POST['priority'] ?? 0),
        'editorial_score' => (int)($_POST['editorial_score'] ?? 0),
        'fact_status' => (string)($_POST['fact_status'] ?? ''),
        'experience_at' => (string)($_POST['experience_at'] ?? ''),
        'last_verified_at' => (string)($_POST['last_verified_at'] ?? ''),
        'material_kind' => (string)($_POST['material_kind'] ?? 'source'),
        'tags' => (string)($_POST['tags'] ?? ''),
        'tags_mode' => 'replace',
        'source_agent' => (string)($_POST['source_agent'] ?? ''),
        'source_session_ref' => (string)($_POST['source_session_ref'] ?? ''),
        'source_repository' => (string)($_POST['source_repository'] ?? ''),
        'source_commit' => (string)($_POST['source_commit'] ?? ''),
        'source_module' => (string)($_POST['source_module'] ?? ''),
    ];
    if ($isNew) {
        $id = SocialMaterialsRepository::create($data);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'id' => $id, 'material' => SocialMaterialsRepository::find($id)]);
        }
        flash('ok', t('social.flash.created'));
    } else {
        SocialMaterialsRepository::update($id, $data);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'material' => SocialMaterialsRepository::find($id)]);
        }
        flash('ok', t('social.flash.saved'));
    }
    redirect('/social/materials/' . $id);
}

if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'is_new' => $isNew, 'material' => $row]);
}

View::render('material_edit', [
    'title' => $isNew ? t('social.material.title_new') : t('social.material.title_edit'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('social.menu.backlog'), 'href' => '/social/backlog'],
        ['label' => $isNew ? t('social.material.title_new') : (string)($row['title'] ?? ''), 'current' => true],
    ]),
    'row' => $row,
    'is_new' => $isNew,
], 'layout', 'social');
