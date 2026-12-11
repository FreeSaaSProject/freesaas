<?php
declare(strict_types=1);

/**
 * Pure unit & logic checks for modules/projects and modules/timetrack (no DB mutation required).
 */

require_once __DIR__ . '/../modules/projects/lib/ProjectsRepository.php';
require_once __DIR__ . '/../modules/projects/lib/ProjectLinksRepository.php';
require_once __DIR__ . '/../modules/timetrack/lib/TimetrackClassifier.php';
require_once __DIR__ . '/../modules/timetrack/lib/TimetrackRepository.php';
require_once __DIR__ . '/../modules/timetrack/lib/TimetrackDailyChart.php';

$fail = 0;
$assert = static function (bool $cond, string $msg) use (&$fail): void {
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        $fail++;
    }
};

// 1. ProjectsRepository::normalizeCode & parseAliases
$assert(ProjectsRepository::normalizeCode('', 'FreeSaaS Платформа') === 'freesaas-platforma', 'normalizeCode transliterates Cyrillic');
$assert(ProjectsRepository::normalizeCode('My_Code 123') === 'my_code-123', 'normalizeCode keeps ascii slug');
$aliases = ProjectsRepository::parseAliases('FS, FreeSaaS, fs,  ');
$assert($aliases === ['FS', 'FreeSaaS'], 'parseAliases deduplicates case-insensitively');

// 2. TimetrackClassifier::parseTitle
$p1 = TimetrackClassifier::parseTitle('FreeSaaS: Timetrack module');
$assert($p1['prefix'] === 'FreeSaaS' && $p1['work_title'] === 'Timetrack module', 'parseTitle splits on first colon');
$p2 = TimetrackClassifier::parseTitle('No colon chat title');
$assert($p2['prefix'] === '' && $p2['work_title'] === 'No colon chat title', 'parseTitle handles missing colon');
$p3 = TimetrackClassifier::parseTitle('FS: Fix: colon: inside');
$assert($p3['prefix'] === 'FS' && $p3['work_title'] === 'Fix: colon: inside', 'parseTitle keeps subsequent colons in work_title');

// 3. TimetrackRepository::formatHours & normalizeMeasurementMethod
$assert(TimetrackRepository::formatHours(5400) === '1.50', 'formatHours 5400s == 1.50');
$assert(TimetrackRepository::formatHours(0) === '0.00', 'formatHours 0s == 0.00');
$assert(TimetrackRepository::normalizeMeasurementMethod('estimated') === 'estimated', 'normalizeMeasurementMethod keeps estimated');
$assert(TimetrackRepository::normalizeMeasurementMethod('EXACT') === 'exact', 'normalizeMeasurementMethod lowercases exact');
$assert(TimetrackRepository::normalizeMeasurementMethod('unknown') === 'manual', 'normalizeMeasurementMethod falls back to manual');
$assert(TimetrackRepository::normalizeMeasurementMethod(null, 'exact') === 'exact', 'normalizeMeasurementMethod respects default');

// 4. TimetrackDailyChart: rolling window in app timezone, UTC rows bucketed to local days
$tz = new DateTimeZone('Asia/Dubai');
$now = new DateTimeImmutable('2026-12-10 16:36:00', $tz);
$keys = TimetrackDailyChart::dayKeys($now, 30);
$assert(count($keys) === 30, 'dayKeys returns 30 days');
$assert($keys[0] === '2026-11-11' && $keys[29] === '2026-12-10', 'dayKeys is rolling and ends today (not a calendar month)');
$bounds = TimetrackDailyChart::utcBounds($now, 30);
$assert($bounds['from'] === '2026-11-10 20:00:00' && $bounds['to'] === '2026-12-10 20:00:00', 'utcBounds maps local window to UTC [from, to)');
$chartRows = [
    ['TS' => '2026-12-09 21:30:00', 'ACTOR_KIND' => 'human', 'DURATION_SEC' => 1800],    // local 2026-12-10 01:30
    ['TS' => '2026-12-10 10:00:00', 'ACTOR_KIND' => 'agent', 'DURATION_SEC' => 600],
    ['TS' => '2026-12-10 11:00:00', 'ACTOR_KIND' => 'subagent', 'DURATION_SEC' => 300],
    ['TS' => '2026-11-10 10:00:00', 'ACTOR_KIND' => 'human', 'DURATION_SEC' => 900],     // before the window
    ['TS' => '2026-12-10 12:00:00', 'ACTOR_KIND' => 'unknown', 'DURATION_SEC' => 999],   // unsupported actor
];
$buckets = TimetrackDailyChart::bucketRows($chartRows, $tz, $keys);
$assert($buckets['2026-12-10']['human_sec'] === 1800, 'bucketRows: UTC 21:30 of previous day lands on local next day (Dubai)');
$assert($buckets['2026-12-10']['ai_sec'] === 900, 'bucketRows: agent + subagent go to ai_sec');
$assert(!isset($buckets['2026-11-10']), 'bucketRows ignores days outside the window');
$assert($buckets['2026-12-10']['human_sec'] + $buckets['2026-12-10']['ai_sec'] === 2700, 'bucketRows ignores unknown actor kinds');

// 5. ProjectLinksRepository::normalizeType
$assert(ProjectLinksRepository::normalizeType('crm_deal') === 'crm_deal', 'normalizeType keeps snake_case');
$assert(ProjectLinksRepository::normalizeType(' CLIENT ') === 'client', 'normalizeType trims and lowercases');
$assert(ProjectLinksRepository::normalizeType('bad-type!') === '', 'normalizeType rejects invalid chars');

if ($fail > 0) {
    exit(1);
}
echo "check-projects-timetrack: OK\n";
