<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Per-post presence state machine (file + ZONE_STATE column).
 * States: present, countdown, alert_open, alert_l1, alert_l2, returned, zone_closed, zone_blind.
 */
final class VideoZoneState
{
    public const PRESENT = 'present';
    public const COUNTDOWN = 'countdown';
    public const ALERT_OPEN = 'alert_open';
    public const ALERT_L1 = 'alert_l1';
    public const ALERT_L2 = 'alert_l2';
    public const RETURNED = 'returned';
    public const ZONE_CLOSED = 'zone_closed';
    public const ZONE_BLIND = 'zone_blind';

    /** @return array{state:string,absent_since:int,present_streak:int,last_class_count:int,updated_at:int,open_alert_id:int} */
    public static function read(int $postId): array
    {
        $defaults = [
            'state' => self::PRESENT,
            'absent_since' => 0,
            'present_streak' => 0,
            'last_class_count' => 0,
            'updated_at' => 0,
            'open_alert_id' => 0,
        ];
        if ($postId <= 0) {
            return $defaults;
        }
        $path = self::path($postId);
        if (!is_file($path)) {
            return $defaults;
        }
        $raw = @file_get_contents($path);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return $defaults;
        }

        return array_merge($defaults, [
            'state' => (string)($data['state'] ?? self::PRESENT),
            'absent_since' => (int)($data['absent_since'] ?? 0),
            'present_streak' => (int)($data['present_streak'] ?? 0),
            'last_class_count' => (int)($data['last_class_count'] ?? 0),
            'updated_at' => (int)($data['updated_at'] ?? 0),
            'open_alert_id' => (int)($data['open_alert_id'] ?? 0),
        ]);
    }

    /** @param array<string,mixed> $state */
    public static function write(int $postId, array $state): void
    {
        if ($postId <= 0) {
            return;
        }
        $dir = VideoStorage::ensureSub('zone_state');
        $path = $dir . '/' . $postId . '.json';
        $state['updated_at'] = time();
        file_put_contents($path, (string)json_encode($state, JSON_UNESCAPED_UNICODE));
        if (Database::columnExists('base_video_posts', 'ZONE_STATE')) {
            Database::pdo()->prepare('UPDATE base_video_posts SET ZONE_STATE = ?, UPDATED_AT = ? WHERE ID = ?')
                ->execute([(string)($state['state'] ?? self::PRESENT), time(), $postId]);
        }
    }

    private static function path(int $postId): string
    {
        return VideoStorage::ensureSub('zone_state') . '/' . $postId . '.json';
    }

    /**
     * Apply detections for one camera belonging to a post; may open/clear alerts.
     *
     * @param array<string,mixed> $cam
     * @param list<array<string,mixed>> $detections
     * @param list<string> $paths evidence frames
     * @return int alert id created (0 = none)
     */
    public static function onDetections(
        array $cam,
        array $detections,
        array $paths,
        int $dt,
        array $classes = []
    ): int {
        $postId = (int)($cam['POST_ID'] ?? 0);
        $reaction = VideoReaction::effective($cam);
        if (!empty($reaction['zone_closed'])) {
            if ($postId > 0) {
                self::write($postId, [
                    'state' => self::ZONE_CLOSED,
                    'absent_since' => 0,
                    'present_streak' => 0,
                    'last_class_count' => 0,
                    'open_alert_id' => 0,
                ]);
            }

            return 0;
        }

        $targetClass = self::watchedClass($cam);
        $count = $targetClass !== ''
            ? VideoRules::countClass($detections, $targetClass, $classes)
            : 0;
        $need = (int)$reaction['required_n'];
        $present = $count >= $need;

        if ($postId <= 0) {
            return 0;
        }

        $st = self::read($postId);
        $latency = (int)$reaction['latency_seconds'];
        // When latency preset is set, use it as soft countdown before rules fire;
        // oper rules (minutes=) remain the primary alert creators in VideoRules.

        if ($present) {
            $streak = (int)$st['present_streak'] + 1;
            $clearSec = (int)$reaction['clear_seconds'];
            $samplesNeeded = max(1, (int)ceil($clearSec / 6)); // ~6s sample interval default
            if (!empty($reaction['auto_clear']) && (int)$st['open_alert_id'] > 0 && $streak >= $samplesNeeded) {
                VideoAlertsRepository::clearByPresence((int)$st['open_alert_id']);
                $st['open_alert_id'] = 0;
                $st['state'] = self::RETURNED;
            } elseif ((int)$st['open_alert_id'] === 0) {
                $st['state'] = self::PRESENT;
            }
            $st['present_streak'] = $streak;
            $st['absent_since'] = 0;
            $st['last_class_count'] = $count;
            self::write($postId, $st);

            return 0;
        }

        // Absent
        $st['present_streak'] = 0;
        $st['last_class_count'] = $count;
        if ((int)$st['absent_since'] <= 0) {
            $st['absent_since'] = $dt > 0 ? $dt : time();
            $st['state'] = self::COUNTDOWN;
        } elseif ($latency > 0 && (time() - (int)$st['absent_since']) >= $latency
            && (int)$st['open_alert_id'] === 0
            && $st['state'] === self::COUNTDOWN
            && VideoRules::effective($cam) === []) {
            // Soft fire when no text rules but latency preset is configured.
            $level = VideoReaction::isCascade($reaction) ? 1 : 0;
            $kind = VideoRules::KIND_PREFIX . 'absent';
            $msg = t('video.rules.msg.absent', [
                'class' => $targetClass !== '' ? $targetClass : 'staff',
                'ticks' => 1,
            ]);
            $staff = VideoDuty::resolve($cam, $dt);
            $meta = [
                'zone_state' => self::ALERT_OPEN,
                'required_n' => $need,
                'count' => $count,
            ];
            if ($staff !== null) {
                $meta['staff_id'] = $staff['id'];
                $meta['staff_name'] = $staff['name'];
            }
            $alertId = VideoAlertsRepository::create(
                (int)$cam['ID'],
                $kind,
                $msg,
                $paths,
                $meta,
                $dt,
                $staff['id'] ?? 0,
                $level,
                $postId
            );
            $st['open_alert_id'] = $alertId;
            $st['state'] = VideoReaction::isCascade($reaction) ? self::ALERT_L1 : self::ALERT_OPEN;
            self::write($postId, $st);
            if (class_exists(EventBus::class, false) && !VideoReaction::suppressExternal($reaction)) {
                EventBus::emit('video.alert.created', [
                    'alert_id' => $alertId,
                    'camera_id' => (int)$cam['ID'],
                    'post_id' => $postId,
                    'kind' => $kind,
                    'message' => $msg,
                    'paths' => $paths,
                    'meta' => $meta,
                    'dt' => $dt,
                    'level' => $level,
                    'staff_id' => $staff['id'] ?? 0,
                    'staff_name' => $staff['name'] ?? '',
                    'reaction_mode' => $reaction['mode'],
                ]);
            }

            return $alertId;
        } elseif ((int)$st['open_alert_id'] > 0) {
            $st['state'] = VideoReaction::isCascade($reaction) && (int)(VideoAlertsRepository::find((int)$st['open_alert_id'])['LEVEL'] ?? 0) >= 2
                ? self::ALERT_L2
                : (VideoReaction::isCascade($reaction) ? self::ALERT_L1 : self::ALERT_OPEN);
        }
        self::write($postId, $st);

        return 0;
    }

    /** Attach an alert opened by VideoRules to the zone state. */
    public static function attachAlert(int $postId, int $alertId, array $reaction): void
    {
        if ($postId <= 0 || $alertId <= 0) {
            return;
        }
        $st = self::read($postId);
        $st['open_alert_id'] = $alertId;
        $st['state'] = VideoReaction::isCascade($reaction) ? self::ALERT_L1 : self::ALERT_OPEN;
        if ((int)$st['absent_since'] <= 0) {
            $st['absent_since'] = time();
        }
        self::write($postId, $st);
    }

    /** Mark zone blind (no frames while schedule active). @return int new tech alert id */
    public static function markBlind(array $cam, array $reaction): int
    {
        $postId = (int)($cam['POST_ID'] ?? 0);
        if ($postId <= 0 || !empty($reaction['zone_closed']) || VideoReaction::suppressExternal($reaction)) {
            return 0;
        }
        $st = self::read($postId);
        if ($st['state'] === self::ZONE_BLIND && (int)$st['open_alert_id'] > 0) {
            return 0;
        }
        $kind = 'tech:blind';
        $msg = t('video.zone.blind_msg', ['camera' => (string)($cam['NAME'] ?? ('#' . (int)$cam['ID']))]);
        $id = VideoAlertsRepository::create(
            (int)$cam['ID'],
            $kind,
            $msg,
            [],
            ['blind_after_sec' => (int)$reaction['blind_after_sec']],
            time(),
            0,
            0,
            $postId
        );
        $st['state'] = self::ZONE_BLIND;
        $st['open_alert_id'] = $id;
        self::write($postId, $st);
        if (class_exists(EventBus::class, false)) {
            EventBus::emit('video.alert.created', [
                'alert_id' => $id,
                'camera_id' => (int)$cam['ID'],
                'post_id' => $postId,
                'kind' => $kind,
                'message' => $msg,
                'paths' => [],
                'level' => 0,
                'reaction_mode' => $reaction['mode'],
            ]);
        }

        return $id;
    }

    /** Watched class from first absent rule, else first model class name. */
    public static function watchedClass(array $cam): string
    {
        foreach (VideoRules::effective($cam) as $rule) {
            if (($rule['type'] ?? '') === 'absent' && trim((string)($rule['class'] ?? '')) !== '') {
                return (string)$rule['class'];
            }
        }
        $modelId = (int)($cam['MODEL_ID'] ?? 0);
        if ($modelId <= 0) {
            $postId = (int)($cam['POST_ID'] ?? 0);
            $post = $postId > 0 ? VideoPostsRepository::find($postId) : null;
            $modelId = $post ? (int)$post['MODEL_ID'] : 0;
        }
        if ($modelId > 0) {
            $m = VideoModelsRepository::find($modelId);
            if ($m) {
                $classes = json_decode((string)($m['CLASSES_JSON'] ?? ''), true);
                if (is_array($classes) && isset($classes[0])) {
                    $c0 = $classes[0];
                    if (is_array($c0)) {
                        return (string)($c0['name'] ?? $c0['label'] ?? '');
                    }
                }
            }
        }

        return 'staff';
    }
}
