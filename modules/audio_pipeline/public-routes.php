<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/audio/jobs/ingest' => ["methods" => ['GET', 'POST'], "why" => 'audio ingest enqueue'],
    '/audio/jobs/ingest/run' => ["methods" => ['GET', 'POST'], "why" => 'audio ingest sync processor'],
    '/audio/jobs/stem' => ["methods" => ['GET', 'POST'], "why" => 'audio stem enqueue'],
    '/audio/jobs/stem/run' => ["methods" => ['GET', 'POST'], "why" => 'audio stem sync processor'],
    '/audio/jobs/collect' => ["methods" => ['GET', 'POST'], "why" => 'audio collect worker'],
    '/audio/asr/claim' => ["methods" => ['GET', 'POST'], "why" => 'audio ASR claim'],
    '/audio/asr/result' => ["methods" => ['GET', 'POST'], "why" => 'audio ASR result'],
    '/audio/asr/chunk-claim' => ["methods" => ['GET', 'POST'], "why" => 'audio ASR chunk claim'],
    '/audio/asr/chunk-result' => ["methods" => ['GET', 'POST'], "why" => 'audio ASR chunk result'],
    '/agent/audio_pipeline/day-diag' => ["methods" => ['GET'], "why" => 'agent_token audio day diagnose'],
    '/agent/audio_pipeline/day-records' => ["methods" => ['GET'], "why" => 'agent_token audio day records'],
    '/agent/audio_pipeline/record' => ["methods" => ['GET'], "why" => 'agent_token audio record+transcription'],
    '/agent/audio_pipeline/collections' => ["methods" => ['GET'], "why" => 'agent_token audio collections list'],
    '/agent/audio_pipeline/collection' => ["methods" => ['GET'], "why" => 'agent_token audio collection+datas'],
    '/agent/audio_pipeline/instances' => ["methods" => ['GET'], "why" => 'agent_token audio key instances'],
    '/agent/audio_pipeline/day-reparse' => ["methods" => ['POST'], "why" => 'agent_token audio day reparse'],
    '/agent/audio_pipeline/backfill-playtime' => ["methods" => ['POST'], "why" => 'agent_token audio playtime backfill'],
    '/agent/audio_pipeline/asr-push/status' => ["methods" => ['GET'], "why" => 'agent_token ASR push workers status'],
    '/agent/audio_pipeline/asr-push/sync' => ["methods" => ['POST'], "why" => 'agent_token ASR push sync (confirm=1)'],
    '/agent/audio_pipeline/asr-push/config' => ["methods" => ['POST'], "why" => 'agent_token ASR pull/push switches (confirm=1)'],
    '/agent/audio_pipeline/asr-push/worker' => ["methods" => ['POST'], "why" => 'agent_token push worker registry (confirm=1)'],
    '/agent/audio_pipeline/media-probe' => ["methods" => ['POST'], "why" => 'agent_token media probe sync (confirm=1)'],
];
