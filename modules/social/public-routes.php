<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/social/preview/{token}' => ["methods" => ['GET'], "why" => 'public route of social'],
    '/agent/social/assets' => ["methods" => ['GET'], "why" => 'agent_token social social assets'],
    '/agent/social/channels' => ["methods" => ['GET', 'POST'], "why" => 'agent_token social social channels'],
    '/agent/social/hashtags' => ["methods" => ['GET', 'POST'], "why" => 'agent_token social social hashtags'],
    '/agent/social/hashtags/update' => ["methods" => ['POST'], "why" => 'agent_token social hashtags update'],
    '/agent/social/journal' => ["methods" => ['GET'], "why" => 'agent_token social social journal'],
    '/agent/social/materials' => ["methods" => ['GET', 'POST'], "why" => 'agent_token social social materials'],
    '/agent/social/materials/batch-get' => ["methods" => ['POST'], "why" => 'agent_token social social materials batch-get'],
    '/agent/social/materials/bulk-update' => ["methods" => ['POST'], "why" => 'agent_token social social materials bulk-update'],
    '/agent/social/materials/get' => ["methods" => ['GET'], "why" => 'agent_token social social materials get'],
    '/agent/social/materials/moderate' => ["methods" => ['POST'], "why" => 'agent_token social social materials moderate'],
    '/agent/social/materials/summary' => ["methods" => ['GET'], "why" => 'agent_token social social materials summary'],
    '/agent/social/materials/update' => ["methods" => ['POST'], "why" => 'agent_token social social materials update'],
    '/agent/social/outbox' => ["methods" => ['GET'], "why" => 'agent_token social social outbox'],
    '/agent/social/outbox/mark-posted' => ["methods" => ['POST'], "why" => 'agent_token social social outbox mark-posted'],
    '/agent/social/outbox/retry' => ["methods" => ['POST'], "why" => 'agent_token social social outbox retry'],
    '/agent/social/policy' => ["methods" => ['GET', 'POST'], "why" => 'agent_token social social policy'],
    '/agent/social/posts' => ["methods" => ['GET', 'POST'], "why" => 'agent_token social social posts'],
    '/agent/social/posts/adapt' => ["methods" => ['POST'], "why" => 'agent_token social social posts adapt'],
    '/agent/social/posts/approve' => ["methods" => ['POST'], "why" => 'agent_token social social posts approve'],
    '/agent/social/posts/get' => ["methods" => ['GET'], "why" => 'agent_token social social posts get'],
    '/agent/social/posts/publish' => ["methods" => ['POST'], "why" => 'agent_token social social posts publish'],
    '/agent/social/posts/schedule' => ["methods" => ['POST'], "why" => 'agent_token social social posts schedule'],
    '/agent/social/posts/unschedule' => ["methods" => ['POST'], "why" => 'agent_token social social posts unschedule'],
    '/agent/social/posts/preview' => ["methods" => ['POST'], "why" => 'agent_token social social posts preview'],
    '/agent/social/posts/preview-link' => ["methods" => ['POST'], "why" => 'agent_token social social posts preview-link'],
    '/agent/social/posts/update' => ["methods" => ['POST'], "why" => 'agent_token social social posts update'],
    '/agent/social/relations' => ["methods" => ['GET', 'POST'], "why" => 'agent_token social social relations'],
    '/agent/social/relations/bulk-create' => ["methods" => ['POST'], "why" => 'agent_token social social relations bulk-create'],
    '/agent/social/relations/delete' => ["methods" => ['POST'], "why" => 'agent_token social social relations delete'],
    '/agent/social/series' => ["methods" => ['GET', 'POST'], "why" => 'agent_token social social series'],
    '/agent/social/series/delete' => ["methods" => ['POST'], "why" => 'agent_token social social series delete'],
    '/agent/social/series/get' => ["methods" => ['GET'], "why" => 'agent_token social social series get'],
    '/agent/social/series/update' => ["methods" => ['POST'], "why" => 'agent_token social social series update'],
    '/agent/social/status' => ["methods" => ['GET'], "why" => 'agent_token social social status'],
    '/agent/social/tags' => ["methods" => ['GET', 'POST'], "why" => 'agent_token social social tags'],
    '/agent/social/tags/delete' => ["methods" => ['POST'], "why" => 'agent_token social social tags delete'],
    '/agent/social/tags/merge' => ["methods" => ['POST'], "why" => 'agent_token social social tags merge'],
    '/agent/social/tags/update' => ["methods" => ['POST'], "why" => 'agent_token social social tags update'],
];
