<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/intake/hook/{code}' => ["methods" => ['POST'], "why" => 'Webhook intake lead (per-source secret: X-Intake-Secret or ?secret=)'],
];
