<?php
declare(strict_types=1);

/**
 * Heavy checks as a LongJob: one step per tick.
 *
 * Built-in steps: health (Health::run), coverage (AgentCoverage of enabled modules).
 * Modules add their own slow steps through EventBus `advisor.deep_steps`
 * (payload `steps[]` of `['id' => string, 'label' => string, 'run' => callable(): list<array>]`).
 * Result lives in var/advisor/result.json; the page merges it with the cheap live provider pass.
 */
final class AdvisorRecalc
{
    public const TYPE = 'advisor.recalc';

    /** Health checks that a cheap provider already reports (avoid duplicate items). */
    private const HEALTH_SKIP = ['platform.cron_stale', 'platform.agent_token'];

    public static function resultPath(): string
    {
        return base_path('var/advisor/result.json');
    }

    /** @return array{ts:int,items:list<array<string,mixed>>,health:array<string,mixed>,coverage:array<string,mixed>}|null */
    public static function loadResult(): ?array
    {
        $raw = @file_get_contents(self::resultPath());
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['ts'])) {
            return null;
        }
        return [
            'ts' => (int)$data['ts'],
            'items' => AdvisorItems::normalizeList($data['items'] ?? [], 'result.json'),
            'health' => is_array($data['health'] ?? null) ? $data['health'] : [],
            'coverage' => is_array($data['coverage'] ?? null) ? $data['coverage'] : [],
        ];
    }

    /** @param array<string,mixed> $data */
    private static function saveResult(array $data): void
    {
        $dir = dirname(self::resultPath());
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $tmp = self::resultPath() . '.tmp' . getmypid();
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || @file_put_contents($tmp, $json, LOCK_EX) === false) {
            throw new RuntimeException('advisor: cannot write ' . self::resultPath());
        }
        @rename($tmp, self::resultPath());
    }

    /**
     * @return array<string,array{label:string,run:callable}>
     */
    private static function deepSteps(): array
    {
        $payload = EventBus::emit('advisor.deep_steps', ['steps' => []]);
        $out = [];
        foreach (is_array($payload) && is_array($payload['steps'] ?? null) ? $payload['steps'] : [] as $s) {
            if (!is_array($s) || !isset($s['id'], $s['run']) || !is_callable($s['run'])) {
                continue;
            }
            $id = (string)$s['id'];
            if ($id === '' || $id === 'health' || $id === 'coverage') {
                continue;
            }
            $out[$id] = ['label' => (string)($s['label'] ?? $id), 'run' => $s['run']];
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    public static function onStart(array $job, array $opts): array
    {
        $steps = array_merge(['health', 'coverage'], array_keys(self::deepSteps()));
        $job['steps'] = $steps;
        $job['idx'] = 0;
        $job['items'] = [];
        $job['health'] = [];
        $job['coverage'] = [];
        LongJob::appendLog($job, t('advisor.job.start', ['n' => (string)count($steps)]));
        return $job;
    }

    /**
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    public static function tick(array $job): array
    {
        $steps = is_array($job['steps'] ?? null) ? array_values($job['steps']) : [];
        $idx = (int)($job['idx'] ?? 0);
        $total = max(1, count($steps));
        if ($idx < count($steps)) {
            $step = (string)$steps[$idx];
            $items = is_array($job['items'] ?? null) ? $job['items'] : [];
            try {
                if ($step === 'health') {
                    LongJob::appendLog($job, t('advisor.job.step_health'));
                    $r = self::stepHealth();
                    $job['health'] = $r['meta'];
                    $items = array_merge($items, $r['items']);
                } elseif ($step === 'coverage') {
                    LongJob::appendLog($job, t('advisor.job.step_coverage'));
                    $r = self::stepCoverage();
                    $job['coverage'] = $r['meta'];
                    $items = array_merge($items, $r['items']);
                } else {
                    $deep = self::deepSteps();
                    if (isset($deep[$step])) {
                        LongJob::appendLog($job, $deep[$step]['label']);
                        $got = ($deep[$step]['run'])();
                        $items = array_merge($items, AdvisorItems::normalizeList($got, 'deep:' . $step));
                    }
                }
            } catch (Throwable $e) {
                LongJob::appendLog($job, $step . ': ' . $e->getMessage());
            }
            $job['items'] = $items;
            $job['idx'] = ++$idx;
        }
        $job['progress'] = (int)floor(min(1.0, $idx / $total) * 100);
        $job['progress_overall'] = $job['progress'];
        if ($idx >= count($steps)) {
            $final = AdvisorItems::normalizeList($job['items'] ?? [], 'recalc');
            self::saveResult([
                'ts' => time(),
                'items' => $final,
                'health' => $job['health'] ?? [],
                'coverage' => $job['coverage'] ?? [],
            ]);
            $job['status'] = LongJob::STATUS_DONE;
            $job['progress'] = 100;
            $job['progress_overall'] = 100;
            $job['result'] = ['items' => count($final)];
            LongJob::appendLog($job, t('advisor.job.done', ['n' => (string)count($final)]));
        }
        return $job;
    }

    /**
     * @return array{items:list<array<string,mixed>>,meta:array<string,mixed>}
     */
    private static function stepHealth(): array
    {
        $h = Health::run(null);
        $items = [];
        foreach ($h['checks'] ?? [] as $c) {
            $status = (string)($c['status'] ?? '');
            $cid = (string)($c['id'] ?? '');
            if (($status !== 'fail' && $status !== 'degraded') || in_array($cid, self::HEALTH_SKIP, true)) {
                continue;
            }
            $meta = is_array($c['meta'] ?? null) ? $c['meta'] : [];
            $hint = (string)($meta['fixbook'] ?? $meta['runbook'] ?? '');
            $detail = (string)($c['message'] ?? '');
            if ($hint !== '') {
                $detail .= ($detail !== '' ? ' · ' : '') . $hint;
            }
            $items[] = [
                'id' => 'health:' . $cid,
                'owner' => (string)($c['module'] ?? 'core'),
                'severity' => $status === 'fail' ? 'danger' : 'warn',
                'title' => t('advisor.health.item_title', ['check' => $cid]),
                'detail' => $detail,
                'why' => t('advisor.health.why'),
                'risk' => t($status === 'fail' ? 'advisor.health.risk_fail' : 'advisor.health.risk_degraded'),
                'href' => '/modules',
            ];
        }
        $status = (string)($h['status'] ?? 'unknown');
        $summary = is_array($h['summary'] ?? null) ? $h['summary'] : [];
        if ($status === 'ok') {
            $items[] = [
                'id' => 'health:summary',
                'owner' => 'core',
                'severity' => 'ok',
                'title' => t('advisor.health.ok_title', ['n' => (string)(int)($summary['ok'] ?? 0)]),
                'detail' => t('advisor.health.ok_detail'),
                'href' => '/modules',
            ];
        }
        return ['items' => $items, 'meta' => ['status' => $status, 'summary' => $summary]];
    }

    /**
     * Coverage of enabled modules only: a module the user does not run is not worth auditing.
     *
     * @return array{items:list<array<string,mixed>>,meta:array<string,mixed>}
     */
    private static function stepCoverage(): array
    {
        $enabled = [];
        foreach (ModuleManager::all() as $id => $meta) {
            if (ModuleManager::isEnabled((string)$id)) {
                $enabled[] = (string)$id;
            }
        }
        $s = AgentCoverage::summary(base_path(), $enabled);
        $items = [];
        $caveat = t('advisor.coverage.caveat');
        if ($s['new_gaps'] !== []) {
            $lines = [];
            foreach (array_slice($s['new_gaps'], 0, 8, true) as $mod => $gaps) {
                $lines[] = $mod . ': ' . implode(', ', array_slice($gaps, 0, 4));
            }
            $items[] = [
                'id' => 'coverage:gaps',
                'owner' => 'core',
                'severity' => 'warn',
                'title' => t('advisor.coverage.gaps_title', ['n' => (string)count($s['new_gaps'])]),
                'detail' => implode('; ', $lines),
                'why' => t('advisor.coverage.why'),
                'risk' => t('advisor.coverage.risk'),
                'href' => '/modules',
            ];
        }
        if ($s['without_ops'] !== []) {
            $items[] = [
                'id' => 'coverage:no_ops',
                'owner' => 'core',
                'severity' => 'info',
                'title' => t('advisor.coverage.no_ops_title', ['n' => (string)count($s['without_ops'])]),
                'detail' => implode(', ', array_slice($s['without_ops'], 0, 12))
                    . (count($s['without_ops']) > 12 ? '…' : ''),
                'why' => t('advisor.coverage.why'),
                'risk' => t('advisor.coverage.risk'),
                'href' => '/modules',
            ];
        }
        $items[] = [
            'id' => 'coverage:summary',
            'owner' => 'core',
            'severity' => 'ok',
            'title' => t('advisor.coverage.ok_title', [
                'ops' => (string)$s['ops'],
                'modules' => (string)$s['modules'],
            ]),
            'detail' => t('advisor.coverage.ok_detail', [
                'routes' => (string)$s['frozen_routes'],
                'actions' => (string)$s['frozen_actions'],
            ]) . ' ' . $caveat,
            'href' => '/modules',
        ];
        return ['items' => $items, 'meta' => $s];
    }
}
