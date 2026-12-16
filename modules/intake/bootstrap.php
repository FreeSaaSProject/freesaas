<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/IntakeSourcesRepository.php';
require_once __DIR__ . '/lib/IntakeRequestsRepository.php';
require_once __DIR__ . '/lib/IntakeProcessor.php';

Assets::register('intake', [
    'js' => ['intake.js'],
]);

ModuleManager::registerRoute('/intake', [
    'module' => 'intake',
    'methods' => ['GET'],
    'permission' => 'intake.view',
    'handler' => static function (): void {
        require base_path('modules/intake/pages/journal.php');
    },
]);

ModuleManager::registerRoute('/intake/sources', [
    'module' => 'intake',
    'methods' => ['GET', 'POST'],
    'permission' => 'intake.admin',
    'handler' => static function (): void {
        require base_path('modules/intake/pages/sources.php');
    },
]);

// Machine endpoint: own per-source secret (X-Intake-Secret or ?secret=); no session, no CSRF.
ModuleManager::registerRoute('/intake/hook/{code}', [
    'module' => 'intake',
    'methods' => ['POST'],
    'public' => true,
    'csrf' => false,
    'handler' => static function (): void {
        require base_path('modules/intake/pages/hook.php');
    },
]);
