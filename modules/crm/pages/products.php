<?php
declare(strict_types=1);

/**
 * Product search for deal line items (catalog soft-dep).
 * GET /crm/products?q=&limit=
 */
$q = trim((string)($_GET['q'] ?? ''));
$limit = max(1, min(40, (int)($_GET['limit'] ?? 15)));

if (!CrmDealProductsRepository::catalogAvailable()) {
    AgentHttp::emit(['ok' => true, 'q' => $q, 'items' => [], 'catalog' => false]);
    return;
}

$result = ProductsRepository::list([
    'q' => $q,
    'enabled' => 1,
    'limit' => $limit,
    'offset' => 0,
]);
$items = [];
foreach ($result['items'] as $row) {
    $items[] = [
        'id' => (int)($row['id'] ?? 0),
        'name' => (string)($row['name'] ?? ''),
        'sku' => (string)($row['onec_id'] ?? ''),
        'price' => (float)($row['price'] ?? 0),
    ];
}

AgentHttp::emit([
    'ok' => true,
    'q' => $q,
    'items' => $items,
    'total' => (int)($result['total'] ?? count($items)),
    'catalog' => true,
]);
