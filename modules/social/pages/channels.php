<?php
declare(strict_types=1);

$items = array_map(
    static fn (array $ch) => SocialChannelsRepository::publicDto($ch),
    SocialChannelsRepository::listAll()
);
if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'items' => $items]);
}

View::render('channels', [
    'title' => t('social.channels.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('social.menu.channels'), 'current' => true],
    ]),
    'items' => $items,
], 'layout', 'social');
