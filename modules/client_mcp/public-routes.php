<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/mcp' => ["methods" => ['GET', 'POST', 'DELETE', 'OPTIONS'], "why" => 'client MCP endpoint (per storefront host)'],
    '/mcp/server-card' => ["methods" => ['GET', 'OPTIONS'], "why" => 'MCP server card (per storefront host)'],
];
