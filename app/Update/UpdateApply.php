<?php
declare(strict_types=1);

/** Update engine: apply + progressive jobs + fail/rollback. */
final class UpdateApply
{
    public const JOB_STEPS = [
        'resolve',
        'download',
        'verify',
        'extract',
        'overlay',
        'migrate',
        'health',
        'finalize',
    ];

    /**
     * @return array{ok:bool,results:list,http:int,error?:string}
     */
    public static function apply(?string $target = null, bool $migrate = true, bool $dbBackup = false): array
    {
        $lock = UpdateFs::acquireLock();
        if ($lock === null) {
            return ['ok' => false, 'error' => 'Update already in progress (lock)', 'results' => [], 'http' => 409];
        }
        try {
            $onlyNewer = $target === null || trim((string)$target) === '' || strtolower(trim((string)$target)) === 'all';
            $packages = UpdateCheck::resolvePackages($target, $onlyNewer);
            if ($packages === []) {
                return [
                    'ok' => false,
                    'error' => $onlyNewer
                        ? 'Nothing to apply (no newer packages). Run Check first.'
                        : 'Unknown or empty update target',
                    'results' => [],
                    'http' => 400,
                ];
            }
            $dbBackup = $dbBackup || UpdateConfig::dbBackupBeforeMigrate();
            $results = [];
            $archiveCache = [];
            foreach ($packages as $p) {
                $one = UpdateApply::applyOne($p, $migrate, $archiveCache, $dbBackup);
                $results[] = $one;
                if (empty($one['ok'])) {
                    return ['ok' => false, 'results' => $results, 'http' => 500];
                }
            }
            return ['ok' => true, 'results' => $results, 'http' => 200];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'results' => [], 'http' => 400];
        } finally {
            UpdateFs::releaseLock($lock);
        }
    }

    /**
     * @param array<string,mixed> $source
     * @param array<string,array{zip:string,stage:string}> $archiveCache
     * @return array<string,mixed>
     */
    public static function applyOne(array $source, bool $migrate, array &$archiveCache, bool $dbBackup = false): array
    {
        $id = (string)$source['id'];
        $snapshotId = '';
        $dumpFile = '';
        $failPhase = '';
        try {
            $remote = isset($source['_remote']) && is_array($source['_remote'])
                ? $source['_remote']
                : UpdateGithub::resolveRemoteMeta($source);
            $remote = UpdateGithub::pinCommit($source, $remote);

            $cacheKey = ((string)($source['bundle'] ?? '')) . '|' . ((string)($source['repo'] ?? '')) . '|' . ((string)($remote['ref'] ?? '')) . '|' . ((string)($remote['url'] ?? ''));
            if (!isset($archiveCache[$cacheKey])) {
                UpdateFs::ensureDir(UpdateFs::workDir());
                $stamp = gmdate('YmdHis') . '-' . substr(sha1($cacheKey), 0, 8);
                $zipPath = UpdateFs::workDir() . '/' . $stamp . '.zip';
                $stageDir = UpdateFs::workDir() . '/' . $stamp . '-stage';
                UpdateGithub::downloadFile((string)$remote['url'], $zipPath, (string)$source['token']);
                $sha = strtolower((string)($remote['sha256'] ?? ''));
                $got = hash_file('sha256', $zipPath);
                if ($sha !== '') {
                    if (!is_string($got) || !hash_equals($sha, strtolower($got))) {
                        throw new RuntimeException('SHA-256 mismatch for ' . $id);
                    }
                } elseif ($sha === '' && (string)($source['provider'] ?? 'github') === 'http') {
                    throw new RuntimeException('SHA-256 required for http source ' . $id);
                }
                UpdateOverlay::extractZip($zipPath, $stageDir);
                $archiveCache[$cacheKey] = ['zip' => $zipPath, 'stage' => $stageDir, 'sha256' => is_string($got) ? $got : ''];
            }
            $stageDir = $archiveCache[$cacheKey]['stage'];
            $remote['archive_sha256'] = (string)($archiveCache[$cacheKey]['sha256'] ?? '');
            $payloadRoot = UpdateOverlay::findPayloadRoot(
                $stageDir,
                (string)($source['path_prefix'] ?? ''),
                (string)$source['kind'],
                $id
            );
            $kind = (string)$source['kind'];
            $bundle = (string)($source['bundle'] ?? '');
            $remote['version'] = self::assertPayloadVersion($payloadRoot, $kind, $id, $source, $remote);
            $plan = UpdateOverlay::plan($payloadRoot, $kind, $id, $bundle, $source);
            // Authenticity gate: in enforce mode this throws before a single file is touched.
            $trust = UpdateTrust::guard(UpdateOverlay::unwrapSingleTopDir($stageDir), $payloadRoot, $plan, $id);
            $remote['trust'] = UpdateTrust::summary($trust);
            $snap = UpdateRollback::snapshotBeforeOverlay(
                UpdateOverlay::writePaths($plan),
                $id,
                UpdateOverlay::conflictPaths($plan)
            );
            $snapshotId = (string)$snap['id'];

            $failPhase = 'overlay';
            $overlay = UpdateOverlay::execute($plan, $id, (string)$remote['version']);
            $copied = $overlay['copied'];

            if ($migrate && $dbBackup) {
                $dump = AgentOps::dbDump('update-pre-' . $id);
                if (empty($dump['ok'])) {
                    throw new RuntimeException((string)($dump['error'] ?? 'DB dump failed before migrate'));
                }
                $dumpFile = self::dumpFileFromResult($dump);
            }

            if ($migrate && $kind !== 'theme') {
                $failPhase = 'migrate';
                $mig = $kind === 'module'
                    ? AgentOps::migrateRun($id)
                    : AgentOps::migrateRun(null);
                if (empty($mig['ok'])) {
                    throw new RuntimeException((string)($mig['error'] ?? 'Migration failed for ' . $id));
                }
            } else {
                $mig = ['ok' => true, 'skipped' => true];
            }

            $failPhase = 'health';
            try {
                $health = AgentOps::health($kind === 'module' ? $id : null);
            } catch (Throwable $e) {
                $health = ['ok' => false, 'error' => $e->getMessage()];
            }
            if (empty($health['ok'])) {
                throw new RuntimeException((string)($health['error'] ?? 'Health check failed after update'));
            }

            self::recordApplied($id, $kind, $remote);
            UpdateCheck::refreshCheckAfterApply($id, $kind, $bundle);

            return [
                'ok' => true,
                'id' => $id,
                'kind' => $kind,
                'version' => (string)$remote['version'],
                'files_copied' => $copied,
                'migrate' => $mig,
                'health' => $health,
                'snapshot_id' => $snapshotId,
                'db_backup' => $dbBackup,
                'dump' => $dumpFile !== '' ? $dumpFile : null,
                'trust' => $remote['trust'] ?? null,
            ] + self::overlayReport($overlay);
        } catch (Throwable $e) {
            return self::failApply($id, (string)($source['kind'] ?? 'module'), $e->getMessage(), $snapshotId, $dumpFile, $failPhase, $dbBackup);
        }
    }

    /**
     * The archive must contain the version Check promised; a stale CDN/API snapshot must not be
     * installed and then reported as the new version. Runs before any file is written.
     * Returns the version to record (payload wins when catalog_install tolerates lag).
     *
     * @param array<string,mixed> $source
     * @param array<string,mixed> $remote
     */
    private static function assertPayloadVersion(string $payloadRoot, string $kind, string $id, array $source, array $remote): string
    {
        $want = trim((string)($remote['version'] ?? ''));
        $got = UpdateVersions::payloadVersion($payloadRoot, $kind);
        if ((string)($source['provider'] ?? 'github') !== 'github') {
            return $got !== '' ? $got : $want;
        }
        if ($want === '' || $got === '' || $got === $want) {
            return $got !== '' ? $got : $want;
        }
        // Install from modules-catalog may lag the branch tip — trust the zip we downloaded.
        if (!empty($source['catalog_install']) && $got !== '') {
            return $got;
        }
        // Contents API can lag behind the zipball of the same commit (report older version).
        // If the archive is newer, trust the zip; refuse only when the zip is older (stale CDN).
        if ($got !== '' && UpdateVersions::isNewer($got, $want)) {
            return $got;
        }
        throw new RuntimeException(sprintf(
            'Downloaded archive for %s contains version %s, expected %s (GitHub cache lag%s). Nothing was installed — run Check again and retry in a minute.',
            $id,
            $got,
            $want,
            !empty($remote['commit']) ? ', commit ' . substr((string)$remote['commit'], 0, 12) : ''
        ));
    }

    /** @param array<string,mixed> $remote */
    private static function recordApplied(string $id, string $kind, array $remote): void
    {
        $state = UpdateFs::readState();
        $entry = [
            'version' => (string)($remote['version'] ?? ''),
            'applied_at' => gmdate('c'),
            'ok' => true,
            'ref' => $remote['ref'] ?? null,
            'commit' => $remote['commit'] ?? null,
            'archive_sha256' => ($remote['archive_sha256'] ?? '') !== '' ? $remote['archive_sha256'] : null,
            'signed' => $remote['trust'] ?? null,
        ];
        if ($kind === 'core') {
            $state['core'] = $entry;
        } elseif ($kind === 'theme') {
            if (!isset($state['themes']) || !is_array($state['themes'])) {
                $state['themes'] = [];
            }
            $state['themes'][(string)UpdateVersions::themeIdOf($id)] = $entry;
        } else {
            if (!isset($state['modules']) || !is_array($state['modules'])) {
                $state['modules'] = [];
            }
            $state['modules'][$id] = $entry;
        }
        UpdateFs::writeState($state);
    }

    /**
     * @param array<string,mixed> $overlay from UpdateOverlay::execute
     * @return array<string,mixed>
     */
    private static function overlayReport(array $overlay): array
    {
        return [
            'conflicts' => array_values((array)($overlay['conflicts'] ?? [])),
            'kept_local' => count((array)($overlay['kept'] ?? [])),
            'unverified_count' => (int)($overlay['unverified'] ?? 0),
            'skipped_frozen' => array_values((array)($overlay['skipped_frozen'] ?? [])),
            'skipped_new_modules' => array_values((array)($overlay['skipped_new_modules'] ?? [])),
        ];
    }

    /**
     * Restore files (always if snapshot); restore DB only if migrate failed and dump exists.
     *
     * @return array<string,mixed>
     */
    public static function failApply(
        string $id,
        string $kind,
        string $error,
        string $snapshotId,
        string $dumpFile,
        string $failPhase,
        bool $dbBackup
    ): array {
        $rolledBack = false;
        $dbRestored = false;
        $needsManualDb = false;
        $restoreError = '';

        if ($snapshotId !== '') {
            $r = UpdateRollback::restore($snapshotId);
            $rolledBack = !empty($r['ok']);
            if (!$rolledBack) {
                $restoreError = (string)($r['error'] ?? 'file restore failed');
            }
        }

        if ($failPhase === 'migrate' && $dbBackup && $dumpFile !== '') {
            $dr = AgentOps::dbRestore($dumpFile);
            $dbRestored = !empty($dr['ok']);
            if (!$dbRestored) {
                $restoreError = trim($restoreError . ' ' . (string)($dr['error'] ?? 'db restore failed'));
            }
        } elseif ($failPhase === 'migrate' && !$dbBackup) {
            $needsManualDb = true;
        } elseif ($failPhase === 'health') {
            // Migrations may already be applied; do not auto-restore DB.
            $needsManualDb = true;
        }

        $msg = $error;
        if ($rolledBack) {
            $msg .= ' (files rolled back)';
        }
        if ($dbRestored) {
            $msg .= ' (DB restored from pre-migrate dump)';
        }
        if ($needsManualDb && !$dbRestored) {
            $msg .= ' (schema may be partially applied — review DB / enable db_backup next time)';
        }
        if ($restoreError !== '') {
            $msg .= ' [restore: ' . $restoreError . ']';
        }

        return [
            'ok' => false,
            'id' => $id,
            'kind' => $kind,
            'error' => $msg,
            'rolled_back' => $rolledBack,
            'snapshot_id' => $snapshotId !== '' ? $snapshotId : null,
            'db_backup' => $dbBackup,
            'db_restored' => $dbRestored,
            'needs_manual_db_review' => $needsManualDb,
            'fail_phase' => $failPhase,
            'dump' => $dumpFile !== '' ? $dumpFile : null,
        ];
    }

    /** @return array<string,mixed> */
    public static function jobStart(?string $target = null, bool $migrate = true, bool $dbBackup = false): array
    {
        $onlyNewer = $target === null || trim((string)$target) === '' || strtolower(trim((string)$target)) === 'all';
        $packages = UpdateCheck::resolvePackages($target, $onlyNewer);
        if ($packages === []) {
            throw new RuntimeException(t('updates.job.nothing'));
        }
        $id = bin2hex(random_bytes(8));
        $job = [
            'id' => $id,
            'status' => 'running',
            'progress' => 0,
            'message' => t('updates.job.starting'),
            'step' => 'resolve',
            'target_index' => 0,
            'targets' => $packages,
            'migrate' => $migrate,
            'db_backup' => $dbBackup || UpdateConfig::dbBackupBeforeMigrate(),
            'results' => [],
            'work' => null,
            'archives' => [],
            'error' => '',
            'created_at' => time(),
            'updated_at' => time(),
        ];
        UpdateApply::jobSave($job);
        return $job;
    }

    /** @return array<string,mixed> */
    public static function jobGet(string $id): array
    {
        $path = UpdateApply::jobPath($id);
        if (!is_file($path)) {
            throw new RuntimeException('Unknown update job');
        }
        $data = json_decode((string)@file_get_contents($path), true);
        if (!is_array($data)) {
            throw new RuntimeException('Corrupt update job');
        }
        return $data;
    }

    /** @return array<string,mixed> */
    public static function jobPublic(array $job): array
    {
        $targets = is_array($job['targets'] ?? null) ? $job['targets'] : [];
        $ti = (int)($job['target_index'] ?? 0);
        $cur = $targets[$ti] ?? null;
        $curId = is_array($cur) ? (string)($cur['id'] ?? '') : '';
        $found = [];
        $conflicts = 0;
        $results = is_array($job['results'] ?? null) ? $job['results'] : [];
        foreach ($results as $row) {
            if (is_array($row)) {
                $conflicts += count((array)($row['conflicts'] ?? []));
            }
            if (!is_array($row) || empty($row['update_available'])) {
                continue;
            }
            $fid = (string)($row['id'] ?? '');
            $found[] = [
                'id' => $fid,
                'label' => (string)($row['label'] ?? UpdateVersions::packageLabel($fid)),
                'local_version' => (string)($row['local_version'] ?? ''),
                'remote_version' => (string)($row['remote_version'] ?? ''),
            ];
        }
        $checkErrors = is_array($job['check_errors'] ?? null)
            ? $job['check_errors']
            : UpdateCheck::hardCheckErrors($results);
        return [
            'id' => (string)($job['id'] ?? ''),
            'kind' => (string)($job['kind'] ?? 'apply'),
            'status' => (string)($job['status'] ?? ''),
            'progress' => (int)($job['progress'] ?? 0),
            'message' => (string)($job['message'] ?? ''),
            'step' => (string)($job['step'] ?? ''),
            'target' => $curId,
            'target_label' => $curId !== '' ? UpdateVersions::packageLabel($curId) : '',
            'target_index' => $ti,
            'targets_total' => count($targets),
            'error' => (string)($job['error'] ?? ''),
            'results' => $results,
            'found' => $found,
            'found_count' => count($found),
            'check_errors' => $checkErrors,
            'check_errors_count' => count($checkErrors),
            'last_check' => $job['last_check'] ?? null,
            'rolled_back' => !empty($job['rolled_back']),
            'needs_manual_db_review' => !empty($job['needs_manual_db_review']),
            'conflicts_count' => $conflicts,
        ];
    }

    /** @return array<string,mixed> */
    public static function jobCancel(string $id): array
    {
        $job = UpdateApply::jobGet($id);
        if (($job['status'] ?? '') === 'running') {
            $job['status'] = 'cancelled';
            $job['message'] = t('updates.job.cancelled');
            $job['updated_at'] = time();
            UpdateApply::jobCleanupArchives($job);
            UpdateApply::jobSave($job);
        }
        return $job;
    }

    /** @return array<string,mixed> */
    public static function jobTick(string $id): array
    {
        $job = UpdateApply::jobGet($id);
        if (($job['status'] ?? '') !== 'running') {
            return $job;
        }
        $lock = UpdateFs::acquireLock();
        if ($lock === null) {
            $job['message'] = t('updates.job.waiting_lock');
            $job['updated_at'] = time();
            UpdateApply::jobSave($job);
            return $job;
        }
        try {
            $targets = is_array($job['targets'] ?? null) ? $job['targets'] : [];
            $ti = (int)($job['target_index'] ?? 0);
            if ($ti >= count($targets)) {
                $job['status'] = 'done';
                $job['progress'] = 100;
                $job['message'] = t('updates.job.done');
                UpdateApply::jobCleanupArchives($job);
                $job['updated_at'] = time();
                UpdateApply::jobSave($job);
                return $job;
            }
            $source = $targets[$ti];
            $sid = (string)($source['id'] ?? '');
            $step = (string)($job['step'] ?? 'resolve');
            $work = is_array($job['work'] ?? null) ? $job['work'] : [];
            $archives = is_array($job['archives'] ?? null) ? $job['archives'] : [];
            $dbBackup = !empty($job['db_backup']);

            if ($step === 'resolve') {
                $job['message'] = t('updates.job.step_resolve', ['id' => $sid]);
                $remote = UpdateGithub::pinCommit($source, UpdateGithub::resolveRemoteMeta($source));
                $cacheKey = ((string)($source['bundle'] ?? '')) . '|' . ((string)($source['repo'] ?? '')) . '|' . ((string)($remote['ref'] ?? '')) . '|' . ((string)$remote['url']);
                $work = ['remote' => $remote, 'cache_key' => $cacheKey, 'copied' => 0, 'fail_phase' => ''];
                $job['work'] = $work;
                $job['step'] = isset($archives[$cacheKey]) ? 'overlay' : 'download';
            } elseif ($step === 'download') {
                $job['message'] = t('updates.job.step_download', ['id' => $sid]);
                UpdateFs::ensureDir(UpdateFs::workDir());
                $stamp = gmdate('YmdHis') . '-' . substr(sha1((string)$work['cache_key']), 0, 8);
                $zipPath = UpdateFs::workDir() . '/' . $stamp . '.zip';
                $stageDir = UpdateFs::workDir() . '/' . $stamp . '-stage';
                UpdateGithub::downloadFile((string)$work['remote']['url'], $zipPath, (string)$source['token']);
                $work['zip'] = $zipPath;
                $work['stage'] = $stageDir;
                $job['work'] = $work;
                $job['step'] = 'verify';
            } elseif ($step === 'verify') {
                $job['message'] = t('updates.job.step_verify', ['id' => $sid]);
                $sha = strtolower((string)($work['remote']['sha256'] ?? ''));
                $got = !empty($work['zip']) ? hash_file('sha256', (string)$work['zip']) : false;
                if (is_string($got)) {
                    $work['remote']['archive_sha256'] = $got;
                    $job['work'] = $work;
                }
                if ($sha !== '' && !empty($work['zip'])) {
                    if (!is_string($got) || !hash_equals($sha, strtolower($got))) {
                        throw new RuntimeException('SHA-256 mismatch for ' . $sid);
                    }
                } elseif ($sha === '' && (string)($source['provider'] ?? 'github') === 'http') {
                    throw new RuntimeException('SHA-256 required for http source ' . $sid);
                }
                $job['step'] = 'extract';
            } elseif ($step === 'extract') {
                $job['message'] = t('updates.job.step_extract', ['id' => $sid]);
                UpdateOverlay::extractZip((string)$work['zip'], (string)$work['stage']);
                $archives[(string)$work['cache_key']] = [
                    'zip' => (string)$work['zip'],
                    'stage' => (string)$work['stage'],
                ];
                $job['archives'] = $archives;
                $job['step'] = 'overlay';
            } elseif ($step === 'overlay') {
                $job['message'] = t('updates.job.step_overlay', ['id' => $sid]);
                $key = (string)($work['cache_key'] ?? '');
                $stage = (string)(($archives[$key]['stage'] ?? $work['stage'] ?? ''));
                $payloadRoot = UpdateOverlay::findPayloadRoot(
                    $stage,
                    (string)($source['path_prefix'] ?? ''),
                    (string)$source['kind'],
                    $sid
                );
                $remoteWork = is_array($work['remote'] ?? null) ? $work['remote'] : [];
                $remoteWork['version'] = self::assertPayloadVersion(
                    $payloadRoot,
                    (string)$source['kind'],
                    $sid,
                    $source,
                    $remoteWork
                );
                $work['remote'] = $remoteWork;
                $plan = UpdateOverlay::plan(
                    $payloadRoot,
                    (string)$source['kind'],
                    $sid,
                    (string)($source['bundle'] ?? ''),
                    $source
                );
                // Authenticity gate: in enforce mode this throws before a single file is touched.
                $trust = UpdateTrust::guard(UpdateOverlay::unwrapSingleTopDir($stage), $payloadRoot, $plan, $sid);
                $work['remote']['trust'] = UpdateTrust::summary($trust);
                $snap = UpdateRollback::snapshotBeforeOverlay(
                    UpdateOverlay::writePaths($plan),
                    $sid,
                    UpdateOverlay::conflictPaths($plan)
                );
                $work['snapshot_id'] = (string)$snap['id'];
                $work['fail_phase'] = 'overlay';
                // Persist before overlay — catch uses $job['work'], not local $work.
                $job['work'] = $work;
                $overlay = UpdateOverlay::execute($plan, $sid, (string)($work['remote']['version'] ?? ''));
                $work['copied'] = $overlay['copied'];
                $work['overlay'] = self::overlayReport($overlay);
                $job['work'] = $work;
                if ((string)$source['kind'] === 'theme') {
                    $job['step'] = 'health'; // themes ship no migrations
                } elseif (!empty($job['migrate']) && $dbBackup) {
                    $job['step'] = 'migrate'; // dump happens at start of migrate step
                } else {
                    $job['step'] = !empty($job['migrate']) ? 'migrate' : 'health';
                }
            } elseif ($step === 'migrate') {
                $job['message'] = t('updates.job.step_migrate', ['id' => $sid]);
                $work['fail_phase'] = 'migrate';
                $job['work'] = $work;
                if ($dbBackup && empty($work['dump_file'])) {
                    $dump = AgentOps::dbDump('update-pre-' . $sid);
                    if (empty($dump['ok'])) {
                        throw new RuntimeException((string)($dump['error'] ?? 'DB dump failed before migrate'));
                    }
                    $work['dump_file'] = self::dumpFileFromResult($dump);
                    $job['work'] = $work;
                }
                $mig = $source['kind'] === 'module'
                    ? AgentOps::migrateRun($sid)
                    : AgentOps::migrateRun(null);
                $work['migrate'] = $mig;
                $job['work'] = $work;
                if (empty($mig['ok'])) {
                    throw new RuntimeException((string)($mig['error'] ?? 'Migration failed for ' . $sid));
                }
                $job['step'] = 'health';
            } elseif ($step === 'health') {
                $job['message'] = t('updates.job.step_health', ['id' => $sid]);
                $work['fail_phase'] = 'health';
                $job['work'] = $work;
                try {
                    $health = AgentOps::health($source['kind'] === 'module' ? $sid : null);
                } catch (Throwable $e) {
                    $health = ['ok' => false, 'error' => $e->getMessage()];
                }
                $work['health'] = $health;
                $job['work'] = $work;
                if (empty($health['ok'])) {
                    throw new RuntimeException((string)($health['error'] ?? 'Health check failed after update'));
                }
                $job['step'] = 'finalize';
            } elseif ($step === 'finalize') {
                $job['message'] = t('updates.job.step_finalize', ['id' => $sid]);
                $remote = is_array($work['remote'] ?? null) ? $work['remote'] : [];
                $mig = $work['migrate'] ?? ['ok' => true, 'skipped' => true];
                $health = $work['health'] ?? ['ok' => true, 'skipped' => true];
                self::recordApplied($sid, (string)($source['kind'] ?? 'module'), $remote);
                UpdateCheck::refreshCheckAfterApply(
                    $sid,
                    (string)($source['kind'] ?? 'module'),
                    (string)($source['bundle'] ?? '')
                );
                $job['results'][] = [
                    'ok' => true,
                    'id' => $sid,
                    'kind' => $source['kind'],
                    'version' => (string)($remote['version'] ?? ''),
                    'files_copied' => (int)($work['copied'] ?? 0),
                    'migrate' => $mig,
                    'health' => $health,
                    'snapshot_id' => $work['snapshot_id'] ?? null,
                    'db_backup' => $dbBackup,
                    'trust' => $remote['trust'] ?? null,
                ] + (is_array($work['overlay'] ?? null) ? $work['overlay'] : []);
                $job['work'] = null;
                $job['target_index'] = $ti + 1;
                $job['step'] = 'resolve';
            } else {
                $job['step'] = 'resolve';
            }

            $nTargets = max(1, count($targets));
            $si = array_search((string)$job['step'], UpdateApply::JOB_STEPS, true);
            if ($si === false) {
                $si = 0;
            }
            $doneTargets = (int)$job['target_index'];
            $frac = ($doneTargets + (($si + 1) / max(1, count(UpdateApply::JOB_STEPS)))) / $nTargets;
            if ($doneTargets >= $nTargets) {
                $job['status'] = 'done';
                $job['progress'] = 100;
                $job['message'] = t('updates.job.done');
                UpdateApply::jobCleanupArchives($job);
            } else {
                $job['progress'] = (int)min(99, floor($frac * 100));
            }
            $job['updated_at'] = time();
            UpdateApply::jobSave($job);
            return $job;
        } catch (Throwable $e) {
            $work = is_array($job['work'] ?? null) ? $job['work'] : [];
            $fail = self::failApply(
                (string)(($job['targets'][(int)($job['target_index'] ?? 0)]['id'] ?? '')),
                (string)(($job['targets'][(int)($job['target_index'] ?? 0)]['kind'] ?? 'module')),
                $e->getMessage(),
                (string)($work['snapshot_id'] ?? ''),
                (string)($work['dump_file'] ?? ''),
                (string)($work['fail_phase'] ?? ''),
                !empty($job['db_backup'])
            );
            $job['status'] = 'error';
            $job['error'] = (string)($fail['error'] ?? $e->getMessage());
            $job['message'] = $job['error'];
            $job['rolled_back'] = !empty($fail['rolled_back']);
            $job['needs_manual_db_review'] = !empty($fail['needs_manual_db_review']);
            $job['results'][] = $fail;
            $job['updated_at'] = time();
            UpdateApply::jobCleanupArchives($job);
            UpdateApply::jobSave($job);
            return $job;
        } finally {
            UpdateFs::releaseLock($lock);
        }
    }

    /** @param array<string,mixed> $dumpResult from AgentOps::dbDump */
    private static function dumpFileFromResult(array $dumpResult): string
    {
        $d = $dumpResult['dump'] ?? null;
        if (is_string($d) && $d !== '') {
            return $d;
        }
        if (!is_array($d)) {
            return '';
        }
        foreach (['path', 'file', 'filename', 'name'] as $k) {
            $v = trim((string)($d[$k] ?? ''));
            if ($v !== '') {
                return $v;
            }
        }
        return '';
    }

    public static function jobPath(string $id): string
    {
        $id = preg_replace('/[^a-f0-9]/i', '', $id) ?? '';
        if ($id === '') {
            throw new InvalidArgumentException('Bad job id');
        }
        return UpdateFs::workDir() . '/job-' . $id . '.json';
    }

    /** @param array<string,mixed> $job */
    public static function jobSave(array $job): void
    {
        UpdateFs::ensureDir(UpdateFs::workDir());
        $path = UpdateApply::jobPath((string)$job['id']);
        $json = json_encode($job, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || @file_put_contents($path, $json . "\n") === false) {
            throw new RuntimeException('Cannot write update job');
        }
    }

    /** @param array<string,mixed> $job */
    public static function jobCleanupArchives(array &$job): void
    {
        $archives = is_array($job['archives'] ?? null) ? $job['archives'] : [];
        foreach ($archives as $a) {
            if (!is_array($a)) {
                continue;
            }
            if (!empty($a['zip'])) {
                @unlink((string)$a['zip']);
            }
            if (!empty($a['stage'])) {
                UpdateFs::rmTree((string)$a['stage']);
            }
        }
        $job['archives'] = [];
        $work = is_array($job['work'] ?? null) ? $job['work'] : null;
        if ($work !== null) {
            if (!empty($work['zip'])) {
                @unlink((string)$work['zip']);
            }
            if (!empty($work['stage'])) {
                UpdateFs::rmTree((string)$work['stage']);
            }
            $job['work'] = null;
        }
    }
}
