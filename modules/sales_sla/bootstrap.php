<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/SalesSlaConfig.php';
require_once __DIR__ . '/lib/SalesSlaRepository.php';

Assets::register('sales_sla', [
    'css' => ['sales_sla.css'],
]);
// Same translated title as the crm group → one rail section (crm weight 410).
ModuleManager::registerMenuGroup('sales_sla.menu.group', 411, '/sales-sla', '🤝');

ModuleManager::registerRoute('/sales-sla', [
    'module' => 'sales_sla',
    'methods' => ['GET'],
    'permission' => 'sales_sla.view',
    'handler' => static function (): void {
        require base_path('modules/sales_sla/pages/dashboard.php');
    },
]);
