<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/qr2.php' => ["methods" => ['GET', 'POST'], "why" => 'legacy sticker QR scan gate'],
    '/stickers/printstickers' => ["methods" => ['GET'], "why" => 'optional anonymous sticker A4 print sheet'],
];
