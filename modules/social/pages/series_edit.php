<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$isNew = $id < 1;
$row = $isNew ? null : SocialSeriesRepository::find($id);
if (!$isNew && $row === null) {
    http_response_code(404);
    echo t('social.err.not_found');
    return;
}

$wantsJson = AgentHttp::wantsJson();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $materialIds = preg_split('/[\s,;]+/', (string)($_POST['material_ids'] ?? '')) ?: [];
    $data = [
        'title' => (string)($_POST['title'] ?? ''),
        'description' => (string)($_POST['description'] ?? ''),
        'audience' => (string)($_POST['audience'] ?? ''),
        'enabled' => !empty($_POST['enabled']),
        'num' => (int)($_POST['num'] ?? 0),
        'material_ids' => array_values(array_filter(array_map('intval', $materialIds))),
    ];
    if ($isNew) {
        $id = SocialSeriesRepository::create($data);
        if ($wantsJson) {
            AgentHttp::emit([
                'ok' => true,
                'id' => $id,
                'series' => SocialSeriesRepository::find($id),
                'materials' => SocialSeriesRepository::materials($id),
            ]);
        }
        flash('ok', t('social.flash.created'));
    } else {
        if (!empty($_POST['action']) && $_POST['action'] === 'delete') {
            SocialSeriesRepository::delete($id);
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true, 'deleted' => true, 'id' => $id]);
            }
            flash('ok', t('social.flash.deleted'));
            redirect('/social/series');
        }
        SocialSeriesRepository::update($id, $data);
        if ($wantsJson) {
            AgentHttp::emit([
                'ok' => true,
                'series' => SocialSeriesRepository::find($id),
                'materials' => SocialSeriesRepository::materials($id),
            ]);
        }
        flash('ok', t('social.flash.saved'));
    }
    redirect('/social/series/' . $id . '/edit');
}

$materials = $isNew ? [] : SocialSeriesRepository::materials($id);
if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'is_new' => $isNew,
        'series' => $row,
        'materials' => $materials,
    ]);
}

View::render('series_edit', [
    'title' => $isNew ? t('social.series.title_new') : t('social.series.title_edit'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('social.menu.series'), 'href' => '/social/series'],
        ['label' => $isNew ? t('social.series.title_new') : (string)($row['title'] ?? ''), 'current' => true],
    ]),
    'row' => $row,
    'is_new' => $isNew,
    'materials' => $materials,
], 'layout', 'social');
