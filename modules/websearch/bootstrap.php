<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/WebSearch.php';

EdgeHosts::registerService(WebSearch::SERVICE, [
    'module' => 'websearch',
    'label' => 'websearch.edge.service',
    'max_inflight' => 4,
]);

foreach (['search' => ['POST'], 'open' => ['POST']] as $page => $methods) {
    ModuleManager::registerRoute('/websearch/' . $page, [
        'module' => 'websearch',
        'methods' => $methods,
        'permission' => 'websearch.use',
        'handler' => static function () use ($page): void {
            require base_path('modules/websearch/pages/' . $page . '.php');
        },
    ]);
}
ModuleManager::registerRoute('/websearch/settings', [
    'module' => 'websearch',
    'methods' => ['GET', 'POST'],
    'permission' => 'websearch.use',
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require base_path('modules/websearch/pages/settings.php');
    },
]);

EventBus::on('assistant.system.hints', static function ($payload) {
    if (is_array($payload) && isset($payload['op_ids']['websearch.search'])) {
        $payload['hints'][] = t('websearch.assistant.hint');
    }

    return $payload;
});

Cron::register('websearch.purge', [
    'module' => 'websearch',
    'label' => 'websearch.cron.purge',
    'daily_at' => '04:40',
    'handler' => static fn (): array => ['ok' => true, 'message' => 'deleted ' . WebSearch::purge()],
]);
