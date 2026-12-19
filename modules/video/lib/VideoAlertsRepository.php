<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
final class VideoAlertsRepository
{
    /**
     * @param list<string> $framePaths
     * @param array<string, mixed> $meta
     */
    public static function create(
        int $cameraId,
        string $kind,
        string $message,
        array $framePaths = [],
        array $meta = [],
        ?int $dt = null,
        int $staffId = 0,
        int $level = 0,
        int $postId = 0
    ): int {
        $hasStaff = Database::columnExists('base_video_alerts', 'STAFF_ID');
        $hasLevel = Database::columnExists('base_video_alerts', 'LEVEL');
        $hasPost = Database::columnExists('base_video_alerts', 'POST_ID');
        $cols = 'CAMERA_ID, DT, KIND, MESSAGE, FRAME_PATHS_JSON, META_JSON, NOTIFIED';
        $marks = '?, ?, ?, ?, ?, ?, 0';
        $params = [
            $cameraId,
            $dt !== null && $dt > 0 ? $dt : time(),
            $kind,
            $message,
            json_encode(array_values($framePaths), JSON_UNESCAPED_UNICODE),
            json_encode($meta, JSON_UNESCAPED_UNICODE),
        ];
        if ($hasStaff) {
            $cols .= ', STAFF_ID';
            $marks .= ', ?';
            $params[] = max(0, $staffId);
        }
        if ($hasLevel) {
            $cols .= ', LEVEL';
            $marks .= ', ?';
            $params[] = max(0, min(2, $level));
        }
        if ($hasPost) {
            if ($postId <= 0) {
                $cam = VideoCamerasRepository::find($cameraId);
                $postId = $cam ? (int)$cam['POST_ID'] : 0;
            }
            $cols .= ', POST_ID';
            $marks .= ', ?';
            $params[] = max(0, $postId);
        }
        $st = Database::pdo()->prepare('INSERT INTO base_video_alerts (' . $cols . ') VALUES (' . $marks . ')');
        $st->execute($params);

        return (int)Database::pdo()->lastInsertId();
    }

    /** Clear alert when target class is present again (auto_clear). STATE=1. */
    public static function clearByPresence(int $id): void
    {
        if ($id <= 0) {
            return;
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_video_alerts SET STATE = 1 WHERE ID = ? AND STATE = 0'
        );
        $st->execute([$id]);
        if (class_exists(EventBus::class, false)) {
            EventBus::emit('video.alert.cleared', [
                'alert_id' => $id,
                'reason' => 'auto_clear',
            ]);
        }
    }

    /**
     * Live ack (cascade): accepted | false_alarm. Distinct from appeals.
     *
     * @return array{ok:bool,error?:string}
     */
    public static function ack(int $id, int $userId, string $outcome, string $channel = 'web'): array
    {
        $outcome = $outcome === 'false_alarm' ? 'false_alarm' : 'accepted';
        $row = self::find($id);
        if ($row === null) {
            return ['ok' => false, 'error' => 'not_found'];
        }
        if ((int)($row['STATE'] ?? 0) !== 0) {
            return ['ok' => false, 'error' => 'already_closed'];
        }
        if (!Database::columnExists('base_video_alerts', 'ACK_AT')) {
            self::setState($id, 1);

            return ['ok' => true];
        }
        $now = time();
        Database::pdo()->prepare(
            'UPDATE base_video_alerts SET ACK_BY=?, ACK_AT=?, ACK_CHANNEL=?, ACK_OUTCOME=?, STATE=1 WHERE ID=?'
        )->execute([$userId, $now, substr($channel, 0, 32), $outcome, $id]);
        if (class_exists(EventBus::class, false)) {
            EventBus::emit('video.alert.acked', [
                'alert_id' => $id,
                'user_id' => $userId,
                'outcome' => $outcome,
                'channel' => $channel,
                'latency_sec' => max(0, $now - (int)$row['DT']),
            ]);
        }

        return ['ok' => true];
    }

    /** Escalate open L1 alerts past deadline to L2. @return int count */
    public static function escalateDue(): int
    {
        if (!Database::columnExists('base_video_alerts', 'LEVEL')) {
            return 0;
        }
        $n = 0;
        $rows = Database::pdo()->query(
            "SELECT a.*, c.SETTINGS_JSON, c.POST_ID AS CAM_POST
             FROM base_video_alerts a
             LEFT JOIN base_video_cameras c ON c.ID = a.CAMERA_ID
             WHERE a.STATE = 0 AND a.LEVEL = 1 AND a.ACK_AT = 0"
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $row) {
            $cam = [
                'ID' => (int)$row['CAMERA_ID'],
                'POST_ID' => (int)($row['POST_ID'] ?? $row['CAM_POST'] ?? 0),
                'SETTINGS_JSON' => (string)($row['SETTINGS_JSON'] ?? ''),
            ];
            $reaction = VideoReaction::effective($cam);
            if (!VideoReaction::isCascade($reaction)) {
                continue;
            }
            $after = (int)$reaction['escalate_after_sec'];
            if (time() - (int)$row['DT'] < $after) {
                continue;
            }
            Database::pdo()->prepare('UPDATE base_video_alerts SET LEVEL = 2 WHERE ID = ?')->execute([(int)$row['ID']]);
            $postId = (int)($row['POST_ID'] ?? $cam['POST_ID']);
            if ($postId > 0) {
                $zs = VideoZoneState::read($postId);
                $zs['state'] = VideoZoneState::ALERT_L2;
                VideoZoneState::write($postId, $zs);
            }
            if (class_exists(EventBus::class, false) && !VideoReaction::suppressExternal($reaction)) {
                EventBus::emit('video.alert.escalated', [
                    'alert_id' => (int)$row['ID'],
                    'camera_id' => (int)$row['CAMERA_ID'],
                    'post_id' => $postId,
                    'level' => 2,
                    'kind' => (string)$row['KIND'],
                    'message' => (string)$row['MESSAGE'],
                    'paths' => self::framePaths($row),
                    'reaction_mode' => $reaction['mode'],
                ]);
            }
            $n++;
        }

        return $n;
    }

    /** Open alerts without ack (for cascade UI). @return list<array<string,mixed>> */
    public static function openUnacked(int $limit = 50): array
    {
        $sql = 'SELECT a.*, c.NAME AS CAMERA_NAME FROM base_video_alerts a
                LEFT JOIN base_video_cameras c ON c.ID = a.CAMERA_ID
                WHERE a.STATE = 0';
        if (Database::columnExists('base_video_alerts', 'ACK_AT')) {
            $sql .= ' AND (a.ACK_AT = 0 OR a.ACK_AT IS NULL)';
        }
        $sql .= ' ORDER BY a.ID DESC LIMIT ' . max(1, min(200, $limit));

        return Database::pdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        $st = Database::pdo()->prepare(
            'SELECT a.*, c.NAME AS CAMERA_NAME FROM base_video_alerts a
             LEFT JOIN base_video_cameras c ON c.ID = a.CAMERA_ID WHERE a.ID = ?'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    public static function setState(int $id, int $state): void
    {
        Database::pdo()->prepare('UPDATE base_video_alerts SET STATE = ? WHERE ID = ?')->execute([$state, $id]);
    }

    /**
     * Alerts attributed to a staff member within [from, to).
     *
     * @return list<array<string, mixed>>
     */
    public static function forStaff(int $staffId, int $from, int $to, int $limit = 100): array
    {
        $st = Database::pdo()->prepare(
            'SELECT a.*, c.NAME AS CAMERA_NAME FROM base_video_alerts a
             LEFT JOIN base_video_cameras c ON c.ID = a.CAMERA_ID
             WHERE a.STAFF_ID = ? AND a.DT >= ? AND a.DT < ? ORDER BY a.DT ASC LIMIT ?'
        );
        $st->bindValue(1, $staffId, PDO::PARAM_INT);
        $st->bindValue(2, $from, PDO::PARAM_INT);
        $st->bindValue(3, $to, PDO::PARAM_INT);
        $st->bindValue(4, $limit, PDO::PARAM_INT);
        $st->execute();

        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** Existing frame files of an alert (absolute paths), at most $max. @return list<string> */
    public static function framesAbs(array $alert, int $max = 10): array
    {
        return self::existingFiles(self::framePaths($alert), $max);
    }

    /** Relative storage paths → existing absolute files (bot attachments). @param array<mixed> $rels @return list<string> */
    public static function existingFiles(array $rels, int $max = 10): array
    {
        $out = [];
        foreach ($rels as $rel) {
            $rel = trim((string)$rel);
            if ($rel === '') {
                continue;
            }
            $abs = VideoStorage::abs($rel);
            if (is_file($abs)) {
                $out[] = $abs;
            }
            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }

    /** @return list<string> */
    public static function framePaths(array $alert): array
    {
        $arr = json_decode((string)($alert['FRAME_PATHS_JSON'] ?? ''), true);
        if (!is_array($arr)) {
            return [];
        }

        return array_values(array_filter(array_map(static fn ($p): string => trim((string)$p), $arr), static fn (string $p): bool => $p !== ''));
    }

    public static function markNotified(int $id): void
    {
        $st = Database::pdo()->prepare('UPDATE base_video_alerts SET NOTIFIED = 1 WHERE ID = ?');
        $st->execute([$id]);
    }

    /** @return list<array<string, mixed>> */
    public static function recent(int $limit = 100, ?int $cameraId = null): array
    {
        if ($cameraId !== null && $cameraId > 0) {
            $st = Database::pdo()->prepare(
                'SELECT a.*, c.NAME AS CAMERA_NAME FROM base_video_alerts a
                 LEFT JOIN base_video_cameras c ON c.ID = a.CAMERA_ID
                 WHERE a.CAMERA_ID = ? ORDER BY a.ID DESC LIMIT ?'
            );
            $st->bindValue(1, $cameraId, PDO::PARAM_INT);
            $st->bindValue(2, $limit, PDO::PARAM_INT);
            $st->execute();
        } else {
            $st = Database::pdo()->prepare(
                'SELECT a.*, c.NAME AS CAMERA_NAME FROM base_video_alerts a
                 LEFT JOIN base_video_cameras c ON c.ID = a.CAMERA_ID
                 ORDER BY a.ID DESC LIMIT ?'
            );
            $st->bindValue(1, $limit, PDO::PARAM_INT);
            $st->execute();
        }

        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** Paths referenced by alerts (must not purge). @return array<string, true> */
    public static function protectedPaths(): array
    {
        $rows = Database::pdo()->query('SELECT FRAME_PATHS_JSON FROM base_video_alerts')->fetchAll(PDO::FETCH_COLUMN);
        $out = [];
        foreach ($rows as $raw) {
            if (!is_string($raw) || $raw === '') {
                continue;
            }
            $arr = json_decode($raw, true);
            if (!is_array($arr)) {
                continue;
            }
            foreach ($arr as $p) {
                $p = trim((string)$p);
                if ($p !== '') {
                    $out[$p] = true;
                }
            }
        }

        return $out;
    }
}
