<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/yandex-maps/feed.xml' => ["methods" => ['GET'], "why" => 'public route of yandex_maps'],
    '/yandex-maps/webhook' => ["methods" => ['POST'], "why" => 'public route of yandex_maps'],
];
