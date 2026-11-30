<?php
declare(strict_types=1);

/** LongJob: attach unassigned records to branches (preview or apply), one ID chunk at a time. */
final class BranchesReadinessJob
{
    public const TYPE = 'branches.readiness_assign';

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    public static function onStart(array $job, array $opts): array
    {
        unset($opts);
        $target = (int)($job['target_branch_id'] ?? 0);
        $scopes = array_values(array_map('strval', (array)($job['scopes'] ?? [])));
        $dry = !empty($job['dry_run']);
        $job['plan'] = BranchesReadiness::plan($target, $scopes, !empty($job['by_staff']), $dry);
        $job['dry_run'] = $dry;
        $job['step_idx'] = 0;
        $job['cursor'] = null;
        $job['range_max'] = 0;
        $job['rows'] = [];
        $job['total'] = 0;
        $job['progress'] = 0;
        $job['progress_overall'] = 0;
        LongJob::appendLog($job, t($dry ? 'branches.ready.job.start_preview' : 'branches.ready.job.start_apply', [
            'name' => (string)(BranchesRepository::find($target)['name'] ?? $target),
        ]));
        if ($job['plan'] === []) {
            return self::finish($job);
        }
        return $job;
    }

    /**
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    public static function tick(array $job): array
    {
        $plan = is_array($job['plan'] ?? null) ? $job['plan'] : [];
        $count = count($plan);
        $chunk = max(500, (int)($job['chunk'] ?? 5000));
        $dry = !empty($job['dry_run']);
        $deadline = microtime(true) + max(3.0, (float)($job['tick_seconds'] ?? 20) * 0.7);

        while (microtime(true) < $deadline) {
            $idx = (int)($job['step_idx'] ?? 0);
            if ($idx >= $count) {
                return self::finish($job);
            }
            $step = $plan[$idx];
            if ($job['cursor'] === null) {
                $range = BranchesReadiness::unassignedIdRange((string)$step['table']);
                if ($range === null) {
                    self::closeStep($job, $idx);
                    continue;
                }
                $job['cursor'] = $range[0];
                $job['range_min'] = $range[0];
                $job['range_max'] = $range[1];
            }
            $from = (int)$job['cursor'];
            $to = $from + $chunk - 1;
            $n = BranchesReadiness::runChunk($step, $from, $to, $dry, $dry ? self::earlier($plan, $idx) : []);
            $job['rows'][$idx] = (int)($job['rows'][$idx] ?? 0) + $n;
            $job['total'] = (int)$job['total'] + $n;
            $job['cursor'] = $to + 1;
            if ($job['cursor'] > (int)$job['range_max']) {
                self::closeStep($job, $idx);
            }
            self::progress($job, $count);
        }
        return $job;
    }

    /**
     * @param list<array<string,mixed>> $plan
     * @return list<array{cond:string,cond_params:list<int>}>
     */
    private static function earlier(array $plan, int $idx): array
    {
        $out = [];
        for ($i = 0; $i < $idx; $i++) {
            if ($plan[$i]['scope'] === $plan[$idx]['scope']) {
                $out[] = ['cond' => (string)$plan[$i]['cond'], 'cond_params' => (array)$plan[$i]['cond_params']];
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $job */
    private static function closeStep(array &$job, int $idx): void
    {
        $step = $job['plan'][$idx];
        $n = (int)($job['rows'][$idx] ?? 0);
        if ($n > 0) {
            LongJob::appendLog($job, t('branches.ready.job.step', [
                'scope' => t((string)(BranchesReadiness::scopes()[$step['scope']]['label'] ?? $step['scope'])),
                'step' => t((string)$step['label']),
                'n' => $n,
            ]));
        }
        $job['step_idx'] = $idx + 1;
        $job['cursor'] = null;
        $job['range_max'] = 0;
    }

    /** @param array<string,mixed> $job */
    private static function progress(array &$job, int $count): void
    {
        $idx = (int)$job['step_idx'];
        $frac = 0.0;
        if ($job['cursor'] !== null && (int)$job['range_max'] > 0) {
            $min = (int)($job['range_min'] ?? 0);
            $span = max(1, (int)$job['range_max'] - $min + 1);
            $frac = min(1.0, max(0.0, ((int)$job['cursor'] - $min) / $span));
        }
        $pct = $count > 0 ? (int)floor((($idx + $frac) / $count) * 100) : 100;
        $job['progress'] = min(99, $pct);
        $job['progress_overall'] = $job['progress'];
        $step = $job['plan'][$idx] ?? null;
        if (is_array($step)) {
            $job['message'] = t((string)(BranchesReadiness::scopes()[$step['scope']]['label'] ?? $step['scope']))
                . ' — ' . t((string)$step['label']);
        }
    }

    /**
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    private static function finish(array $job): array
    {
        $dry = !empty($job['dry_run']);
        $steps = [];
        foreach ((array)($job['plan'] ?? []) as $i => $step) {
            $n = (int)($job['rows'][$i] ?? 0);
            if ($n > 0) {
                $steps[] = ['scope' => (string)$step['scope'], 'label' => (string)$step['label'], 'rows' => $n];
            }
        }
        $total = (int)($job['total'] ?? 0);
        $job['status'] = LongJob::STATUS_DONE;
        $job['progress'] = 100;
        $job['progress_overall'] = 100;
        $job['result'] = ['dry_run' => $dry, 'steps' => $steps, 'total' => $total];
        $job['message'] = t($dry ? 'branches.ready.job.done_preview' : 'branches.ready.applied', ['n' => $total]);
        LongJob::appendLog($job, $job['message']);
        unset($job['plan']);
        if (!$dry) {
            BranchesReadiness::clearCache();
        }
        return $job;
    }
}
