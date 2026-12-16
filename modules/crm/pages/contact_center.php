<?php
declare(strict_types=1);

if (!CrmDesk::contactCenter()) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error(t('crm.cc.err.disabled'), 404);
        return;
    }
    http_response_code(404);
    View::render('error', [
        'title' => t('core.common.not_found'),
        'message' => t('crm.cc.err.disabled'),
    ], 'error', 'core');
    return;
}

$tiles = CrmContactCenter::tiles();

if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'tiles' => $tiles]);
    return;
}

View::render('contact_center', [
    'title' => t('crm.cc.title'),
    'tiles' => $tiles,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('crm.menu.deals'), 'href' => '/crm/deals'],
        ['label' => t('crm.cc.title'), 'current' => true],
    ]),
], 'layout', 'crm');
