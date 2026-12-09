<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    if ($action === 'retry') {
        SocialOutboxRepository::retry($id);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'outbox' => SocialOutboxRepository::find($id)]);
        }
        flash('ok', t('social.flash.retried'));
    } elseif ($action === 'mark') {
        SocialOutboxRepository::markManualSent($id, (string)($_POST['external_url'] ?? ''));
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'outbox' => SocialOutboxRepository::find($id)]);
        }
        flash('ok', t('social.flash.marked'));
    }
    redirect('/social/outbox');
}

$items = SocialOutboxRepository::list([], 100);
if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'items' => $items]);
}

View::render('outbox', [
    'title' => t('social.outbox.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('social.menu.outbox'), 'current' => true],
    ]),
    'items' => $items,
], 'layout', 'social');
