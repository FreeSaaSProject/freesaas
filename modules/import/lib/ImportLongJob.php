<?php
declare(strict_types=1);

final class ImportLongJob
{
    public const TYPE_TABULAR = 'import.tabular';
    public const TYPE_ROLLBACK = 'import.rollback';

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
