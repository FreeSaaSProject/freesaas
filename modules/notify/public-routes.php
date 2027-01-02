<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/agent/notify/status' => ["methods" => ['GET'], "why" => 'agent_token notify health'],
    '/agent/notify/catalog' => ["methods" => ['GET'], "why" => 'agent_token notify catalog'],
    '/agent/notify/rules' => ["methods" => ['GET'], "why" => 'agent_token notify rules list'],
    '/agent/notify/rules/get' => ["methods" => ['GET'], "why" => 'agent_token notify rule get'],
    '/agent/notify/rules/save' => ["methods" => ['POST'], "why" => 'agent_token notify rule save'],
    '/agent/notify/rules/delete' => ["methods" => ['POST'], "why" => 'agent_token notify rule delete'],
    '/agent/notify/rules/test' => ["methods" => ['POST'], "why" => 'agent_token notify rule dry-run'],
    '/agent/notify/settings' => ["methods" => ['GET', 'POST'], "why" => 'agent_token notify settings'],
    '/agent/notify/chats' => ["methods" => ['GET'], "why" => 'agent_token notify known chats'],
    '/agent/notify/journal' => ["methods" => ['GET'], "why" => 'agent_token notify journal'],
    '/agent/notify/tasks' => ["methods" => ['GET'], "why" => 'agent_token notify tasks'],
    '/agent/notify/tasks/resolve' => ["methods" => ['POST'], "why" => 'agent_token notify task resolve'],
    '/agent/notify/send' => ["methods" => ['POST'], "why" => 'agent_token notify one-shot send'],
    '/agent/notify/presets' => ["methods" => ['GET'], "why" => 'agent_token notify rule preset packs'],
    '/agent/notify/presets/apply' => ["methods" => ['POST'], "why" => 'agent_token notify apply rule preset'],
    '/agent/notify/legend' => ["methods" => ['GET'], "why" => 'agent_token notify recipe legend'],
    '/agent/notify/recipes' => ["methods" => ['GET'], "why" => 'agent_token notify recipes list'],
    '/agent/notify/recipes/get' => ["methods" => ['GET'], "why" => 'agent_token notify recipe get'],
    '/agent/notify/recipes/validate' => ["methods" => ['POST'], "why" => 'agent_token notify recipe validate'],
    '/agent/notify/recipes/save' => ["methods" => ['POST'], "why" => 'agent_token notify recipe save'],
    '/agent/notify/recipes/delete' => ["methods" => ['POST'], "why" => 'agent_token notify recipe delete'],
    '/agent/notify/recipes/test' => ["methods" => ['POST'], "why" => 'agent_token notify recipe dry-run'],
    '/agent/notify/recipes/shipped' => ["methods" => ['POST'], "why" => 'agent_token notify install shipped recipes'],
    '/agent/notify/templates' => ["methods" => ['GET'], "why" => 'agent_token notify templates list'],
    '/agent/notify/templates/get' => ["methods" => ['GET'], "why" => 'agent_token notify template get'],
    '/agent/notify/templates/validate' => ["methods" => ['POST'], "why" => 'agent_token notify template validate'],
    '/agent/notify/templates/preview' => ["methods" => ['POST'], "why" => 'agent_token notify template preview'],
    '/agent/notify/templates/save' => ["methods" => ['POST'], "why" => 'agent_token notify template save'],
];
