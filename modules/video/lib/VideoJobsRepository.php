<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
final class VideoJobsRepository
{
    public const TYPE_INFER_IMAGE = 'infer_image';
    public const TYPE_INFER_BATCH = 'infer_batch';
    public const TYPE_TRAIN = 'train';
    public const TYPE_CAPTURE_FRAME = 'capture_frame';
    public const TYPE_MONITOR_TICK = 'monitor_tick';
    public const TYPE_ON_DEMAND = 'on_demand';
    public const TYPE_TRAIN_SESSION_TICK = 'train_session_tick';

    public const STATUS_PENDING = 'pending';
    public const STATUS_CLAIMED = 'claimed';
    public const STATUS_DONE = 'done';
    public const STATUS_ERROR = 'error';

    /** @param array<string, mixed> $payload */
    public static function enqueue(string $type, array $payload, int $ttlHintSec = 0): int
    {
        $now = time();
        $st = Database::pdo()->prepare(
            'INSERT INTO base_video_jobs (TYPE, STATUS, PAYLOAD_JSON, RESULT_JSON, CLAIMED_BY, CLAIMED_UNTIL, ERROR_TEXT, CREATED_AT, UPDATED_AT)
             VALUES (?, ?, ?, NULL, \'\', 0, \'\', ?, ?)'
        );
        $st->execute([
            $type,
            self::STATUS_PENDING,
            json_encode($payload, JSON_UNESCAPED_UNICODE),
            $now,
            $now,
        ]);
        $id = (int)Database::pdo()->lastInsertId();
        VideoPushDispatcher::afterEnqueue($type);

        return $id;
    }

    /**
     * Soft-claim next pending (or expired claim) job.
     *
     * @return array<string, mixed>|null
     */
    public static function claim(string $workerKey, int $ttlSec = 300): ?array
    {
        $pdo = Database::pdo();
        $now = time();
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare(
                'SELECT * FROM base_video_jobs
                 WHERE STATUS = ? OR (STATUS = ? AND CLAIMED_UNTIL > 0 AND CLAIMED_UNTIL < ?)
                 ORDER BY ID ASC
                 LIMIT 1
                 FOR UPDATE'
            );
            $st->execute([self::STATUS_PENDING, self::STATUS_CLAIMED, $now]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $pdo->commit();

                return null;
            }
            $id = (int)$row['ID'];
            $ttl = $ttlSec;
            $type = (string)$row['TYPE'];
            if ($type === self::TYPE_TRAIN) {
                $ttl = max($ttl, 7200);
            } elseif ($type === self::TYPE_INFER_BATCH) {
                $ttl = max($ttl, 1800);
            }
            $until = $now + $ttl;
            $upd = $pdo->prepare(
                'UPDATE base_video_jobs SET STATUS = ?, CLAIMED_BY = ?, CLAIMED_UNTIL = ?, UPDATED_AT = ? WHERE ID = ?'
            );
            $upd->execute([self::STATUS_CLAIMED, $workerKey, $until, $now, $id]);
            if (self::hasChannel()) {
                $pdo->prepare("UPDATE base_video_jobs SET CHANNEL = 'pull', EDGE_HOST_ID = 0 WHERE ID = ?")->execute([$id]);
            }
            $pdo->commit();
            $row['STATUS'] = self::STATUS_CLAIMED;
            $row['CLAIMED_BY'] = $workerKey;
            $row['CLAIMED_UNTIL'] = $until;
            $row['payload'] = self::decodeJson($row['PAYLOAD_JSON'] ?? null);

            return $row;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @param array<string, mixed>|null $result */
    public static function complete(int $id, ?array $result, ?string $error = null): void
    {
        $now = time();
        $status = $error !== null && $error !== '' ? self::STATUS_ERROR : self::STATUS_DONE;
        $st = Database::pdo()->prepare(
            'UPDATE base_video_jobs SET STATUS = ?, RESULT_JSON = ?, ERROR_TEXT = ?, UPDATED_AT = ?, CLAIMED_UNTIL = 0 WHERE ID = ?'
        );
        $st->execute([
            $status,
            $result !== null ? json_encode($result, JSON_UNESCAPED_UNICODE) : null,
            $error ?? '',
            $now,
            $id,
        ]);
    }

    /**
     * Dense monitor samples carry base64 JPEGs (~1 MiB per tick); ingest already wrote them to
     * VideoStorage + base_video_detections, so the job row keeps only ts + detections.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    public static function withoutSampleImages(array $result): array
    {
        if (!is_array($result['samples'] ?? null)) {
            return $result;
        }
        foreach ($result['samples'] as $i => $s) {
            if (is_array($s) && array_key_exists('image_b64', $s)) {
                unset($result['samples'][$i]['image_b64']);
            }
        }
        return $result;
    }

    /**
     * Strip sample images from already stored results (rows written before withoutSampleImages).
     *
     * @return int rows compacted
     */
    public static function compactStoredResults(int $limit = 50): int
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            'SELECT ID, RESULT_JSON FROM base_video_jobs
             WHERE TYPE = ? AND LENGTH(RESULT_JSON) > 65536 AND RESULT_JSON LIKE ?
             ORDER BY ID ASC LIMIT ' . max(1, min(500, $limit))
        );
        $st->execute([self::TYPE_MONITOR_TICK, '%"image_b64"%']);
        $upd = $pdo->prepare('UPDATE base_video_jobs SET RESULT_JSON = ? WHERE ID = ?');
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $result = self::decodeJson($row['RESULT_JSON'] ?? null);
            if ($result === []) {
                continue;
            }
            $upd->execute([json_encode(self::withoutSampleImages($result), JSON_UNESCAPED_UNICODE), (int)$row['ID']]);
            $n++;
        }
        return $n;
    }

    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM base_video_jobs WHERE ID = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['payload'] = self::decodeJson($row['PAYLOAD_JSON'] ?? null);
        $row['result'] = self::decodeJson($row['RESULT_JSON'] ?? null);

        return $row;
    }

    /** @return list<array<string, mixed>> */
    public static function recent(int $limit = 50): array
    {
        $st = Database::pdo()->prepare('SELECT * FROM base_video_jobs ORDER BY ID DESC LIMIT ?');
        $st->bindValue(1, $limit, PDO::PARAM_INT);
        $st->execute();

        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function hasChannel(): bool
    {
        return Database::columnExists('base_video_jobs', 'CHANNEL');
    }

    public static function leaseTtl(string $type, int $base = 900): int
    {
        if ($type === self::TYPE_TRAIN) {
            return max($base, 7200);
        }
        if ($type === self::TYPE_INFER_BATCH) {
            return max($base, 1800);
        }
        return $base;
    }

    /**
     * Claim up to $limit pending (or expired) jobs for an edge host.
     *
     * @return list<array{id:int,type:string,payload:array<string,mixed>}>
     */
    public static function leaseForPush(int $hostId, int $limit): array
    {
        if ($limit < 1 || !self::hasChannel()) {
            return [];
        }
        $pdo = Database::pdo();
        $now = time();
        $out = [];
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare(
                'SELECT ID, TYPE, PAYLOAD_JSON FROM base_video_jobs
                 WHERE STATUS = ? OR (STATUS = ? AND CLAIMED_UNTIL > 0 AND CLAIMED_UNTIL < ?)
                 ORDER BY ID ASC
                 LIMIT ' . max(1, min(100, $limit)) . '
                 FOR UPDATE'
            );
            $st->execute([self::STATUS_PENDING, self::STATUS_CLAIMED, $now]);
            $upd = $pdo->prepare(
                "UPDATE base_video_jobs
                    SET STATUS = ?, CLAIMED_BY = ?, CLAIMED_UNTIL = ?, CHANNEL = 'push', EDGE_HOST_ID = ?, UPDATED_AT = ?
                  WHERE ID = ?"
            );
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $type = (string)$row['TYPE'];
                $upd->execute([self::STATUS_CLAIMED, 'edge:' . $hostId, $now + self::leaseTtl($type), $hostId, $now, (int)$row['ID']]);
                $out[] = ['id' => (int)$row['ID'], 'type' => $type, 'payload' => self::decodeJson($row['PAYLOAD_JSON'] ?? null)];
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return $out;
    }

    /** @return list<array{ID:int,TYPE:string}> jobs this host is holding by our records */
    public static function pushClaimed(int $hostId): array
    {
        if (!self::hasChannel()) {
            return [];
        }
        $st = Database::pdo()->prepare(
            "SELECT ID, TYPE FROM base_video_jobs WHERE CHANNEL = 'push' AND EDGE_HOST_ID = ? AND STATUS = ?"
        );
        $st->execute([$hostId, self::STATUS_CLAIMED]);
        return array_map(
            static fn (array $r): array => ['ID' => (int)$r['ID'], 'TYPE' => (string)$r['TYPE']],
            $st->fetchAll(PDO::FETCH_ASSOC) ?: []
        );
    }

    public static function extendPush(int $hostId, int $id, string $type): void
    {
        Database::pdo()->prepare(
            "UPDATE base_video_jobs SET CLAIMED_UNTIL = ?, UPDATED_AT = ?
              WHERE ID = ? AND CHANNEL = 'push' AND EDGE_HOST_ID = ? AND STATUS = ?"
        )->execute([time() + self::leaseTtl($type), time(), $id, $hostId, self::STATUS_CLAIMED]);
    }

    /** Host does not hold the job (rejected / lost on restart): back to the shared queue. */
    public static function releasePush(int $hostId, int $id): void
    {
        Database::pdo()->prepare(
            "UPDATE base_video_jobs SET STATUS = ?, CLAIMED_BY = '', CLAIMED_UNTIL = 0, EDGE_HOST_ID = 0, UPDATED_AT = ?
              WHERE ID = ? AND CHANNEL = 'push' AND EDGE_HOST_ID = ? AND STATUS = ?"
        )->execute([self::STATUS_PENDING, time(), $id, $hostId, self::STATUS_CLAIMED]);
    }

    /** @return array<string, mixed> */
    private static function decodeJson(mixed $raw): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $d = json_decode($raw, true);

        return is_array($d) ? $d : [];
    }
}
