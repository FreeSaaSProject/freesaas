<?php
declare(strict_types=1);

$cols = ['draft', 'in_review', 'approved', 'scheduled', 'rejected'];
$board = [];
foreach ($cols as $st) {
    $board[$st] = SocialPostsRepository::list(['content_status' => $st], 50, 0)['items'];
}

if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'board' => $board, 'cols' => $cols]);
}

View::render('board', [
    'title' => t('social.board.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('social.menu.board'), 'current' => true],
    ]),
    'board' => $board,
    'cols' => $cols,
], 'layout', 'social');
