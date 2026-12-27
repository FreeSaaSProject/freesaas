<?php
declare(strict_types=1);

/** LongJob `memory.import`: overview of an uploaded export, then the import. Stopping keeps the position, a new start continues. */
final class MemImportJob
{
    public const TYPE = 'memory.import';
    /** Rough share of each stage in the progress bar. */
    private const WEIGHT = ['projects' => 0, 'chats' => 45, 'extra' => 1, 'library' => 3, 'works' => 1, 'vectors' => 50];

    public static function register(): void
    {
        LongJob::register(self::TYPE, [
            'module' => 'memory',
            'permission' => 'memory.use',
            'defaults' => ['tick_seconds' => 15],
            'contexts' => ['ui' => ['tick_seconds' => 15], 'cli' => ['tick_seconds' => 60]],
            'agent' => ['mode' => 'tick', 'assistant' => false],
            'on_start' => static fn(array $job): array => ['message' => t('memory.import.stage.scan')] + $job,
            'tick' => [self::class, 'tick'],
        ]);
    }

    /** @param array<string,mixed> $job @return array<string,mixed> */
    public static function tick(array $job): array
    {
        $scope = MemScope::current();
        if ((int)($job['user_id'] ?? 0) !== $scope->ownerId()) {
            throw new RuntimeException(t('memory.err.not_found'));
        }
        $runs = new MemImportRuns($scope);
        $run = $runs->require((int)($job['import_id'] ?? 0));
        $lock = 'mem_import_' . $scope->ownerId();
        $pdo = Database::pdo();
        if ((int)$pdo->query("SELECT GET_LOCK('{$lock}', 0)")->fetchColumn() !== 1) {
            throw new RuntimeException(t('memory.import.err.busy'));
        }
        try {
            $until = microtime(true) + max(5.0, (float)($job['tick_seconds'] ?? 15));

            return $run['status'] === 'scan'
                ? self::scan($job, $scope, $runs, $run, $until)
                : self::import($job, $scope, $runs, $run, $until);
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('{$lock}')");
        }
    }

    /** @param array<string,mixed> $job @param array<string,mixed> $run @return array<string,mixed> */
    private static function scan(array $job, MemScope $scope, MemImportRuns $runs, array $run, float $until): array
    {
        $id = $run['id'];
        $state = $run['state'];
        if (empty($state['known'])) {
            $id = $runs->identify($id, (new MemArchive($runs->file($run)))->hash());
            $run = $runs->require($id);
            $state = ['known' => 1];
            $job['import_id'] = $id;
        }
        $done = (new MemImporter($scope))->scan($runs->file($run), $state, $until);
        $runs->save($id, $done ? 'ready' : 'scan', $state, []);
        $job['message'] = t('memory.import.stage.scan');
        $job['progress_overall'] = $done ? 100 : min(95, 10 + 7 * (int)($state['file'] ?? 0));

        return $done ? self::done($job, $id) : $job;
    }

    /** @param array<string,mixed> $job @param array<string,mixed> $run @return array<string,mixed> */
    private static function import(array $job, MemScope $scope, MemImportRuns $runs, array $run, float $until): array
    {
        $state = $run['state'];
        $stats = $run['stats'];
        $indexing = $run['status'] === 'done' && ($state['stage'] ?? '') === 'vectors';
        if ($run['status'] === 'done' && !$indexing) {
            return self::done($job, $run['id']);
        }
        if (!$indexing && ($run['path'] === '' || !in_array($run['status'], ['ready', 'running'], true))) {
            throw new RuntimeException(t('memory.import.err.no_file'));
        }
        try {
            $done = (new MemImporter($scope))->step($runs->file($run), $run['id'], $state, $stats, $until);
        } finally {
            // Whatever was written before a failure is counted, the next start continues from here.
            $state['peak'] = max((int)($state['peak'] ?? 0), memory_get_peak_usage(true));
            $runs->save($run['id'], $indexing ? 'done' : 'running', $state, $stats);
        }
        if ($done || (!$indexing && $state['stage'] === 'vectors')) {
            // Everything is taken out of the archive: the import is done, only the search index may still be growing.
            $state['finished'] ??= time();
            $state['size'] = (new MemStore($scope))->sizes() + ['files' => (new MemFiles($scope))->stats()];
            $runs->save($run['id'], 'done', $state, $stats);
            $runs->removeFile($run['id']);
        }
        [$job['progress_overall'], $job['progress_detail'], $job['message']] = self::progress($scope, $state, $stats);
        if ($indexing) {
            $job['progress_overall'] = $job['progress_detail'];
        }

        return $done ? self::done($job, $run['id']) : $job;
    }

    /** @param array<string,mixed> $job @return array<string,mixed> */
    private static function done(array $job, int $importId): array
    {
        return ['status' => LongJob::STATUS_DONE, 'progress_overall' => 100, 'progress_detail' => 100, 'result' => ['import_id' => $importId]] + $job;
    }

    /** @param array<string,mixed> $state @param array<string,int> $stats @return array{0:int,1:int,2:string} */
    private static function progress(MemScope $scope, array $state, array $stats): array
    {
        $stage = (string)$state['stage'];
        $total = ['chats' => (int)($state['overview']['chats'] ?? 0) + (int)($state['overview']['empty'] ?? 0), 'library' => count($state['rest'] ?? []), 'works' => (int)($state['overview']['works'] ?? 0)][$stage] ?? 0;
        $now = $stage === 'chats' ? (int)($stats['conversations'] ?? 0) : (int)($state['pos'] ?? 0);
        if ($stage === 'vectors') {
            $s = (new MemStore($scope))->stats();
            [$now, $total] = [$s['vectors'], $s['chunks']];
        }
        $part = $total > 0 ? min(1.0, $now / $total) : 0.0;
        $sum = 0;
        foreach (self::WEIGHT as $k => $w) {
            if ($k === $stage) {
                $sum += $w * $part;
                break;
            }
            $sum += $w;
        }

        return [$stage === 'done' ? 100 : (int)$sum, (int)($part * 100), t('memory.import.stage.' . $stage, ['n' => $now, 'total' => $total])];
    }
}
