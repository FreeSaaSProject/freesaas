<?php
declare(strict_types=1);

/** LongJob: columns → seed → backfill → junk → indexes → DROP legacy. */
final class FullstatsNormalizeLongJob
{
    public const TYPE = 'terminals.fullstats_normalize';

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    public static function onStart(array $job, array $opts): array
    {
        unset($opts);
        if (!Database::tableExists('base_fullstats')) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = t('terminals.normalize.err_schema');
            $job['message'] = $job['error'];
            return $job;
        }
        if (FullstatsNormalize::isNormalized()
            && FullstatsNormalize::junkRemaining() < 1
        ) {
            $job['status'] = LongJob::STATUS_DONE;
            $job['progress'] = 100;
            $job['progress_overall'] = 100;
            $job['message'] = t('terminals.normalize.already');
            $job['result'] = ['phase' => FullstatsNormalize::PHASE_DONE];
            LongJob::appendLog($job, $job['message']);
            return $job;
        }

        // Columns may still be missing — migration 007 only creates the types table.
        $needSchema = !FullstatsNormalize::visitColumnsReady();
        $backfill = $needSchema ? -1 : FullstatsNormalize::backfillRemaining();
        $junk = FullstatsNormalize::junkRemaining();
        $job['stats'] = [
            'phase' => $needSchema
                ? FullstatsNormalize::PHASE_SCHEMA
                : FullstatsNormalize::PHASE_SEED,
            'types_seeded' => 0,
            'backfilled' => 0,
            'junk_deleted' => 0,
            'backfill_start' => max(0, $backfill),
            'junk_start' => $junk,
        ];
        $job['progress'] = 1;
        $job['progress_overall'] = 1;
        if ($needSchema) {
            $job['message'] = t('terminals.normalize.start_schema', ['junk' => $junk]);
        } else {
            $job['message'] = t('terminals.normalize.start', [
                'backfill' => max(0, $backfill),
                'junk' => $junk,
            ]);
        }
        LongJob::appendLog($job, $job['message']);
        return $job;
    }

    /**
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    public static function tick(array $job): array
    {
        $stats = is_array($job['stats'] ?? null) ? $job['stats'] : [];
        $phase = (string)($stats['phase'] ?? FullstatsNormalize::PHASE_SCHEMA);

        if ($phase === FullstatsNormalize::PHASE_SCHEMA) {
            $res = FullstatsNormalize::ensureVisitColumns();
            if (empty($res['ok'])) {
                $job['status'] = LongJob::STATUS_ERROR;
                $job['error'] = t('terminals.normalize.err_schema') . ': ' . (string)($res['message'] ?? '');
                $job['message'] = $job['error'];
                LongJob::appendLog($job, $job['message']);
                return $job;
            }
            $stats['phase'] = FullstatsNormalize::PHASE_SEED;
            $stats['backfill_start'] = FullstatsNormalize::backfillRemaining();
            $job['stats'] = $stats;
            $job['progress'] = 3;
            $job['progress_overall'] = 3;
            $job['message'] = t('terminals.normalize.schema_ok', [
                'cols' => implode(',', $res['added_cols'] ?? []) ?: '—',
                'backfill' => (int)$stats['backfill_start'],
            ]);
            LongJob::appendLog($job, $job['message']);
            return $job;
        }

        if ($phase === FullstatsNormalize::PHASE_SEED) {
            if (!FullstatsNormalize::visitColumnsReady()) {
                $stats['phase'] = FullstatsNormalize::PHASE_SCHEMA;
                $job['stats'] = $stats;
                return $job;
            }
            $res = FullstatsNormalize::seedTypes();
            $stats['types_seeded'] = (int)$res['types'];
            $stats['phase'] = FullstatsNormalize::PHASE_BACKFILL;
            $stats['backfill_start'] = max(
                (int)($stats['backfill_start'] ?? 0),
                FullstatsNormalize::backfillRemaining()
            );
            $job['stats'] = $stats;
            $job['progress'] = 5;
            $job['progress_overall'] = 5;
            $job['message'] = t('terminals.normalize.seeded', ['n' => (int)$res['types']]);
            LongJob::appendLog($job, $job['message']);
            if (FullstatsNormalize::backfillRemaining() < 1) {
                $stats['phase'] = FullstatsNormalize::PHASE_DELETE_JUNK;
                $job['stats'] = $stats;
            }
            return $job;
        }

        if ($phase === FullstatsNormalize::PHASE_BACKFILL) {
            $ctx = (string)($job['context'] ?? 'ui');
            $chunk = $ctx === 'cli' ? 20000 : 8000;
            $res = FullstatsNormalize::backfillChunk($chunk);
            $stats['backfilled'] = (int)($stats['backfilled'] ?? 0) + (int)$res['updated'];
            $remaining = (int)$res['remaining'];
            $start = max(1, (int)($stats['backfill_start'] ?? $remaining));
            $done = max(0, $start - $remaining);
            $job['progress'] = (int)min(75, 5 + floor(70.0 * $done / $start));
            $job['progress_overall'] = $job['progress'];
            $job['message'] = t('terminals.normalize.backfill_tick', [
                'updated' => (int)$res['updated'],
                'remaining' => $remaining,
            ]);
            LongJob::appendLog($job, $job['message']);
            if ($remaining < 1) {
                $stats['phase'] = FullstatsNormalize::PHASE_DELETE_JUNK;
            }
            $job['stats'] = $stats;
            return $job;
        }

        if ($phase === FullstatsNormalize::PHASE_DELETE_JUNK) {
            $res = FullstatsNormalize::deleteJunkChunk(30000);
            $stats['junk_deleted'] = (int)($stats['junk_deleted'] ?? 0) + (int)$res['deleted'];
            $remaining = (int)$res['remaining'];
            $start = max(1, (int)($stats['junk_start'] ?? $remaining));
            $done = max(0, $start - $remaining);
            $job['progress'] = (int)min(88, 75 + floor(13.0 * $done / $start));
            $job['progress_overall'] = $job['progress'];
            $job['message'] = t('terminals.normalize.junk_tick', [
                'deleted' => (int)$res['deleted'],
                'remaining' => $remaining,
            ]);
            LongJob::appendLog($job, $job['message']);
            if ($remaining < 1) {
                $stats['phase'] = FullstatsNormalize::PHASE_INDEXES;
            }
            $job['stats'] = $stats;
            return $job;
        }

        if ($phase === FullstatsNormalize::PHASE_INDEXES) {
            $res = FullstatsNormalize::ensureVisitIndexesChunk();
            if (empty($res['ok'])) {
                $job['status'] = LongJob::STATUS_ERROR;
                $job['error'] = (string)($res['message'] ?? 'indexes failed');
                $job['message'] = $job['error'];
                LongJob::appendLog($job, $job['message']);
                return $job;
            }
            if (!empty($res['added'])) {
                $job['progress'] = min(92, (int)($job['progress'] ?? 88) + 2);
                $job['progress_overall'] = $job['progress'];
                $job['message'] = t('terminals.normalize.index_tick', [
                    'name' => (string)$res['added'],
                ]);
                LongJob::appendLog($job, $job['message']);
                $job['stats'] = $stats;
                return $job;
            }
            $stats['phase'] = FullstatsNormalize::PHASE_FINALIZE;
            $job['stats'] = $stats;
            $job['progress'] = 93;
            $job['progress_overall'] = 93;
            $job['message'] = t('terminals.normalize.indexes_ok');
            LongJob::appendLog($job, $job['message']);
            return $job;
        }

        if ($phase === FullstatsNormalize::PHASE_FINALIZE) {
            $fin = FullstatsNormalize::finalizeSchema();
            if (empty($fin['ok'])) {
                $job['status'] = LongJob::STATUS_ERROR;
                $job['error'] = (string)($fin['message'] ?? 'finalize failed');
                $job['message'] = $job['error'];
                LongJob::appendLog($job, $job['message']);
                $job['stats'] = $stats;
                return $job;
            }
            $stats['phase'] = FullstatsNormalize::PHASE_DONE;
            $job['stats'] = $stats;
            $job['status'] = LongJob::STATUS_DONE;
            $job['progress'] = 100;
            $job['progress_overall'] = 100;
            $job['message'] = t('terminals.normalize.done', [
                'types' => (int)($stats['types_seeded'] ?? 0),
                'backfilled' => (int)($stats['backfilled'] ?? 0),
                'junk' => (int)($stats['junk_deleted'] ?? 0),
            ]);
            $job['result'] = [
                'types' => (int)($stats['types_seeded'] ?? 0),
                'backfilled' => (int)($stats['backfilled'] ?? 0),
                'junk_deleted' => (int)($stats['junk_deleted'] ?? 0),
                'dropped' => !empty($fin['dropped']),
            ];
            LongJob::appendLog($job, $job['message']);
            return $job;
        }

        $job['status'] = LongJob::STATUS_DONE;
        $job['progress'] = 100;
        $job['progress_overall'] = 100;
        $job['message'] = t('terminals.normalize.already');
        return $job;
    }
}
