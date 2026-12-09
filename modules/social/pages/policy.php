<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    SocialPolicyRepository::save($_POST);
    if ($wantsJson) {
        AgentHttp::emit(['ok' => true, 'policy' => SocialPolicyRepository::effective()]);
    }
    flash('ok', t('social.flash.saved'));
    redirect('/social/policy');
}

$row = SocialPolicyRepository::get();
if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'policy' => SocialPolicyRepository::effective()]);
}

View::render('policy', [
    'title' => t('social.policy.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('social.menu.policy'), 'current' => true],
    ]),
    'row' => $row,
], 'layout', 'social');
