<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/agent/messages/hello' => ["methods" => ['GET'], "why" => 'messages device-token (fsmg_*) hello'],
    '/agent/messages/sync' => ["methods" => ['POST'], "why" => 'messages device-token (fsmg_*) history sync'],
    '/agent/messages/events' => ["methods" => ['POST'], "why" => 'messages device-token (fsmg_*) live events'],
    '/agent/messages/outbox' => ["methods" => ['GET'], "why" => 'messages device-token (fsmg_*) outbound lease'],
    '/agent/messages/ack' => ["methods" => ['POST'], "why" => 'messages device-token (fsmg_*) send acknowledgement'],
];
