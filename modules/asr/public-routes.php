<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/asr/voice-transcribe/worker' => ["methods" => ['GET', 'POST'], "why" => 'ASR worker claim'],
    '/asr/voice-transcribe/file' => ["methods" => ['GET', 'POST'], "why" => 'ASR worker file'],
    '/audio/voice-transcribe/worker' => ["methods" => ['GET', 'POST'], "why" => 'legacy ASR worker alias'],
    '/audio/voice-transcribe/file' => ["methods" => ['GET', 'POST'], "why" => 'legacy ASR file alias'],
    '/agent/asr/voice-queue' => ["methods" => ['GET'], "why" => 'agent_token voice queue diagnose'],
    '/agent/asr/voice-queue/requeue' => ["methods" => ['POST'], "why" => 'agent_token voice queue requeue (confirm=1)'],
    '/agent/asr/voice-queue/purge' => ["methods" => ['POST'], "why" => 'agent_token voice queue purge jobs+media (confirm=1)'],
];
