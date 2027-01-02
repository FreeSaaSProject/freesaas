<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/agent/audio_dicts/scripts' => ["methods" => ['GET'], "why" => 'agent_token audio scripts list'],
    '/agent/audio_dicts/script' => ["methods" => ['GET', 'POST'], "why" => 'agent_token audio script get/save'],
    '/agent/audio_dicts/script/part' => ["methods" => ['POST'], "why" => 'agent_token audio script part upsert'],
    '/agent/audio_dicts/script/part/delete' => ["methods" => ['POST'], "why" => 'agent_token audio script part delete'],
    '/agent/audio_dicts/script/versions' => ["methods" => ['GET'], "why" => 'agent_token audio script versions list'],
    '/agent/audio_dicts/script/publish' => ["methods" => ['POST'], "why" => 'agent_token audio script publish/save-into'],
    '/agent/audio_dicts/script/restore' => ["methods" => ['POST'], "why" => 'agent_token audio script restore version'],
    '/agent/audio_dicts/script/valid-from' => ["methods" => ['POST'], "why" => 'agent_token audio script version valid_from'],
    '/agent/audio_dicts/script/open' => ["methods" => ['POST'], "why" => 'agent_token audio script open version into working tree'],
    '/agent/audio_dicts/dicts' => ["methods" => ['GET'], "why" => 'agent_token audio dicts list'],
    '/agent/audio_dicts/dict' => ["methods" => ['GET'], "why" => 'agent_token audio dict get'],
    '/agent/audio_dicts/keys' => ["methods" => ['GET'], "why" => 'agent_token audio keys list'],
    '/agent/audio_dicts/key' => ["methods" => ['GET', 'POST'], "why" => 'agent_token audio key get/save'],
    '/agent/audio_dicts/keys/check-overlap' => ["methods" => ['GET'], "why" => 'agent_token audio key overlap check'],
    '/agent/audio_dicts/key/delete' => ["methods" => ['POST'], "why" => 'agent_token audio key delete'],
];
