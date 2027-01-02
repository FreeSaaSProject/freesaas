<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/CategoriesRepository.php';
require_once __DIR__ . '/lib/ProductsRepository.php';
require_once __DIR__ . '/lib/ProductRelationsRepository.php';
require_once __DIR__ . '/lib/CatalogAssistantPreview.php';
require_once __DIR__ . '/lib/CatalogBiContrib.php';
require_once __DIR__ . '/lib/CatalogKnowledge.php';
require_once __DIR__ . '/lib/PriceListPrinter.php';

Assets::register('catalog', [
    'css' => ['prices_print.css'],
    'js' => ['prices_print.js'],
]);

ModuleManager::registerMenuGroupHome('core.menu.group.dictionaries', '/catalog');

EventBus::on('bi.datasets', [CatalogBiContrib::class, 'onDatasets']);
EventBus::on('ai_employees.knowledge.collect', [CatalogKnowledge::class, 'onCollect']);

EventBus::on('assistant.write.preview', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    return CatalogAssistantPreview::onWritePreview($payload);
});

$pages = [
    '/catalog' => ['permission' => 'catalog.view', 'methods' => ['GET', 'POST'], 'file' => 'browse.php'],
    '/catalog/prices/print' => ['permission' => 'catalog.view', 'methods' => ['GET'], 'file' => 'prices_print.php'],
    '/catalog/{id}' => ['permission' => 'catalog.view', 'methods' => ['GET', 'POST'], 'file' => 'browse.php'],
    '/categories' => ['permission' => 'catalog.view', 'methods' => ['GET'], 'file' => 'categories_list.php'],
    '/categories/new' => ['permission' => 'catalog.edit', 'methods' => ['GET', 'POST'], 'file' => 'category_edit.php'],
    '/categories/{id}/edit' => ['permission' => 'catalog.edit', 'methods' => ['GET', 'POST'], 'file' => 'category_edit.php'],
    '/products' => ['permission' => 'catalog.view', 'methods' => ['GET'], 'file' => 'products_list.php'],
    '/products/new' => ['permission' => 'catalog.edit', 'methods' => ['GET', 'POST'], 'file' => 'product_edit.php'],
    '/products/{id}/edit' => ['permission' => 'catalog.edit', 'methods' => ['GET', 'POST'], 'file' => 'product_edit.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    ModuleManager::registerRoute($path, [
        'module' => 'catalog',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/catalog/pages/' . $file);
        },
    ]);
}

BulkActions::register('catalog_products', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'catalog.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ProductsRepository::deleteByIds($ids);
    },
]);
BulkActions::register('catalog_categories', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'catalog.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return CategoriesRepository::deleteByIds($ids);
    },
]);

EventBus::on('core.bulk.check_item', static function (array $payload): array {
    if (!empty($payload['blocked'])) {
        return $payload;
    }
    $listId = (string)($payload['list_id'] ?? '');
    $action = (string)($payload['action'] ?? '');
    if ($action !== 'delete') {
        return $payload;
    }
    $id = (int)($payload['id'] ?? 0);
    if ($listId === 'units') {
        $n = ProductsRepository::countByUnitId($id);
        if ($n > 0) {
            $payload['blocked'] = true;
            $payload['reason'] = t('catalog.bulk.unit_in_use', ['n' => $n]);
        }
        return $payload;
    }
    if ($listId === 'suppliers') {
        $n = ProductsRepository::countBySupplierId($id);
        if ($n > 0) {
            $payload['blocked'] = true;
            $payload['reason'] = t('catalog.bulk.supplier_in_use', ['n' => $n]);
        }
        return $payload;
    }
    if ($listId === 'procedure_types') {
        $n = ProductsRepository::countByProcedureTypeId($id);
        if ($n > 0) {
            $payload['blocked'] = true;
            $payload['reason'] = t('catalog.bulk.type_in_use', ['n' => $n]);
        }
        return $payload;
    }
    if ($listId === 'catalog_products') {
        $reasons = ProductsRepository::deleteBlockReasons($id);
        if ($reasons !== []) {
            $payload['blocked'] = true;
            $payload['reason'] = implode('; ', $reasons);
        }
        return $payload;
    }
    if ($listId === 'catalog_categories') {
        $children = CategoriesRepository::childCount($id);
        if ($children > 0) {
            $payload['blocked'] = true;
            $payload['reason'] = t('catalog.category.err.has_children', ['n' => $children]);
            return $payload;
        }
        $products = CategoriesRepository::productCount($id);
        if ($products > 0) {
            $payload['blocked'] = true;
            $payload['reason'] = t('catalog.category.err.has_products', ['n' => $products]);
        }
    }
    return $payload;
});
