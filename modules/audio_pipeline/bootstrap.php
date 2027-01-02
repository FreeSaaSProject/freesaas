<?php
declare(strict_types=1);

require_once base_path('modules/asr/lib/AsrWorkerAuth.php');
require_once __DIR__ . '/lib/AsrClaimLock.php';
require_once __DIR__ . '/lib/AsrLease.php';
require_once __DIR__ . '/lib/AsrService.php';
require_once __DIR__ . '/lib/AsrPushClient.php';
require_once __DIR__ . '/lib/AsrPushWorkers.php';
require_once __DIR__ . '/lib/AsrPushDispatcher.php';
require_once __DIR__ . '/lib/MediaProbeRunsRepository.php';
require_once __DIR__ . '/lib/MediaProbePushDispatcher.php';
require_once __DIR__ . '/lib/AudioMediaProbeLongJob.php';
require_once __DIR__ . '/lib/AsrDispatchSettings.php';
require_once __DIR__ . '/lib/AsrPushAgentOps.php';
require_once __DIR__ . '/lib/JobLock.php';
require_once __DIR__ . '/lib/JobRunner.php';
require_once __DIR__ . '/lib/AudioJobQueue.php';
require_once __DIR__ . '/lib/IngestRunner.php';
require_once __DIR__ . '/lib/StemRunner.php';
require_once __DIR__ . '/lib/CollectRunner.php';
require_once __DIR__ . '/lib/RatingAggregates.php';
require_once __DIR__ . '/lib/AudioCoverageConfig.php';
require_once __DIR__ . '/lib/AudioCoverageProfiles.php';
require_once __DIR__ . '/lib/AudioPipelineAgentOps.php';
require_once __DIR__ . '/lib/AudioPipelineBiContrib.php';

AudioPipelineAgentOps::register();
AsrPushAgentOps::register();
EventBus::on('bi.datasets', [AudioPipelineBiContrib::class, 'onDatasets']);
EventBus::on('disk.usage.roots', static function (array $payload): array {
    if (!class_exists('DiskUsage', false)) {
        return $payload;
    }
    $stem = 'var/audio_stem_cache';
    if (class_exists('AudioSettingsRepository', false)) {
        $cfg = AudioSettingsRepository::storageConfig();
        $configured = trim((string)($cfg['stem_cache_dir'] ?? ''));
        if ($configured !== '') {
            $stem = $configured;
        }
    }
    $payload = DiskUsage::appendRoot($payload, [
        'id' => 'var_audio_stem_cache',
        'path' => $stem[0] === '/' ? $stem : base_path($stem),
        'label_key' => 'audio_pipeline.disk.root.stem',
        'hint_key' => 'audio_pipeline.disk.hint',
        'hint_href' => '',
    ]);
    return DiskUsage::appendRoot($payload, [
        'id' => 'var_audio_jobs',
        'rel' => 'var/audio_jobs',
        'label_key' => 'audio_pipeline.disk.root.jobs',
        'hint_key' => 'audio_pipeline.disk.hint',
        'hint_href' => '',
    ]);
});

/**
 * Cabin audio analytics workers (ingest / base_records ASR / stem / collect).
 * Shared worker token + messenger voice queue live in module `asr`.
 * Enqueue (fast 202): GET /audio/jobs/ingest|stem?token=…
 * Sync processors: /audio/jobs/ingest/run, /audio/jobs/stem/run
 * Drain: Cron every 5 min + ingest_nightly 02:00 + stem_nightly 07:00 sweep (yesterday + pending lookback days).
 */

$asrRoutes = [
    '/audio/asr/claim' => 'claim.php',
    '/audio/asr/result' => 'result.php',
    '/audio/asr/chunk-claim' => 'chunk_claim.php',
    '/audio/asr/chunk-result' => 'chunk_result.php',
];

foreach ($asrRoutes as $path => $file) {
    ModuleManager::registerRoute($path, [
        'module' => 'audio_pipeline',
        'methods' => ['GET', 'POST'],
        'public' => true,
        'csrf' => false,
        'handler' => static function () use ($file): void {
            require base_path('modules/audio_pipeline/pages/' . $file);
        },
    ]);
}

$jobRoutes = [
    '/audio/jobs/ingest' => 'job_ingest.php',
    '/audio/jobs/ingest/run' => 'job_ingest_run.php',
    '/audio/jobs/stem' => 'job_stem.php',
    '/audio/jobs/stem/run' => 'job_stem_run.php',
    '/audio/jobs/collect' => 'job_collect.php',
];

foreach ($jobRoutes as $path => $file) {
    ModuleManager::registerRoute($path, [
        'module' => 'audio_pipeline',
        'methods' => ['GET', 'POST'],
        'public' => true,
        'csrf' => false,
        'handler' => static function () use ($file): void {
            require base_path('modules/audio_pipeline/pages/' . $file);
        },
    ]);
}

// Drain queued ingest (~5 min). Uploader still pings GET /audio/jobs/ingest after upload.
Cron::register('audio_pipeline.ingest', [
    'module' => 'audio_pipeline',
    'label' => 'audio_pipeline.cron.ingest',
    'every' => 5,
    'handler' => static function (): array {
        $out = AudioJobQueue::drainIngest(false);
        return [
            'ok' => !empty($out['ok']),
            'processed' => (int)($out['processed'] ?? 0),
            'skipped' => (int)($out['skipped'] ?? 0),
            'message' => (string)($out['message'] ?? ''),
        ];
    },
]);

// Nightly force: empty queue flag but dirty inbox still gets a pass.
Cron::register('audio_pipeline.ingest_nightly', [
    'module' => 'audio_pipeline',
    'label' => 'audio_pipeline.cron.ingest_nightly',
    'daily_at' => '02:00',
    'handler' => static function (): array {
        $out = AudioJobQueue::drainIngest(true);
        return [
            'ok' => !empty($out['ok']),
            'processed' => (int)($out['processed'] ?? 0),
            'skipped' => (int)($out['skipped'] ?? 0),
            'message' => (string)($out['message'] ?? ''),
        ];
    },
]);

Cron::register('audio_pipeline.stem', [
    'module' => 'audio_pipeline',
    'label' => 'audio_pipeline.cron.stem',
    'every' => 5,
    'handler' => static function (): array {
        $out = AudioJobQueue::drainStem(false);
        return [
            'ok' => !empty($out['ok']),
            'processed' => (int)($out['processed'] ?? 0),
            'skipped' => (int)($out['skipped'] ?? 0),
            'message' => (string)($out['message'] ?? ''),
        ];
    },
]);

// 07:00, not 02:00: badge uploads often finish only by morning; yesterday is published after them.
Cron::register('audio_pipeline.stem_nightly', [
    'module' => 'audio_pipeline',
    'label' => 'audio_pipeline.cron.stem_nightly',
    'daily_at' => '07:00',
    'handler' => static function (): array {
        $out = AudioJobQueue::drainStem(true);
        return [
            'ok' => !empty($out['ok']),
            'processed' => (int)($out['processed'] ?? 0),
            'skipped' => (int)($out['skipped'] ?? 0),
            'message' => (string)($out['message'] ?? ''),
        ];
    },
]);

EdgeHosts::registerService('asr', [
    'module' => 'audio_pipeline',
    'label' => 'audio_pipeline.edge.service',
    'max_inflight' => 20,
]);

EventBus::on('core.edge_hosts.sections', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    if (!isset($payload['sections']) || !is_array($payload['sections'])) {
        $payload['sections'] = [];
    }
    $payload['sections'][] = [
        'id' => 'audio_dispatch',
        'weight' => 10,
        'html' => AsrDispatchSettings::edgeHostsSectionHtml(),
    ];
    return $payload;
});

EventBus::on('core.edge_hosts.save', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    $warnings = is_array($payload['warnings'] ?? null) ? $payload['warnings'] : [];
    $payload['warnings'] = AsrDispatchSettings::saveFromEdgeHosts($post, $warnings);
    return $payload;
});

EventBus::on('core.edge_host.deleted', static function ($payload) {
    $id = is_array($payload) ? (int)($payload['id'] ?? 0) : 0;
    if ($id > 0 && AsrLease::available()) {
        AsrLease::releaseWorker($id);
    }
    return $payload;
});

EventBus::on('asr.voice.enqueued', static function ($payload) {
    AsrPushDispatcher::afterVoiceEnqueue();
    return $payload;
});

// Push ASR: FreeSaaS calls edge hosts. Diarize push lives in audio_diarize.
// Runs even with push off so already finished results still get collected and acked.
Cron::register('audio_pipeline.asr_push', [
    'module' => 'audio_pipeline',
    'label' => 'audio_pipeline.cron.asr_push',
    'every' => AsrLease::pushEveryMin(),
    'handler' => static function (): array {
        $asr = AsrPushDispatcher::syncAll();
        $probe = MediaProbePushDispatcher::syncAll();
        return [
            'ok' => !empty($asr['ok']) && !empty($probe['ok']),
            'processed' => (int)($asr['saved'] ?? 0) + (int)($asr['sent'] ?? 0) + (int)($asr['voice'] ?? 0)
                + (int)($probe['saved'] ?? 0) + (int)($probe['sent'] ?? 0),
            'skipped' => 0,
            'message' => (string)($asr['message'] ?? '') . '; probe=' . (string)($probe['message'] ?? ''),
        ];
    },
]);

LongJob::register(AudioMediaProbeLongJob::TYPE, [
    'module' => 'audio_pipeline',
    'permission' => 'audio_pipeline.view',
    'defaults' => ['tick_seconds' => 15],
    'contexts' => [
        'ui' => ['tick_seconds' => 15],
        'cli' => ['tick_seconds' => 20],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [AudioMediaProbeLongJob::class, 'onStart'],
    'tick' => [AudioMediaProbeLongJob::class, 'tick'],
]);

EventBus::on('audio_dicts.changed', static function ($payload) {
    // NEVER wipe instances / collections / SCORE for the whole DB here.
    // A single key/dict/type/trash save used to call markAllForReparse() and
    // zero every SCORE + DELETE all instances — that bit production.
    // Safe reaction: refresh stem lemma cache only. Day/record reparse stays
    // explicit via calendar Re-® or /audio/jobs/stem/run?reset=1&day=…|record=….
    StemRunner::invalidateCaches();
    return is_array($payload) ? $payload : [];
});

EventBus::on('audio.settings.sections', static function ($payload) {
    if (!is_array($payload)) {
        $payload = ['html' => ''];
    }
    if (!Auth::capability('SUPERADMIN_ACCESS')) {
        return $payload;
    }
    $statuses = [];
    if (Database::tableExists('base_admin_statuses')) {
        foreach (Database::pdo()->query(
            'SELECT ID AS id, NAME AS name FROM base_admin_statuses ORDER BY NAME ASC'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $statuses[] = ['id' => (int)$row['id'], 'name' => (string)$row['name']];
        }
    }
    $staff = [];
    if (class_exists('UsersRepository', false)) {
        foreach (UsersRepository::listEnabledStaff() as $u) {
            $staff[] = [
                'id' => (int)($u['id'] ?? 0),
                'name' => trim((string)($u['name'] ?? $u['login'] ?? '')),
                'login' => (string)($u['login'] ?? ''),
                'label' => UsersRepository::staffOptionLabel($u),
            ];
        }
    }
    $editPositionId = max(0, (int)($_GET['cov_position_id'] ?? $_POST['cov_position_id'] ?? 0));
    $editAdminId = max(0, (int)($_GET['cov_admin_id'] ?? $_POST['cov_admin_id'] ?? 0));
    // Editing one scope at a time — prefer explicit GET for the editor.
    if ($editAdminId > 0 && !isset($_GET['cov_position_id'])) {
        $editPositionId = 0;
    }
    if ($editPositionId > 0 && !isset($_GET['cov_admin_id']) && isset($_GET['cov_position_id'])) {
        $editAdminId = 0;
    }
    $editPosition = $editPositionId > 0 ? AudioCoverageProfiles::findByPosition($editPositionId) : null;
    $editAdmin = $editAdminId > 0 ? AudioCoverageProfiles::findByAdmin($editAdminId) : null;
    $editAdminFlagOk = false;
    if ($editAdminId > 0) {
        $flagPos = (int)($editAdmin['position_id'] ?? 0);
        if ($flagPos < 1 && Database::tableExists('base_users')) {
            $st = Database::pdo()->prepare('SELECT ID_STATUS FROM base_users WHERE id = ? LIMIT 1');
            $st->execute([$editAdminId]);
            $flagPos = (int)$st->fetchColumn();
        }
        $editAdminFlagOk = AudioCoverageProfiles::positionHasDisableFlag($flagPos);
    }
    $html = View::capture('_settings_coverage', [
        'coverage' => AudioCoverageConfig::read(),
        'statuses' => $statuses,
        'staff' => $staff,
        'profiles' => AudioCoverageProfiles::listAll(),
        'editPositionId' => $editPositionId,
        'editAdminId' => $editAdminId,
        'editPosition' => $editPosition,
        'editAdmin' => $editAdmin,
        'editPositionFlagOk' => $editPositionId > 0
            && AudioCoverageProfiles::positionHasDisableFlag($editPositionId),
        'editAdminFlagOk' => $editAdminFlagOk,
    ], 'audio_pipeline');
    if (!isset($payload['sections']) || !is_array($payload['sections'])) {
        $payload['sections'] = [];
    }
    $payload['sections'][] = [
        'id' => 'coverage',
        'title' => 'audio_pipeline.settings.coverage',
        'weight' => 40,
        'html' => $html,
    ];
    $payload['sections'][] = AsrDispatchSettings::section();
    return $payload;
});

EventBus::on('audio.settings.save', static function ($payload) {
    if (!is_array($payload) || !Auth::capability('SUPERADMIN_ACCESS')) {
        return $payload;
    }
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    $warnings = is_array($payload['warnings'] ?? null) ? $payload['warnings'] : [];
    $warnings = AsrDispatchSettings::save($post, $warnings);

    $deleteId = max(0, (int)($post['audio_coverage_delete_id'] ?? 0));
    if ($deleteId > 0) {
        AudioCoverageProfiles::delete($deleteId);
        $payload['warnings'] = $warnings;

        return $payload;
    }

    if (!empty($post['audio_coverage_save'])) {
        AudioCoverageConfig::save([
            'disable_outside_coverage' => !empty($post['disable_outside_coverage']),
            'match_procedures' => !empty($post['match_procedures']),
            'procedure_buffer_sec' => (int)($post['procedure_buffer_sec'] ?? 1600),
            'min_procedure_sec' => (int)($post['min_procedure_sec'] ?? 360),
        ]);
    }
    if (!empty($post['audio_coverage_position_save'])) {
        $pid = max(0, (int)($post['cov_position_id'] ?? 0));
        if ($pid > 0) {
            $enabled = !empty($post['cov_pos_enabled']);
            $disableOutside = !empty($post['cov_pos_disable_outside']);
            AudioCoverageProfiles::savePosition($pid, $enabled, [
                'match_procedures' => !empty($post['cov_pos_match_procedures']),
                'disable_outside_coverage' => $disableOutside,
                'procedure_buffer_sec' => (int)($post['cov_pos_buffer'] ?? 1600),
                'min_procedure_sec' => (int)($post['cov_pos_min'] ?? 360),
            ]);
            if ($enabled && $disableOutside && !AudioCoverageProfiles::positionHasDisableFlag($pid)) {
                $warnings[] = t('audio_pipeline.settings.flag_warn_position');
            }
        }
    }
    if (!empty($post['audio_coverage_admin_save'])) {
        $aid = max(0, (int)($post['cov_admin_id'] ?? 0));
        if ($aid > 0) {
            $enabled = !empty($post['cov_adm_enabled']);
            $disableOutside = !empty($post['cov_adm_disable_outside']);
            $saved = AudioCoverageProfiles::saveAdmin($aid, $enabled, [
                'match_procedures' => !empty($post['cov_adm_match_procedures']),
                'disable_outside_coverage' => $disableOutside,
                'procedure_buffer_sec' => (int)($post['cov_adm_buffer'] ?? 1600),
                'min_procedure_sec' => (int)($post['cov_adm_min'] ?? 360),
            ]);
            $flagPos = (int)($saved['position_id'] ?? 0);
            if ($enabled && $disableOutside && !AudioCoverageProfiles::positionHasDisableFlag($flagPos)) {
                $warnings[] = t('audio_pipeline.settings.flag_warn_admin');
            }
        }
    }
    $payload['warnings'] = $warnings;

    return $payload;
});

Health::register('audio_pipeline.stem_cache', 'audio_pipeline', static function (): array {
    $dir = base_path('var/audio_stem_cache');
    if (!is_dir($dir)) {
        return [
            'status' => 'degraded',
            'message' => 'var/audio_stem_cache missing (will be created on first stem run)',
        ];
    }
    if (!is_writable($dir)) {
        return ['status' => 'fail', 'message' => 'var/audio_stem_cache not writable'];
    }
    return ['status' => 'ok', 'message' => 'stem cache dir writable'];
}, 'Stem cache directory');

Health::register('audio_pipeline.asr_push', 'audio_pipeline', static function (): array {
    if (!AsrLease::pullEnabled() && !AsrLease::pushEnabled()) {
        return ['status' => 'fail', 'message' => 'asr_pull_enabled=0 and asr_push_enabled=0 — nothing transcribes'];
    }
    if (!AsrLease::available() || !AsrPushWorkers::available()) {
        return ['status' => 'degraded', 'message' => 'base_asr_leases / base_edge_hosts missing — run migrate'];
    }
    if (!AsrLease::pushEnabled()) {
        return ['status' => 'ok', 'message' => 'push off (pull only)'];
    }
    $workers = AsrPushWorkers::enabled();
    if ($workers === []) {
        return ['status' => 'degraded', 'message' => 'push on but no enabled push workers'];
    }
    $stale = [];
    foreach ($workers as $w) {
        if ((int)$w['LAST_SEEN'] < time() - 1800) {
            $stale[] = (string)$w['NAME'] . ((string)$w['LAST_ERROR'] !== '' ? ' (' . (string)$w['LAST_ERROR'] . ')' : '');
        }
    }
    if ($stale !== []) {
        return ['status' => 'degraded', 'message' => 'push workers not seen >30m: ' . implode('; ', $stale)];
    }
    return ['status' => 'ok', 'message' => count($workers) . ' push worker(s) reachable'];
}, 'Push ASR workers');
