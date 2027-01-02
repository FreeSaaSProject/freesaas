<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/agent/pos/ingest' => ["methods" => ['POST'], "why" => 'agent_token POS/MIS JSON ingest (import hub)'],
    '/agent/pos/rollback' => ["methods" => ['POST'], "why" => 'agent_token import batch rollback'],
    '/agent/pos/batch' => ["methods" => ['GET'], "why" => 'agent_token import batch status'],
    '/agent/import/mode' => ["methods" => ['GET'], "why" => 'agent_token import data mode status'],
    '/agent/import/mode/enter' => ["methods" => ['POST'], "why" => 'agent_token switch to pseudonymized data mode'],
    '/agent/import/mode/exit' => ["methods" => ['POST'], "why" => 'agent_token purge pseudonymized data and leave the mode (confirm=purge)'],
    '/agent/import/mode/rotate-key' => ["methods" => ['POST'], "why" => 'agent_token add a pseudonymization key'],
    '/agent/import/mode/settings' => ["methods" => ['POST'], "why" => 'agent_token import data mode settings'],
];
