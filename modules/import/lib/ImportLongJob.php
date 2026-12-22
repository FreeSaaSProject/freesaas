<?php
declare(strict_types=1);

final class ImportLongJob
{
    public const TYPE_TABULAR = 'import.tabular';
    public const TYPE_ROLLBACK = 'import.rollback';
    public const TYPE_PSEUDO_EXIT = 'import.pseudo_exit';

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    public static function exitOnStart(array $job, array $opts): array
    {
        unset($opts);
        if (!ImportDataMode::isPseudonymized()) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = 'not_pseudonymized';
            $job['message'] = t('import.mode.exit_not_needed');
            return $job;
        }
        $job['step'] = 0;
        $job['purged'] = [];
        $job['progress'] = 5;
        $job['message'] = t('import.mode.exit_start');
        LongJob::appendLog($job, $job['message']);
        return $job;
    }

    /**
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    public static function exitTick(array $job): array
    {
        $secs = (float)($job['tick_seconds'] ?? 20);
        $r = ImportPseudoExit::tick(['step' => (int)($job['step'] ?? 0), 'purged' => (array)($job['purged'] ?? [])], max(2.0, $secs - 3.0));
        $job['step'] = (int)($r['state']['step'] ?? 0);
        $job['purged'] = (array)($r['state']['purged'] ?? []);
        if (!empty($r['error'])) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = (string)$r['error'];
            $job['message'] = $r['error'] === 'unregistered_client_tables'
                ? t('import.mode.exit_err.unregistered', ['detail' => (string)$r['message']])
                : t('import.mode.exit_err.not_clean', ['detail' => (string)$r['message']]);
            LongJob::appendLog($job, $job['message']);
            return $job;
        }
        if (!empty($r['done'])) {
            $job['status'] = LongJob::STATUS_DONE;
            $job['progress'] = 100;
            $job['progress_overall'] = 100;
            $job['result'] = ['ok' => true, 'purged' => $job['purged']];
            $job['message'] = t('import.mode.exit_done', ['n' => (string)array_sum($job['purged'])]);
            LongJob::appendLog($job, $job['message']);
            return $job;
        }
        $job['progress'] = min(95, 5 + (int)$job['step'] * 8);
        $job['message'] = t('import.mode.exit_progress', ['n' => (string)array_sum($job['purged'])]);
        return $job;
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    public static function tabularOnStart(array $job, array $opts): array
    {
        unset($opts);
        $payload = is_array($job['payload'] ?? null) ? $job['payload'] : null;
        if ($payload === null) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = 'payload required';
            $job['message'] = $job['error'];
            return $job;
        }
        $job['payload'] = $payload;
        $job['progress'] = 10;
        $job['progress_overall'] = 10;
        $job['message'] = t('import.longjob.tabular_start');
        LongJob::appendLog($job, $job['message']);
        return $job;
    }

    /**
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    public static function tabularTick(array $job): array
    {
        $payload = is_array($job['payload'] ?? null) ? $job['payload'] : [];
        $result = ImportApply::apply($payload);
        $job['result'] = $result;
        if (empty($result['ok']) && !empty($result['error'])) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = (string)$result['error'];
            $job['message'] = $job['error'];
            return $job;
        }
        $job['status'] = LongJob::STATUS_DONE;
        $job['progress'] = 100;
        $job['progress_overall'] = 100;
        $job['message'] = t('import.longjob.tabular_done', [
            'created' => (string)(int)($result['created'] ?? 0),
            'updated' => (string)(int)($result['updated'] ?? 0),
            'errors' => (string)(int)($result['errors'] ?? 0),
        ]);
        LongJob::appendLog($job, $job['message']);
        return $job;
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    public static function rollbackOnStart(array $job, array $opts): array
    {
        unset($opts);
        $batchId = (int)($job['batch_id'] ?? 0);
        if ($batchId < 1) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = 'batch_id required';
            $job['message'] = $job['error'];
            return $job;
        }
        $job['batch_id'] = $batchId;
        $job['progress'] = 10;
        $job['message'] = t('import.longjob.rollback_start');
        LongJob::appendLog($job, $job['message']);
        return $job;
    }

    /**
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    public static function rollbackTick(array $job): array
    {
        $result = ImportApply::rollback((int)($job['batch_id'] ?? 0));
        $job['result'] = $result;
        if (empty($result['ok'])) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = (string)($result['error'] ?? 'rollback failed');
            $job['message'] = $job['error'];
            return $job;
        }
        $job['status'] = LongJob::STATUS_DONE;
        $job['progress'] = 100;
        $job['progress_overall'] = 100;
        $job['message'] = t('import.longjob.rollback_done', [
            'n' => (string)(int)($result['rolled_back'] ?? 0),
        ]);
        LongJob::appendLog($job, $job['message']);
        return $job;
    }
}
