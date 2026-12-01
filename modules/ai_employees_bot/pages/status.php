<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (class_exists('Csrf', false) && !$wantsJson && !Csrf::verify()) {
        Csrf::deny('csrf');
        return;
    }
    try {
        $in = $_POST;
        if (!$wantsJson) {
            // HTML form: an unchecked checkbox is simply absent, so every flag is written explicitly.
            foreach (['push_approval', 'push_help', 'push_report', 'push_status', 'digest_enabled', 'debug_chat'] as $k) {
                $in[$k] = isset($_POST[$k]) && (string)$_POST[$k] !== '0' ? '1' : '0';
            }
        }
        AiEmpBotConfig::save($in);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'saved' => true, 'cfg' => AiEmpBotConfig::all()]);
            return;
        }
        flash_set('ok', t('ai_employees_bot.settings.saved'));
        redirect('/ai-employees-bot');
    } catch (Throwable $e) {
        AgentHttp::rethrowIfCapture($e);
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 400);
            return;
        }
        flash_set('error', $e->getMessage());
        redirect('/ai-employees-bot');
    }
}

$status = AiEmpBotStatus::collect();
if ($wantsJson) {
    AgentHttp::emit(['ok' => true] + $status);
    return;
}

View::render('status', [
    'title' => t('ai_employees_bot.status.title'),
    'status' => $status,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('ai_employees.menu.list'), 'href' => '/ai-employees'],
        ['label' => t('ai_employees_bot.menu.status'), 'current' => true],
    ]),
], 'layout', 'ai_employees_bot');
