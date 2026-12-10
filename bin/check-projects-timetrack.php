<?php
declare(strict_types=1);

/**
 * Pure unit & logic checks for modules/projects and modules/timetrack (no DB mutation required).
 */

require_once __DIR__ . '/../modules/projects/lib/ProjectsRepository.php';
require_once __DIR__ . '/../modules/timetrack/lib/TimetrackClassifier.php';
require_once __DIR__ . '/../modules/timetrack/lib/TimetrackRepository.php';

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

if ($fail > 0) {
    exit(1);
}
echo "check-projects-timetrack: OK\n";
