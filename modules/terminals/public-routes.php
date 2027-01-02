<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/t' => ["methods" => ['GET', 'POST'], "why" => 'NFC terminal web shell'],
    '/terminals/jobs/load' => ["methods" => ['POST', 'GET'], "why" => 'terminals load worker'],
    '/terminals/jobs/tickets' => ["methods" => ['POST', 'GET'], "why" => 'terminals tickets worker'],
    '/agent/terminals/onec-map-diag' => ["methods" => ['GET'], "why" => 'agent_token terminals 1C client map diagnostics'],
    '/agent/terminals/tickets-reimport' => ["methods" => ['POST'], "why" => 'agent_token terminals tickets reimport'],
];
