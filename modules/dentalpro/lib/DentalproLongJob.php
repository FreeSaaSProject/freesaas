<?php
declare(strict_types=1);

/** LongJob: Dentalpro staff import (one tick per kind). */
final class DentalproLongJob
{
    public const TYPE_IMPORT = 'dentalpro.import';

    private const KINDS = ['refs', 'clients', 'schedule', 'workweeks', 'payments', 'outbox', 'ping'];

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    public static function onStart(array $job, array $opts): array
    {
        unset($opts);
        $kind = trim((string)($job['kind'] ?? 'refs'));
        if (!in_array($kind, self::KINDS, true)) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = 'unknown kind';
            $job['message'] = $job['error'];
            return $job;
        }
        $job['kind'] = $kind;
        $job['dry_run'] = !empty($job['dry_run']);
        $job['progress'] = 5;
        $job['progress_overall'] = 5;
        $job['message'] = t('dentalpro.longjob.start', ['kind' => $kind]);
        LongJob::appendLog($job, $job['message']);
        if ($kind === 'outbox' || $kind === 'ping') {
            if (!DentalproConfig::apiReady()) {
                $job['status'] = LongJob::STATUS_ERROR;
                $job['error'] = 'api config incomplete';
                $job['message'] = $job['error'];
            }
            return $job;
        }
        if (!DentalproConfig::pullEnabled()) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = 'pull disabled';
            $job['message'] = $job['error'];
            return $job;
        }
        if (!DentalproConfig::apiReady()) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = 'api config incomplete';
            $job['message'] = $job['error'];
        }
        return $job;
    }

    /**
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    public static function tick(array $job): array
    {
        $kind = (string)($job['kind'] ?? 'refs');
        $dry = !empty($job['dry_run']);
        $report = match ($kind) {
            'refs' => DentalproRefsImporter::run($dry),
            'clients' => DentalproClientsImporter::run($dry),
            'schedule' => DentalproScheduleImporter::run($dry),
            'workweeks' => DentalproWorkweeksImporter::run($dry),
            'payments' => DentalproPaymentsImporter::run($dry),
            'outbox' => DentalproOutboxPusher::flush(50),
            'ping' => DentalproApiClient::ping(),
            default => ['ok' => false, 'error' => 'unknown kind'],
        };
        if (empty($report['ok'])) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = (string)($report['error'] ?? $report['message'] ?? t('dentalpro.import.failed'));
            $job['message'] = $job['error'];
            $job['result'] = $report;
            return $job;
        }
        $job['status'] = LongJob::STATUS_DONE;
        $job['progress'] = 100;
        $job['progress_overall'] = 100;
        $job['message'] = t('dentalpro.import.done');
        $job['result'] = $report;
        LongJob::appendLog($job, t('dentalpro.longjob.done', ['kind' => $kind]));
        return $job;
    }
}
