<?php
declare(strict_types=1);

/** LongJob: Medesk staff import (one tick per kind). */
final class MedeskLongJob
{
    public const TYPE_IMPORT = 'medesk.import';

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
        $job['message'] = t('medesk.longjob.start', ['kind' => $kind]);
        LongJob::appendLog($job, $job['message']);
        if ($kind === 'outbox' || $kind === 'ping') {
            if (!MedeskConfig::apiReady()) {
                $job['status'] = LongJob::STATUS_ERROR;
                $job['error'] = 'api config incomplete';
                $job['message'] = $job['error'];
            }
            return $job;
        }
        if (!MedeskConfig::pullEnabled()) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = 'pull disabled';
            $job['message'] = $job['error'];
            return $job;
        }
        if (!MedeskConfig::apiReady()) {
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
            'refs' => MedeskRefsImporter::run($dry),
            'clients' => MedeskClientsImporter::run($dry),
            'schedule' => MedeskScheduleImporter::run($dry),
            'workweeks' => MedeskWorkweeksImporter::run($dry),
            'payments' => MedeskPaymentsImporter::run($dry),
            'outbox' => MedeskOutboxPusher::flush(50),
            'ping' => MedeskApiClient::ping(),
            default => ['ok' => false, 'error' => 'unknown kind'],
        };
        if (empty($report['ok'])) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = (string)($report['error'] ?? $report['message'] ?? t('medesk.import.failed'));
            $job['message'] = $job['error'];
            $job['result'] = $report;
            return $job;
        }
        $job['status'] = LongJob::STATUS_DONE;
        $job['progress'] = 100;
        $job['progress_overall'] = 100;
        $job['message'] = t('medesk.import.done');
        $job['result'] = $report;
        LongJob::appendLog($job, t('medesk.longjob.done', ['kind' => $kind]));
        return $job;
    }
}
