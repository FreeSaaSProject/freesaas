<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/agent/video-label/projects' => ["methods" => ['GET', 'POST'], "why" => 'agent_token video_label projects'],
    '/agent/video-label/project' => ["methods" => ['GET', 'POST'], "why" => 'agent_token video_label project get/update'],
    '/agent/video-label/ingest' => ["methods" => ['POST'], "why" => 'agent_token video_label zip/frames ingest'],
    '/agent/video-label/images' => ["methods" => ['GET'], "why" => 'agent_token video_label images list'],
];
