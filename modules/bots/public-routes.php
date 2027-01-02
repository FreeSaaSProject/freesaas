<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/bots/webhook/telegram/{channel}' => ["methods" => ['POST'], "why" => 'Telegram webhook'],
    '/bots/webhook/max/{channel}' => ["methods" => ['POST'], "why" => 'Max webhook'],
    '/agent/bots/settings' => ["methods" => ['GET', 'POST'], "why" => 'agent_token bots settings'],
    '/agent/bots/registry' => ["methods" => ['GET', 'POST'], "why" => 'agent_token bots registry (dedicated bots)'],
    '/agent/bots/test' => ["methods" => ['POST'], "why" => 'agent_token bot token probe / test message'],
    '/agent/bots/webhook/subscribe' => ["methods" => ['POST'], "why" => 'agent_token bots subscribe'],
    '/agent/bots/link-code' => ["methods" => ['POST'], "why" => 'agent_token bots link-code'],
    '/agent/bots/unlink' => ["methods" => ['POST'], "why" => 'agent_token bots unlink'],
];
