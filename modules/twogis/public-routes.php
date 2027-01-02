<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/twogis/feed.xml' => ["methods" => ['GET'], "why" => 'public route of twogis'],
    '/twogis/webhook' => ["methods" => ['POST'], "why" => 'public route of twogis'],
];
