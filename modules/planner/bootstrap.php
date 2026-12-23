<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/PlannerConfig.php';
require_once __DIR__ . '/lib/PlannerStore.php';
require_once __DIR__ . '/lib/PlannerFormulas.php';
require_once __DIR__ . '/lib/PlannerModel.php';
require_once __DIR__ . '/lib/PlannerBaseline.php';
require_once __DIR__ . '/lib/PlannerScreen.php';
require_once __DIR__ . '/lib/PlannerApply.php';

Assets::register('planner', [
    'css' => ['planner.css'],
    'js' => ['planner.js'],
]);

ModuleManager::registerRoute('/planner', [
    'module' => 'planner',
    'methods' => ['GET', 'POST'],
    'permission' => 'planner.view',
    'handler' => static function (): void {
        require base_path('modules/planner/pages/index.php');
    },
]);

ModuleManager::registerRoute('/planner/settings', [
    'module' => 'planner',
    'methods' => ['GET', 'POST'],
    'permission' => 'planner.view',
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require base_path('modules/planner/pages/settings.php');
    },
]);
