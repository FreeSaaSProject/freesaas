<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/SmsProviders.php';
require_once __DIR__ . '/lib/SmsConfig.php';
require_once __DIR__ . '/lib/SmsSendsRepository.php';
require_once __DIR__ . '/lib/SmsSend.php';
require_once __DIR__ . '/lib/SmsDrain.php';
require_once __DIR__ . '/lib/SmsAgentOps.php';

SmsAgentOps::register();

ModuleManager::registerMenuGroup('sms.menu.group', 1125, '/sms/sends', '📱');

$pages = [
    '/sms' => ['permission' => 'sms.manage', 'capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET'], 'file' => 'home.php'],
    '/sms/sends' => ['permission' => 'sms.journal', 'methods' => ['GET'], 'file' => 'sends.php'],
    '/sms/settings' => ['permission' => 'sms.manage', 'capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'settings.php'],
];
foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'sms',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/sms/pages/' . $file);
        },
    ];
    if (!empty($def['capability'])) {
        $route['capability'] = $def['capability'];
    }
    ModuleManager::registerRoute($path, $route);
}

Cron::register('sms.drain', [
    'module' => 'sms',
    'label' => 'sms.cron.drain',
    'every' => 5,
    'handler' => static function (): array {
        $s = SmsDrain::run(20);
        return ['ok' => true, 'processed' => (int)$s['processed'], 'message' => 'sent=' . (int)$s['sent']] + $s;
    },
]);
