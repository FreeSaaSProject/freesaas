<?php
declare(strict_types=1);

/**
 * Install-tree disk inventory: sync snapshot of known roots + LongJob deep scan.
 * Read-only — no deletes. Paths stay under base_path().
 */
final class DiskUsage
{
    public const LONGJOB_TYPE = 'core.disk_scan';

    private const SNAPSHOT_BUDGET_SEC = 2.5;
    private const SNAPSHOT_MAX_FILES_PER_ROOT = 8000;
    private const DEEP_TICK_SEC = 20.0;
    private const DEEP_MAX_FILES_PER_TICK = 25000;
    private const DEEP_TOP_FILES = 25;

    /**
     * Cheap volume + directory breakdown for UI / CLI / agent.
     *
     * @return array{
     *   ok:bool,
     *   checked_at:int,
     *   volume:array{path:string,free_bytes:?int,total_bytes:?int,used_bytes:?int,free_pct:?int},
     *   db_bytes:int,
     *   entries:list<array<string,mixed>>,
     *   truncated:bool,
     *   elapsed_ms:int
     * }
     */
    public static function snapshot(): array
    {
        $t0 = microtime(true);
        $base = self::base();
        $free = @disk_free_space($base);
        $total = @disk_total_space($base);
        $freeBytes = is_int($free) || is_float($free) ? (int)$free : null;
        $totalBytes = is_int($total) || is_float($total) ? (int)$total : null;
        $usedBytes = ($freeBytes !== null && $totalBytes !== null && $totalBytes >= $freeBytes)
            ? ($totalBytes - $freeBytes)
            : null;
        $freePct = ($freeBytes !== null && $totalBytes !== null && $totalBytes > 0)
            ? (int)floor($freeBytes / $totalBytes * 100)
            : null;

        $deadline = $t0 + self::SNAPSHOT_BUDGET_SEC;
        $roots = self::catalogRoots();
        $entries = [];
        $anyTrunc = false;
        $budgetLeft = true;

        foreach ($roots as $root) {
            if (microtime(true) >= $deadline) {
                $budgetLeft = false;
                $anyTrunc = true;
                break;
            }
            $abs = (string)($root['path'] ?? '');
            if ($abs === '' || !file_exists($abs)) {
                continue;
            }
            $maxFiles = self::SNAPSHOT_MAX_FILES_PER_ROOT;
            $meas = self::measurePath($abs, $deadline, $maxFiles);
            if (!empty($meas['truncated'])) {
                $anyTrunc = true;
            }
            $rel = self::relPath($abs);
            $entries[] = self::entryRow($rel, $abs, $meas, $root);
        }

        // First-level children of install root + unknown var/* (catch surprise growth).
        // Skip re-walking aggregate parents already covered by catalog children (esp. var/).
        if ($budgetLeft) {
            foreach (self::firstLevelExtras($roots) as $extraAbs) {
                if (microtime(true) >= $deadline) {
                    $anyTrunc = true;
                    break;
                }
                $meas = self::measurePath($extraAbs, $deadline, self::SNAPSHOT_MAX_FILES_PER_ROOT);
                if (!empty($meas['truncated'])) {
                    $anyTrunc = true;
                }
                $rel = self::relPath($extraAbs);
                $entries[] = self::entryRow($rel, $extraAbs, $meas, self::hintForRel($rel));
            }
        }

        // Synthetic var/ total from measured children (no second full walk).
        $varAbs = self::normPath(self::base() . '/var');
        if (is_dir($varAbs)) {
            $varBytes = 0;
            $varFiles = 0;
            $varTrunc = false;
            $haveChild = false;
            foreach ($entries as $e) {
                $p = (string)($e['path'] ?? '');
                if ($p === 'var' || strpos($p, 'var/') !== 0) {
                    continue;
                }
                // Only direct children contribute to the rollup.
                if (strpos(substr($p, 4), '/') !== false) {
                    continue;
                }
                $haveChild = true;
                $varBytes += (int)($e['bytes'] ?? 0);
                $varFiles += (int)($e['files'] ?? 0);
                if (!empty($e['truncated'])) {
                    $varTrunc = true;
                }
            }
            if ($haveChild) {
                $entries[] = self::entryRow('var', $varAbs, [
                    'bytes' => $varBytes,
                    'files' => $varFiles,
                    'truncated' => $varTrunc,
                    'error' => '',
                ], [
                    'id' => 'var',
                    'label_key' => 'core.disk.root.var_total',
                    'hint_key' => 'core.disk.hint.var_total',
                    'hint_href' => '',
                ]);
            }
        }

        usort($entries, static function (array $a, array $b): int {
            return ((int)($b['bytes'] ?? 0)) <=> ((int)($a['bytes'] ?? 0));
        });

        $elapsedMs = (int)round((microtime(true) - $t0) * 1000);

        return [
            'ok' => true,
            'checked_at' => time(),
            'volume' => [
                'path' => $base,
                'free_bytes' => $freeBytes,
                'total_bytes' => $totalBytes,
                'used_bytes' => $usedBytes,
                'free_pct' => $freePct,
            ],
            'db_bytes' => self::estimateDbBytes(),
            'entries' => $entries,
            'truncated' => $anyTrunc,
            'elapsed_ms' => $elapsedMs,
        ];
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    public static function onStart(array $job, array $opts): array
    {
        unset($opts);
        $raw = trim((string)($job['root'] ?? ''));
        if ($raw === '') {
            $raw = 'var';
        }
        $abs = self::resolveUnderBase($raw);
        if ($abs === null || !is_dir($abs)) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = t('core.disk.err.bad_root');
            $job['message'] = $job['error'];
            return $job;
        }

        $children = [];
        $dh = @opendir($abs);
        if ($dh === false) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = t('core.disk.err.unreadable', ['path' => self::relPath($abs)]);
            $job['message'] = $job['error'];
            return $job;
        }
        while (($name = readdir($dh)) !== false) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $child = $abs . DIRECTORY_SEPARATOR . $name;
            $children[] = [
                'name' => $name,
                'path' => $child,
                'rel' => self::relPath($child),
                'is_dir' => is_dir($child),
                'bytes' => 0,
                'files' => 0,
                'truncated' => false,
                'error' => '',
                'done' => false,
            ];
        }
        closedir($dh);
        usort($children, static fn (array $a, array $b): int => strcmp((string)$a['name'], (string)$b['name']));

        $job['root'] = self::relPath($abs);
        $job['root_abs'] = $abs;
        $job['children'] = $children;
        $job['index'] = 0;
        $job['scanned_files'] = 0;
        $job['bytes'] = 0;
        $job['top_files'] = [];
        $job['progress'] = 0;
        $job['progress_overall'] = 0;
        $job['message'] = t('core.disk.longjob.start', [
            'path' => $job['root'],
            'n' => (string)count($children),
        ]);
        LongJob::appendLog($job, $job['message']);

        if ($children === []) {
            return self::finishDeep($job);
        }
        return $job;
    }

    /**
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    public static function tick(array $job): array
    {
        $children = is_array($job['children'] ?? null) ? $job['children'] : [];
        $index = (int)($job['index'] ?? 0);
        $total = count($children);
        if ($index >= $total) {
            return self::finishDeep($job);
        }

        $deadline = microtime(true) + self::DEEP_TICK_SEC;
        $filesBudget = self::DEEP_MAX_FILES_PER_TICK;
        $top = is_array($job['top_files'] ?? null) ? $job['top_files'] : [];

        while ($index < $total && microtime(true) < $deadline && $filesBudget > 0) {
            $child = is_array($children[$index] ?? null) ? $children[$index] : null;
            if ($child === null) {
                $index++;
                continue;
            }
            if (!empty($child['done'])) {
                $index++;
                continue;
            }

            $path = (string)($child['path'] ?? '');
            if ($path === '' || !file_exists($path)) {
                $child['done'] = true;
                $child['error'] = 'missing';
                $children[$index] = $child;
                $index++;
                continue;
            }

            if (empty($child['is_dir'])) {
                $sz = @filesize($path);
                $bytes = is_int($sz) || is_float($sz) ? (int)$sz : 0;
                $child['bytes'] = $bytes;
                $child['files'] = 1;
                $child['done'] = true;
                $job['bytes'] = (int)($job['bytes'] ?? 0) + $bytes;
                $job['scanned_files'] = (int)($job['scanned_files'] ?? 0) + 1;
                $top = self::considerTopFile($top, self::relPath($path), $bytes);
                $filesBudget--;
                $children[$index] = $child;
                $index++;
                continue;
            }

            // Resume partial dir walk via stack in child state.
            $stack = is_array($child['stack'] ?? null) ? $child['stack'] : [$path];
            $bytes = (int)($child['bytes'] ?? 0);
            $files = (int)($child['files'] ?? 0);
            $trunc = !empty($child['truncated']);
            $error = (string)($child['error'] ?? '');

            while ($stack !== [] && microtime(true) < $deadline && $filesBudget > 0) {
                $cur = (string)array_pop($stack);
                if ($cur === '' || !is_dir($cur)) {
                    continue;
                }
                $dh = @opendir($cur);
                if ($dh === false) {
                    $error = 'unreadable';
                    $trunc = true;
                    continue;
                }
                while (($name = readdir($dh)) !== false) {
                    if ($name === '.' || $name === '..') {
                        continue;
                    }
                    if (microtime(true) >= $deadline || $filesBudget <= 0) {
                        $stack[] = $cur;
                        // Put remaining sibling scan back: reopen later from stack marker — simplify by truncating.
                        $trunc = true;
                        break;
                    }
                    $full = $cur . DIRECTORY_SEPARATOR . $name;
                    if (is_dir($full) && !is_link($full)) {
                        $stack[] = $full;
                        continue;
                    }
                    if (is_link($full)) {
                        continue;
                    }
                    $sz = @filesize($full);
                    $fb = is_int($sz) || is_float($sz) ? (int)$sz : 0;
                    $bytes += $fb;
                    $files++;
                    $filesBudget--;
                    $top = self::considerTopFile($top, self::relPath($full), $fb);
                }
                closedir($dh);
            }

            $child['stack'] = $stack;
            $child['bytes'] = $bytes;
            $child['files'] = $files;
            $child['truncated'] = $trunc;
            $child['error'] = $error;
            if ($stack === []) {
                $child['done'] = true;
                unset($child['stack']);
                $job['bytes'] = (int)($job['bytes'] ?? 0) + $bytes;
                $job['scanned_files'] = (int)($job['scanned_files'] ?? 0) + $files;
                $children[$index] = $child;
                $index++;
            } else {
                $children[$index] = $child;
                break;
            }
        }

        $job['children'] = $children;
        $job['index'] = $index;
        $job['top_files'] = $top;
        $doneKids = 0;
        foreach ($children as $c) {
            if (!empty($c['done'])) {
                $doneKids++;
            }
        }
        $frac = $total > 0 ? min(1.0, (float)$doneKids / (float)$total) : 1.0;
        $job['progress'] = (int)floor($frac * 100);
        $job['progress_overall'] = $job['progress'];
        $job['message'] = t('core.disk.longjob.progress', [
            'done' => (string)$doneKids,
            'total' => (string)$total,
            'bytes' => self::formatBytes((int)($job['bytes'] ?? 0)),
            'files' => (string)(int)($job['scanned_files'] ?? 0),
        ]);

        if ($index >= $total) {
            return self::finishDeep($job);
        }
        return $job;
    }

    public static function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1048576) {
            return round($bytes / 1024, 1) . ' KiB';
        }
        if ($bytes < 1073741824) {
            return round($bytes / 1048576, 1) . ' MiB';
        }
        return round($bytes / 1073741824, 2) . ' GiB';
    }

    /**
     * Resolve user/agent root (relative or absolute) under install base.
     */
    public static function resolveUnderBase(string $raw): ?string
    {
        $base = self::base();
        $raw = trim(str_replace('\\', '/', $raw));
        if ($raw === '' || strpos($raw, "\0") !== false) {
            return null;
        }
        if ($raw[0] === '/' || preg_match('#^[A-Za-z]:/#', $raw)) {
            $cand = realpath($raw);
        } else {
            $cand = realpath($base . '/' . ltrim($raw, '/'));
            if ($cand === false) {
                // Path may not exist yet for realpath — build normalized candidate.
                $cand = $base . '/' . ltrim($raw, '/');
            }
        }
        if (!is_string($cand) || $cand === '') {
            return null;
        }
        $candReal = realpath($cand);
        if ($candReal === false) {
            // Allow existing check by caller; still require prefix of base.
            $norm = self::normPath($cand);
            $baseNorm = self::normPath($base);
            if ($norm !== $baseNorm && strpos($norm, $baseNorm . '/') !== 0) {
                return null;
            }
            return $norm;
        }
        $baseReal = realpath($base);
        if ($baseReal === false) {
            return null;
        }
        $candReal = self::normPath($candReal);
        $baseReal = self::normPath($baseReal);
        if ($candReal !== $baseReal && strpos($candReal, $baseReal . '/') !== 0) {
            return null;
        }
        return $candReal;
    }

    /**
     * @return list<array{id:string,path:string,label_key:string,hint_key:string,hint_href:string}>
     */
    public static function catalogRoots(): array
    {
        $base = self::base();
        $built = [
            ['id' => 'var_backups', 'rel' => 'var/backups', 'label_key' => 'core.disk.root.var_backups', 'hint_key' => 'core.disk.hint.backups', 'hint_href' => '/backups'],
            ['id' => 'var_db_dumps', 'rel' => 'var/db_dumps', 'label_key' => 'core.disk.root.var_db_dumps', 'hint_key' => 'core.disk.hint.db_dumps', 'hint_href' => '/db'],
            ['id' => 'var_db_jobs', 'rel' => 'var/db_jobs', 'label_key' => 'core.disk.root.var_db_jobs', 'hint_key' => 'core.disk.hint.db_jobs', 'hint_href' => '/db'],
            ['id' => 'var_media', 'rel' => 'var/media', 'label_key' => 'core.disk.root.var_media', 'hint_key' => 'core.disk.hint.media', 'hint_href' => ''],
            ['id' => 'var_video', 'rel' => 'var/video', 'label_key' => 'core.disk.root.var_video', 'hint_key' => 'core.disk.hint.video', 'hint_href' => '/video'],
            ['id' => 'var_updates', 'rel' => 'var/updates', 'label_key' => 'core.disk.root.var_updates', 'hint_key' => 'core.disk.hint.updates', 'hint_href' => '/updates'],
            ['id' => 'var_cache', 'rel' => 'var/cache', 'label_key' => 'core.disk.root.var_cache', 'hint_key' => 'core.disk.hint.cache', 'hint_href' => ''],
            ['id' => 'var_sessions', 'rel' => 'var/sessions', 'label_key' => 'core.disk.root.var_sessions', 'hint_key' => 'core.disk.hint.sessions', 'hint_href' => ''],
            ['id' => 'var_audio_stem_cache', 'rel' => 'var/audio_stem_cache', 'label_key' => 'core.disk.root.var_audio_stem', 'hint_key' => 'core.disk.hint.audio_cache', 'hint_href' => ''],
            ['id' => 'var_audio_jobs', 'rel' => 'var/audio_jobs', 'label_key' => 'core.disk.root.var_audio_jobs', 'hint_key' => 'core.disk.hint.audio_cache', 'hint_href' => ''],
            ['id' => 'var_voice_transcribe', 'rel' => 'var/voice_transcribe', 'label_key' => 'core.disk.root.var_voice', 'hint_key' => 'core.disk.hint.asr', 'hint_href' => ''],
            ['id' => 'var_course_media', 'rel' => 'var/course_media', 'label_key' => 'core.disk.root.var_course_media', 'hint_key' => 'core.disk.hint.courses', 'hint_href' => ''],
            ['id' => 'var_long_jobs', 'rel' => 'var/long_jobs', 'label_key' => 'core.disk.root.var_long_jobs', 'hint_key' => '', 'hint_href' => ''],
            ['id' => 'var_cron', 'rel' => 'var/cron', 'label_key' => 'core.disk.root.var_cron', 'hint_key' => '', 'hint_href' => '/cron'],
            ['id' => 'uploads', 'rel' => 'assets/uploads', 'label_key' => 'core.disk.root.uploads', 'hint_key' => 'core.disk.hint.uploads', 'hint_href' => ''],
            ['id' => 'userfiles', 'rel' => 'UserFiles', 'label_key' => 'core.disk.root.userfiles', 'hint_key' => 'core.disk.hint.userfiles', 'hint_href' => ''],
            ['id' => 'log', 'rel' => 'log', 'label_key' => 'core.disk.root.log', 'hint_key' => 'core.disk.hint.log', 'hint_href' => ''],
            ['id' => 'themes', 'rel' => 'themes', 'label_key' => 'core.disk.root.themes', 'hint_key' => '', 'hint_href' => ''],
        ];

        // Soft audio local dirs when module class is present (local mode only).
        if (class_exists('AudioSettingsRepository')) {
            try {
                /** @var array<string,mixed> $cfg */
                $cfg = AudioSettingsRepository::storageConfig();
                $mode = strtolower(trim((string)($cfg['mode'] ?? 'local')));
                if ($mode === 'local' || $mode === '') {
                    foreach (['audio_inbox' => 'audio', 'audio_parsed' => 'audioParsed', 'audio_chunks' => 'audiochunks'] as $key => $fallback) {
                        $rel = trim(str_replace('\\', '/', (string)($cfg[$key] ?? $fallback)), '/');
                        if ($rel === '' || strpos($rel, '://') !== false) {
                            continue;
                        }
                        if (isset($rel[0]) && $rel[0] === '/') {
                            if (strpos(self::normPath($rel), self::base() . '/') !== 0) {
                                continue;
                            }
                            $rel = self::relPath(self::normPath($rel));
                        }
                        $id = 'audio_' . preg_replace('/[^a-z0-9_]/', '_', strtolower($key));
                        $built[] = [
                            'id' => $id,
                            'rel' => $rel,
                            'label_key' => 'core.disk.root.audio_local',
                            'hint_key' => 'core.disk.hint.audio',
                            'hint_href' => '/audio/settings',
                        ];
                    }
                }
            } catch (Throwable $e) {
                // ignore
            }
        }

        $out = [];
        $seen = [];
        foreach ($built as $row) {
            $rel = str_replace('\\', '/', (string)$row['rel']);
            $abs = self::normPath($base . '/' . ltrim($rel, '/'));
            if (isset($seen[$abs])) {
                continue;
            }
            $seen[$abs] = true;
            $out[] = [
                'id' => (string)$row['id'],
                'path' => $abs,
                'label_key' => (string)$row['label_key'],
                'hint_key' => (string)($row['hint_key'] ?? ''),
                'hint_href' => (string)($row['hint_href'] ?? ''),
            ];
        }

        $payload = EventBus::emit('disk.usage.roots', ['roots' => $out]);
        if (!is_array($payload) || !is_array($payload['roots'] ?? null)) {
            return $out;
        }
        $merged = [];
        $seen = [];
        foreach ($payload['roots'] as $r) {
            if (!is_array($r)) {
                continue;
            }
            $path = trim((string)($r['path'] ?? ''));
            if ($path === '') {
                $rel = trim((string)($r['rel'] ?? ''));
                if ($rel !== '') {
                    $path = self::normPath($base . '/' . ltrim(str_replace('\\', '/', $rel), '/'));
                }
            } else {
                $resolved = self::resolveUnderBase($path);
                $path = $resolved ?? '';
            }
            if ($path === '' || isset($seen[$path])) {
                continue;
            }
            // Must stay under base.
            if (self::resolveUnderBase($path) === null && strpos(self::normPath($path), self::base() . '/') !== 0
                && self::normPath($path) !== self::base()) {
                continue;
            }
            $seen[$path] = true;
            $id = preg_replace('/[^a-z0-9_]/', '', strtolower(trim((string)($r['id'] ?? '')))) ?? '';
            if ($id === '') {
                $id = 'root_' . substr(sha1($path), 0, 8);
            }
            $merged[] = [
                'id' => $id,
                'path' => self::normPath($path),
                'label_key' => (string)($r['label_key'] ?? ''),
                'hint_key' => (string)($r['hint_key'] ?? ''),
                'hint_href' => (string)($r['hint_href'] ?? ''),
            ];
        }
        return $merged;
    }

    /**
     * @param array{bytes:int,files:int,truncated:bool,error:string} $meas
     * @param array<string,mixed> $meta
     * @return array<string,mixed>
     */
    private static function entryRow(string $rel, string $abs, array $meas, array $meta): array
    {
        $hintKey = (string)($meta['hint_key'] ?? '');
        $hintHref = (string)($meta['hint_href'] ?? '');
        if ($hintKey === '' && $hintHref === '') {
            $h = self::hintForRel($rel);
            $hintKey = (string)($h['hint_key'] ?? '');
            $hintHref = (string)($h['hint_href'] ?? '');
        }
        // Soft-disable href when target module is off.
        if ($hintHref === '/backups' && class_exists('Config', false) && !Config::moduleEnabled('backups')) {
            $hintHref = '';
        }
        if ($hintHref === '/video' && class_exists('Config', false) && !Config::moduleEnabled('video')) {
            $hintHref = '';
        }
        if ($hintHref === '/audio/settings' && class_exists('Config', false) && !Config::moduleEnabled('audio')) {
            $hintHref = '';
        }
        if ($hintHref === '/updates' && class_exists('Config', false) && !Config::moduleEnabled('updates')) {
            $hintHref = '';
        }

        return [
            'id' => (string)($meta['id'] ?? $rel),
            'path' => $rel,
            'abs' => $abs,
            'label_key' => (string)($meta['label_key'] ?? ''),
            'bytes' => (int)($meas['bytes'] ?? 0),
            'files' => (int)($meas['files'] ?? 0),
            'truncated' => !empty($meas['truncated']),
            'error' => (string)($meas['error'] ?? ''),
            'exists' => file_exists($abs),
            'is_dir' => is_dir($abs),
            'hint_key' => $hintKey,
            'hint_href' => $hintHref,
            'bytes_label' => self::formatBytes((int)($meas['bytes'] ?? 0)),
        ];
    }

    /**
     * @return array{hint_key:string,hint_href:string,label_key?:string,id?:string}
     */
    private static function hintForRel(string $rel): array
    {
        $rel = str_replace('\\', '/', $rel);
        if ($rel === 'var/backups' || strpos($rel, 'var/backups/') === 0) {
            return ['hint_key' => 'core.disk.hint.backups', 'hint_href' => '/backups', 'label_key' => 'core.disk.root.var_backups'];
        }
        if ($rel === 'var/db_dumps' || strpos($rel, 'var/db_dumps/') === 0) {
            return ['hint_key' => 'core.disk.hint.db_dumps', 'hint_href' => '/db'];
        }
        if ($rel === 'var/db_jobs' || strpos($rel, 'var/db_jobs/') === 0) {
            return ['hint_key' => 'core.disk.hint.db_jobs', 'hint_href' => '/db'];
        }
        if ($rel === 'var/video' || strpos($rel, 'var/video/') === 0) {
            return ['hint_key' => 'core.disk.hint.video', 'hint_href' => '/video'];
        }
        if ($rel === 'var/media' || strpos($rel, 'var/media/') === 0) {
            return ['hint_key' => 'core.disk.hint.media', 'hint_href' => ''];
        }
        if ($rel === 'var/updates' || strpos($rel, 'var/updates/') === 0) {
            return ['hint_key' => 'core.disk.hint.updates', 'hint_href' => '/updates'];
        }
        if ($rel === 'log' || strpos($rel, 'log/') === 0) {
            return ['hint_key' => 'core.disk.hint.log', 'hint_href' => ''];
        }
        if ($rel === 'UserFiles' || strpos($rel, 'UserFiles/') === 0) {
            return ['hint_key' => 'core.disk.hint.userfiles', 'hint_href' => ''];
        }
        if ($rel === 'assets/uploads' || strpos($rel, 'assets/uploads/') === 0) {
            return ['hint_key' => 'core.disk.hint.uploads', 'hint_href' => ''];
        }
        return ['hint_key' => '', 'hint_href' => ''];
    }

    /**
     * Paths already covered by catalog — skip duplicates in first-level extras.
     *
     * @param list<array{path:string,...}> $roots
     * @return list<string>
     */
    private static function firstLevelExtras(array $roots): array
    {
        $covered = [];
        foreach ($roots as $r) {
            $covered[self::normPath((string)$r['path'])] = true;
        }
        $base = self::base();
        $out = [];
        foreach ([$base, $base . '/var'] as $parent) {
            if (!is_dir($parent)) {
                continue;
            }
            $dh = @opendir($parent);
            if ($dh === false) {
                continue;
            }
            while (($name = readdir($dh)) !== false) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                // Skip VCS / huge code trees as "surprise" — still show if someone asks deep scan.
                // Skip var/ itself: catalog + unknown var/* children cover it; synthetic rollup added later.
                if ($parent === $base && in_array($name, ['.git', 'modules', 'app', 'bin', 'docs', 'vendor', 'node_modules', '.agents', 'var'], true)) {
                    continue;
                }
                $full = self::normPath($parent . '/' . $name);
                if (isset($covered[$full])) {
                    continue;
                }
                if (!is_dir($full) && !is_file($full)) {
                    continue;
                }
                $out[] = $full;
                $covered[$full] = true;
            }
            closedir($dh);
        }
        return $out;
    }

    /**
     * @return array{bytes:int,files:int,truncated:bool,error:string}
     */
    private static function measurePath(string $path, float $deadline, int $maxFiles): array
    {
        $bytes = 0;
        $files = 0;
        $truncated = false;
        $error = '';

        if (!file_exists($path)) {
            return ['bytes' => 0, 'files' => 0, 'truncated' => false, 'error' => 'missing'];
        }
        if (is_file($path) || is_link($path)) {
            if (is_link($path)) {
                return ['bytes' => 0, 'files' => 0, 'truncated' => false, 'error' => ''];
            }
            $sz = @filesize($path);
            return [
                'bytes' => is_int($sz) || is_float($sz) ? (int)$sz : 0,
                'files' => 1,
                'truncated' => false,
                'error' => '',
            ];
        }
        if (!is_dir($path)) {
            return ['bytes' => 0, 'files' => 0, 'truncated' => false, 'error' => 'not_dir'];
        }

        $stack = [$path];
        while ($stack !== []) {
            if (microtime(true) >= $deadline || $files >= $maxFiles) {
                $truncated = true;
                break;
            }
            $cur = (string)array_pop($stack);
            $dh = @opendir($cur);
            if ($dh === false) {
                $error = 'unreadable';
                $truncated = true;
                continue;
            }
            while (($name = readdir($dh)) !== false) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                if (microtime(true) >= $deadline || $files >= $maxFiles) {
                    $truncated = true;
                    break;
                }
                $full = $cur . DIRECTORY_SEPARATOR . $name;
                if (is_link($full)) {
                    continue;
                }
                if (is_dir($full)) {
                    $stack[] = $full;
                    continue;
                }
                $sz = @filesize($full);
                $bytes += is_int($sz) || is_float($sz) ? (int)$sz : 0;
                $files++;
            }
            closedir($dh);
        }

        return ['bytes' => $bytes, 'files' => $files, 'truncated' => $truncated, 'error' => $error];
    }

    /**
     * @param list<array{path:string,bytes:int}> $top
     * @return list<array{path:string,bytes:int,bytes_label:string}>
     */
    private static function considerTopFile(array $top, string $rel, int $bytes): array
    {
        if ($bytes <= 0) {
            return $top;
        }
        $top[] = ['path' => $rel, 'bytes' => $bytes, 'bytes_label' => self::formatBytes($bytes)];
        usort($top, static fn (array $a, array $b): int => ((int)$b['bytes']) <=> ((int)$a['bytes']));
        if (count($top) > self::DEEP_TOP_FILES) {
            $top = array_slice($top, 0, self::DEEP_TOP_FILES);
        }
        return $top;
    }

    /**
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    private static function finishDeep(array $job): array
    {
        $children = is_array($job['children'] ?? null) ? $job['children'] : [];
        $entries = [];
        foreach ($children as $c) {
            if (!is_array($c)) {
                continue;
            }
            $rel = (string)($c['rel'] ?? $c['name'] ?? '');
            $entries[] = [
                'path' => $rel,
                'bytes' => (int)($c['bytes'] ?? 0),
                'files' => (int)($c['files'] ?? 0),
                'truncated' => !empty($c['truncated']),
                'error' => (string)($c['error'] ?? ''),
                'is_dir' => !empty($c['is_dir']),
                'bytes_label' => self::formatBytes((int)($c['bytes'] ?? 0)),
            ];
        }
        usort($entries, static fn (array $a, array $b): int => ((int)$b['bytes']) <=> ((int)$a['bytes']));

        $job['status'] = LongJob::STATUS_DONE;
        $job['progress'] = 100;
        $job['progress_overall'] = 100;
        $job['message'] = t('core.disk.longjob.done', [
            'path' => (string)($job['root'] ?? ''),
            'bytes' => self::formatBytes((int)($job['bytes'] ?? 0)),
            'files' => (string)(int)($job['scanned_files'] ?? 0),
        ]);
        $job['result'] = [
            'root' => (string)($job['root'] ?? ''),
            'bytes' => (int)($job['bytes'] ?? 0),
            'files' => (int)($job['scanned_files'] ?? 0),
            'entries' => $entries,
            'top_files' => is_array($job['top_files'] ?? null) ? $job['top_files'] : [],
            'bytes_label' => self::formatBytes((int)($job['bytes'] ?? 0)),
        ];
        LongJob::appendLog($job, $job['message']);
        unset($job['children'], $job['root_abs'], $job['top_files']);
        return $job;
    }

    private static function estimateDbBytes(): int
    {
        try {
            $pdo = Database::pdo();
            $v = $pdo->query(
                "SELECT COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0)
                 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE()"
            )->fetchColumn();
            return max(0, (int)$v);
        } catch (Throwable $e) {
            return 0;
        }
    }

    private static function base(): string
    {
        return self::normPath(rtrim(base_path(), '/\\'));
    }

    private static function normPath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $path = preg_replace('#/+#', '/', $path) ?? $path;
        if (strlen($path) > 1 && substr($path, -1) === '/') {
            $path = substr($path, 0, -1);
        }
        return $path;
    }

    private static function relPath(string $abs): string
    {
        $base = self::base();
        $abs = self::normPath($abs);
        if ($abs === $base) {
            return '.';
        }
        if (strpos($abs, $base . '/') === 0) {
            return substr($abs, strlen($base) + 1);
        }
        return $abs;
    }
}
