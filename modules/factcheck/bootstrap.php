<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/FactCheck.php';

Assets::register('factcheck', ['css' => ['factcheck.css']]);

foreach (['/factcheck' => ['GET', 'POST'], '/factcheck/check' => ['POST']] as $path => $methods) {
    ModuleManager::registerRoute($path, [
        'module' => 'factcheck',
        'methods' => $methods,
        'permission' => 'factcheck.use',
        'handler' => static function () use ($path): void {
            require base_path('modules/factcheck/pages/' . ($path === '/factcheck' ? 'index' : 'check') . '.php');
        },
    ]);
}

EventBus::on('assistant.system.hints', static function ($payload) {
    if (is_array($payload) && isset($payload['op_ids']['factcheck.check'])) {
        $payload['hints'][] = t('factcheck.assistant.hint');
    }

    return $payload;
});
EventBus::on('assistant.block.render', [FactCheck::class, 'onBlock']);
