<?php
declare(strict_types=1);
$st = SmsAgentOps::status();
if (AgentHttp::wantsJson()) {
    AgentHttp::emit($st);
}
View::render('home', [
    'title' => t('sms.home.title'),
    'status' => $st,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('sms.menu.home'), 'current' => true],
    ]),
], 'layout', 'sms');
