<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/video/worker/hello' => ["methods" => ['GET', 'POST'], "why" => 'video worker heartbeat'],
    '/video/worker/claim' => ["methods" => ['GET', 'POST'], "why" => 'video worker claim'],
    '/video/worker/result' => ["methods" => ['GET', 'POST'], "why" => 'video worker result'],
    '/video/worker/file' => ["methods" => ['GET', 'POST'], "why" => 'video worker media download'],
    '/video/worker/frame' => ["methods" => ['GET', 'POST'], "why" => 'video worker live frame push'],
    '/video/worker/dataset-ingest' => ["methods" => ['GET', 'POST'], "why" => 'video worker dataset zip ingest'],
    '/agent/video/status' => ["methods" => ['GET'], "why" => 'agent_token video status'],
    '/agent/video/settings' => ["methods" => ['GET', 'POST'], "why" => 'agent_token video settings'],
    '/agent/video/setup' => ["methods" => ['POST'], "why" => 'agent_token video setup'],
    '/agent/video/alerts' => ["methods" => ['GET'], "why" => 'agent_token video alerts + appeals'],
    '/agent/video/presence' => ["methods" => ['GET'], "why" => 'agent_token video camera absence report'],
    '/agent/video/enqueue' => ["methods" => ['POST'], "why" => 'agent_token video enqueue'],
    '/agent/video/session' => ["methods" => ['POST'], "why" => 'agent_token video interactive train session'],
];
