<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/audio/asr/diarize-claim' => ["methods" => ['GET', 'POST'], "why" => 'audio diarize claim'],
    '/audio/asr/diarize-status' => ["methods" => ['GET', 'POST'], "why" => 'audio diarize readiness'],
    '/audio/asr/embed-sample-claim' => ["methods" => ['GET', 'POST'], "why" => 'voice sample embed claim'],
    '/audio/asr/embed-sample-result' => ["methods" => ['GET', 'POST'], "why" => 'voice sample embed result'],
    '/audio/asr/diarize-result' => ["methods" => ['GET', 'POST'], "why" => 'audio diarize result'],
    '/audio/asr/asr-dia-status' => ["methods" => ['GET', 'POST'], "why" => 'asr_dia profiles pack'],
    '/audio/asr/asr-dia-result' => ["methods" => ['GET', 'POST'], "why" => 'asr_dia result'],
];
