<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/documents/qr/{hash}' => ["methods" => ['GET', 'POST'], "why" => 'public route of docs'],
    '/documents/s/{token}' => ["methods" => ['GET', 'POST'], "why" => 'public route of docs'],
];
