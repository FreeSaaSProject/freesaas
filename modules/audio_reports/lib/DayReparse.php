<?php
declare(strict_types=1);

/**
 * Agent twin of the calendar «Re-®» button (pages/calendar_reparse.php), without the live HTML.
 *
 * Two modes over the same steps:
 *  - recount: reset → stem (re-detect dictionary keys, no re-transcription) → collect (scripts, as-of day end)
 *             → disable-outside-coverage. Reports, bonuses and other day artifacts are NOT touched.
 *  - full:    everything above, then the `audio_reports.calendar.reparse.after` / `audio_reports.day.analyzed`
 *             events: staff day reports + bonus accrual (staff_reports), phrase harvest (audio_phrases),
 *             poll_speech fill — exactly what the button does.
 *
 * A time budget keeps one call short: when stem work is left the call returns status=partial and is repeated with
 * reset=0 (unparsed records only). Collect and the events run only after stem is finished.
 */
final class DayReparse
{
    public const MODE_RECOUNT = 'recount';
    public const MODE_FULL = 'full';

    private const BATCH_LIMIT = 700;
    private const LOG_MAX = 80;

    /**
     * @param array<string,mixed> $in date (YYYY-MM-DD), admin (0 = all), reset (default 1), time_budget_sec (30..180)
     * @return array<string,mixed> ok, status (done|partial|busy|error), http, counts and errors
     */
    public static function run(string $mode, array $in): array
    {
        $t0 = microtime(true);
        $mode = $mode === self::MODE_FULL ? self::MODE_FULL : self::MODE_RECOUNT;
        $date = trim((string)($in['date'] ?? ''));
        $admin = max(0, (int)($in['admin'] ?? 0));
        $doReset = !isset($in['reset']) || !in_array(strtolower(trim((string)$in['reset'])), ['0', 'false', 'no'], true);
        $budget = max(30, min(180, (int)($in['time_budget_sec'] ?? 90)));

        if (!class_exists('StemRunner', false) || !class_exists('CollectRunner', false) || !class_exists('JobLock', false)) {
            foreach (['JobLock', 'JobRunner', 'StemRunner', 'CollectRunner'] as $cls) {
                $path = base_path('modules/audio_pipeline/lib/' . $cls . '.php');
                if (!class_exists($cls, false) && is_file($path)) {
                    require_once $path;
                }
            }
        }
        if (!class_exists('StemRunner', false) || !class_exists('CollectRunner', false) || !class_exists('JobLock', false)) {
            return self::fail('error', t('audio_reports.reparse.err.pipeline'), 500);
        }
        $range = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? StemRunner::parseDayOption($date) : null;
        if ($range === null) {
            return self::fail('error', t('audio_reports.reparse.err.date'), 400);
        }
        $start = (int)$range['start'];
        $end = (int)$range['end'];

        $lock = JobLock::tryAcquire('stem');
        if ($lock === null) {
            return self::fail('busy', t('audio_reports.reparse.err.busy'), 423);
        }

        $errors = [];
        $log = [];
        $out = [
            'ok' => true,
            'status' => 'done',
            'mode' => $mode,
            'date' => $date,
            'admin' => $admin,
            'reset' => null,
            'stem' => null,
            'collect' => null,
            'disabled_outside_coverage' => 0,
            'events' => null,
            'errors' => [],
            'seconds' => 0.0,
            'http' => 200,
        ];

        try {
            if ($doReset) {
                $out['reset'] = StemRunner::resetDay($start, $end, $admin);
            }

            // Stem until nothing is pending (admin-scoped when admin is given) or the budget is spent.
            $deadline = $t0 + $budget;
            $pendingBefore = self::pending($start, $end, $admin);
            $pending = $pendingBefore;
            $processed = 0;
            $skipped = 0;
            $batches = 0;
            $stuck = false;
            while ($pending > 0 && microtime(true) < $deadline) {
                $batches++;
                $opts = [
                    'day' => $date,
                    'unparsed_only' => true,
                    'collect' => false,
                    'limit' => self::BATCH_LIMIT,
                    'time_budget_sec' => max(15, (int)ceil($deadline - microtime(true))),
                ];
                if ($admin > 0) {
                    $opts['admin'] = $admin;
                }
                try {
                    $res = StemRunner::run($opts);
                } catch (Throwable $e) {
                    $errors[] = 'stem: ' . $e->getMessage();
                    $stuck = true;
                    break;
                }
                $proc = (int)($res['processed'] ?? 0);
                $skip = (int)($res['skipped'] ?? 0);
                $processed += $proc;
                $skipped += $skip;
                $pending = self::pending($start, $end, $admin);
                if ($proc + $skip < 1) {
                    $stuck = $pending > 0;
                    break;
                }
            }
            $out['stem'] = [
                'batches' => $batches,
                'pending_before' => $pendingBefore,
                'processed' => $processed,
                'skipped' => $skipped,
                'pending_after' => $pending,
            ];
            if ($stuck) {
                $errors[] = 'stem: no progress with ' . $pending . ' record(s) pending';
            }

            if ($pending > 0) {
                $out['status'] = 'partial';
                $out['hint'] = t('audio_reports.reparse.hint_partial', ['n' => (string)$pending]);
                $out['errors'] = $errors;
                $out['ok'] = $errors === [];
                return self::finish($out, $t0);
            }

            // Collect (scripts as-of day end), then the same coverage clean-up the button runs.
            $admins = $admin > 0 ? [$admin] : StemRunner::adminIdsForDay($date);
            $coll = CollectRunner::run(false, $admins, [
                'start' => $start,
                'end' => $end,
                'as_of' => $end,
                'time_budget_sec' => 90,
            ]);
            $out['collect'] = [
                'admins' => count($admins),
                'processed' => (int)($coll['processed'] ?? 0),
                'collections' => (int)($coll['extra']['collections'] ?? 0),
                'message' => (string)($coll['message'] ?? ''),
            ];
            if (isset($coll['ok']) && !$coll['ok']) {
                $errors[] = 'collect: ' . (string)($coll['message'] ?? 'failed');
            }
            $out['disabled_outside_coverage'] = (int)StemRunner::disableOutsideCoverageAfterCollect($start, $end, $admin);

            if ($mode === self::MODE_FULL) {
                $out['events'] = self::emitEvents($date, $start, $end, $admins, $admin, $log, $errors);
            }
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        } finally {
            $lock->release();
        }

        $out['errors'] = $errors;
        $out['ok'] = $errors === [];
        if ($log !== []) {
            $out['log'] = array_slice($log, -self::LOG_MAX);
        }
        if (!$out['ok']) {
            // Work may be partly done: keep HTTP 200 so the caller sees the details, not a bare failure.
            $out['status'] = 'error';
        }
        return self::finish($out, $t0);
    }

    /** Route handler body (POST, session auth): reads $_GET + $_POST, emits JSON. */
    public static function respond(string $mode): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            AgentHttp::error(t('audio_reports.reparse.err.method'), 405);
            return;
        }
        $res = self::run($mode, array_merge($_GET, $_POST));
        $http = (int)($res['http'] ?? 200);
        unset($res['http']);
        AgentHttp::emit($res, $http);
    }

    /**
     * Fire the post-Re-® events and summarise what the subscribers did.
     *
     * @param list<int> $admins
     * @param list<string> $log
     * @param list<string> $errors
     * @return array<string,mixed>
     */
    private static function emitEvents(string $date, int $start, int $end, array $admins, int $admin, array &$log, array &$errors): array
    {
        require_once base_path('modules/audio_reports/lib/CalendarHooks.php');
        $sink = static function (string $line) use (&$log): void {
            $log[] = $line;
        };
        $payload = [];
        try {
            $payload = CalendarHooks::emitReparseAfter([
                'date' => $date,
                'day_start' => $start,
                'day_end' => $end,
                'admin_ids' => $admins,
                'employee_id' => $admin,
                'log' => $sink,
            ]);
        } catch (Throwable $e) {
            $errors[] = 'events: ' . $e->getMessage();
        }

        $events = ['staff_reports' => null];
        $sr = is_array($payload['staff_reports'] ?? null) ? $payload['staff_reports'] : null;
        if ($sr !== null) {
            if (!empty($sr['error'])) {
                $errors[] = 'staff_reports: ' . (string)$sr['error'];
            }
            $rows = [];
            $rewarded = 0;
            foreach ((array)($sr['results'] ?? []) as $empId => $r) {
                $r = is_array($r) ? $r : [];
                $status = (string)($r['status'] ?? 'error');
                $row = ['employee_id' => (int)$empId, 'status' => $status];
                if (!empty($r['reason'])) {
                    $row['reason'] = (string)$r['reason'];
                }
                if (!empty($r['reward_granted'])) {
                    $row['reward_granted'] = true;
                    $rewarded++;
                }
                if ($status === 'error') {
                    $errors[] = 'staff_reports: employee ' . (int)$empId . ' ' . (string)($r['reason'] ?? 'error');
                }
                $rows[] = $row;
            }
            $events['staff_reports'] = [
                'stats' => $sr['stats'] ?? ['ok' => 0, 'skipped' => 0, 'error' => 0],
                'rewarded' => $rewarded,
                'employees' => $rows,
            ];
        }
        // staff_reports stays null when that module is off (the event had no subscriber).
        return $events;
    }

    private static function pending(int $start, int $end, int $admin): int
    {
        if (!Database::tableExists('base_records')) {
            return 0;
        }
        $sql = 'SELECT COUNT(*) FROM base_records
                WHERE DT_TRANSCRIBED > 1 AND (DT_PARSED < 1 OR DT_PARSED IS NULL)
                  AND DT_RECORDED > ? AND DT_RECORDED < ?';
        $params = [$start, $end];
        if ($admin > 0) {
            $sql .= ' AND ID_ADMIN = ?';
            $params[] = $admin;
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        return (int)$st->fetchColumn();
    }

    /** @param array<string,mixed> $out */
    private static function finish(array $out, float $t0): array
    {
        $out['seconds'] = round(microtime(true) - $t0, 2);
        return $out;
    }

    /** @return array<string,mixed> */
    private static function fail(string $status, string $message, int $http): array
    {
        return ['ok' => false, 'status' => $status, 'error' => $message, 'errors' => [$message], 'http' => $http];
    }
}
