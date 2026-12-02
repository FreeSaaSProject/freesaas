<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/AiEmpBotConfig.php';
require_once __DIR__ . '/lib/AiEmpBotText.php';
require_once __DIR__ . '/lib/AiEmpBotCallback.php';
require_once __DIR__ . '/lib/AiEmpBotAccess.php';
require_once __DIR__ . '/lib/AiEmpBotScreens.php';
require_once __DIR__ . '/lib/AiEmpBotPlugin.php';
require_once __DIR__ . '/lib/AiEmpBotPush.php';
require_once __DIR__ . '/lib/AiEmpBotDebugLog.php';
require_once __DIR__ . '/lib/AiEmpBotStatus.php';

ModuleManager::registerRoute('/ai-employees-bot', [
    'module' => 'ai_employees_bot',
    'methods' => ['GET', 'POST'],
    'permission' => 'ai_employees.manage',
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require base_path('modules/ai_employees_bot/pages/status.php');
    },
]);

// Purpose for the bots registry: pin a dedicated bot to it on /bots/settings.
EventBus::on('bots.purposes.collect', static function ($payload) {
    $payload = is_array($payload) ? $payload : [];
    $payload['purposes'] = is_array($payload['purposes'] ?? null) ? $payload['purposes'] : [];
    $payload['purposes'][AiEmpBotConfig::PURPOSE] = [
        'label' => 'ai_employees_bot.purpose',
        'module' => 'ai_employees_bot',
    ];
    return $payload;
});

$registerAiEmpBot = static function (): void {
    AiEmpBotPlugin::register();
};
if (ModuleManager::isEnabled('bots')) {
    $registerAiEmpBot();
}
EventBus::on('bots.ready', static function ($payload) use ($registerAiEmpBot) {
    $registerAiEmpBot();
    return is_array($payload) ? $payload : [];
});

// Pushes to managers.
EventBus::on('ai_employees.approval.requested', [AiEmpBotPush::class, 'onApprovalRequested']);
EventBus::on('ai_employees.help_requested', [AiEmpBotPush::class, 'onHelpRequested']);
EventBus::on('ai_employees.report.added', [AiEmpBotPush::class, 'onReportAdded']);
EventBus::on('ai_employees.status.changed', [AiEmpBotPush::class, 'onStatusChanged']);
EventBus::on('ai_employees.chat.reply', [AiEmpBotPush::class, 'onChatReply']);

// Debounced debug trail into the manager chat (off unless debug_chat=1).
$debugEvents = [
    'ai_employees.task.pushed',
    'ai_employees.chat.reply',
    'ai_employees.qa.replied',
    'ai_employees.help_requested',
    'ai_employees.approval.requested',
    'ai_employees.approval.decided',
    'ai_employees.report.added',
    'ai_employees.status.changed',
    'ai_employees.task.answered',
    'ai_employees.wake',
];
foreach ($debugEvents as $ev) {
    EventBus::on($ev, static function ($payload) use ($ev) {
        return AiEmpBotDebugLog::onEvent($ev, $payload);
    });
}

// Daily digest; the time is read at boot, so a changed time applies from the next request.
Cron::register('ai_employees_bot.digest', [
    'module' => 'ai_employees_bot',
    'label' => 'ai_employees_bot.cron.digest',
    'daily_at' => AiEmpBotConfig::digestAt(),
    'handler' => static function (): array {
        return AiEmpBotPush::digest();
    },
]);

// Flush trailing debug buffers that waited out the 20s window (webhook also flushes on activity).
Cron::register('ai_employees_bot.debug_flush', [
    'module' => 'ai_employees_bot',
    'label' => 'ai_employees_bot.cron.debug_flush',
    'every' => 1,
    'handler' => static function (): array {
        return AiEmpBotDebugLog::flushCron();
    },
]);
