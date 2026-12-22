<?php
declare(strict_types=1);

/** LongJob: first load / reload of a period for one 1C connection (ticks of a few pages each). */
final class OnecLongJob
{
    public const TYPE = 'onec.sync';
    private const MAX_TICKS = 2000;

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    public static function onStart(array $job, array $opts): array
    {
        unset($opts);
        $cid = (int)($job['connection_id'] ?? 0);
        $since = trim((string)($job['since'] ?? ''));
        if (OnecConnectionsRepository::find($cid) === null || ($since !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $since) !== 1)) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = 'bad_request';
            $job['message'] = t('onec.longjob.bad_request');

            return $job;
        }
        $job['connection_id'] = $cid;
        $job['since'] = $since;
        $job['dry_run'] = !empty($job['dry_run']);
        $job['ticks'] = 0;
        $job['totals'] = ['fetched' => 0, 'created' => 0, 'updated' => 0, 'errors' => 0];
        $job['progress'] = 3;
        $job['progress_overall'] = 3;
        $job['message'] = t('onec.longjob.start');
        LongJob::appendLog($job, $job['message']);

        return $job;
    }

    /**
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    public static function tick(array $job): array
    {
        $job['ticks'] = (int)($job['ticks'] ?? 0) + 1;
        $res = OnecSync::run((int)$job['connection_id'], [
            'dry_run' => !empty($job['dry_run']),
            'max_pages' => 5,
            'by' => 'longjob',
            'since' => (string)($job['since'] ?? ''),
        ]);
        $job['since'] = ''; // the cursor reset applies to the first tick only
        $totals = is_array($job['totals'] ?? null) ? $job['totals'] : [];
        foreach (['fetched', 'created', 'updated', 'errors'] as $k) {
            $totals[$k] = (int)($totals[$k] ?? 0) + (int)$res[$k];
        }
        $job['totals'] = $totals;

        if ($res['error'] !== '' && $res['entities'] === []) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = (string)$res['error'];
            $job['message'] = t('onec.longjob.failed', ['code' => (string)$res['error']]);

            return $job;
        }
        LongJob::appendLog($job, t('onec.longjob.tick', ['fetched' => (string)$res['fetched'], 'created' => (string)$res['created'], 'errors' => (string)$res['errors']]));
        $stuck = $res['fetched'] === 0 && !$res['ok'];
        if ($res['done'] || $stuck || $job['ticks'] >= self::MAX_TICKS) {
            $job['status'] = $stuck && !$res['done'] ? LongJob::STATUS_ERROR : LongJob::STATUS_DONE;
            $job['progress'] = 100;
            $job['progress_overall'] = 100;
            $job['error'] = $job['status'] === LongJob::STATUS_ERROR ? 'entity_errors' : null;
            $job['message'] = $job['status'] === LongJob::STATUS_ERROR ? t('onec.longjob.failed', ['code' => 'entity_errors']) : t('onec.longjob.done');
            $job['result'] = $totals;

            return $job;
        }
        $job['progress'] = min(90, 5 + (int)floor(85 * (1 - 1 / ($job['ticks'] + 1))));
        $job['progress_overall'] = $job['progress'];
        $job['message'] = t('onec.longjob.progress', ['fetched' => (string)$totals['fetched']]);

        return $job;
    }
}
