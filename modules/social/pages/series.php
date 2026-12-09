<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$items = SocialSeriesRepository::listAll(false);

if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'items' => $items]);
}

View::render('series', [
    'title' => t('social.series.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('social.menu.series'), 'current' => true],
    ]),
    'items' => $items,
    'canEdit' => Auth::can('social.edit'),
], 'layout', 'social');
