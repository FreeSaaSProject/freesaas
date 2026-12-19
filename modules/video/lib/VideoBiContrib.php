<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * BI datasets / recipes / link targets for post presence analytics (via BiPanel).
 */
final class VideoBiContrib
{
    /** @param mixed $payload @return array<string,mixed> */
    public static function onDatasets($payload): array
    {
        if (!is_array($payload) || !class_exists('BiDatasetCatalog', false)) {
            return is_array($payload) ? $payload : ['datasets' => []];
        }
        if (!Database::tableExists('base_video_alerts')) {
            return $payload;
        }
        $list = is_array($payload['datasets'] ?? null) ? $payload['datasets'] : [];

        $list[] = BiDatasetCatalog::define(
            'video_alerts',
            'Video presence alerts',
            'base_video_alerts',
            'video',
            [
                'period_field' => 'DT',
                'period_kind' => 'inclusive_dt',
                'filters' => [
                    'camera' => 'CAMERA_ID',
                    'post' => 'POST_ID',
                ],
                'fields' => [
                    ['id' => 'id', 'col' => 'ID', 'type' => 'int', 'agg' => true],
                    ['id' => 'camera_id', 'col' => 'CAMERA_ID', 'type' => 'int'],
                    ['id' => 'post_id', 'col' => 'POST_ID', 'type' => 'int'],
                    ['id' => 'dt', 'col' => 'DT', 'type' => 'int'],
                    ['id' => 'kind', 'col' => 'KIND', 'type' => 'string'],
                    ['id' => 'level', 'col' => 'LEVEL', 'type' => 'int'],
                    ['id' => 'state', 'col' => 'STATE', 'type' => 'int'],
                    ['id' => 'staff_id', 'col' => 'STAFF_ID', 'type' => 'int'],
                    ['id' => 'ack_at', 'col' => 'ACK_AT', 'type' => 'int'],
                    ['id' => 'ack_by', 'col' => 'ACK_BY', 'type' => 'int'],
                    ['id' => 'ack_outcome', 'col' => 'ACK_OUTCOME', 'type' => 'string'],
                ],
                'joins' => [],
            ]
        );

        if (Database::tableExists('base_video_detections')) {
            $list[] = BiDatasetCatalog::define(
                'video_detections',
                'Video detection samples',
                'base_video_detections',
                'video',
                [
                    'period_field' => 'DT',
                    'period_kind' => 'inclusive_dt',
                    'filters' => [
                        'camera' => 'CAMERA_ID',
                    ],
                    'fields' => [
                        ['id' => 'id', 'col' => 'ID', 'type' => 'int', 'agg' => true],
                        ['id' => 'camera_id', 'col' => 'CAMERA_ID', 'type' => 'int'],
                        ['id' => 'dt', 'col' => 'DT', 'type' => 'int'],
                        ['id' => 'alert_id', 'col' => 'ALERT_ID', 'type' => 'int'],
                        ['id' => 'bytes', 'col' => 'BYTES', 'type' => 'int', 'agg' => true],
                    ],
                    'joins' => [],
                ]
            );
        }

        $payload['datasets'] = $list;

        return $payload;
    }

    /** @param mixed $payload @return array<string,mixed> */
    public static function onRecipes($payload): array
    {
        if (!is_array($payload)) {
            return ['recipes' => []];
        }
        $list = is_array($payload['recipes'] ?? null) ? $payload['recipes'] : [];
        $dir = base_path('modules/video/recipes/bi');
        foreach (['video_absence_hours', 'video_ack_latency'] as $id) {
            $path = $dir . '/' . $id . '.json';
            if (is_file($path)) {
                $list[] = [
                    'id' => $id,
                    'module' => 'video',
                    'path' => $path,
                ];
            }
        }
        $payload['recipes'] = $list;

        return $payload;
    }

    /** @param mixed $payload @return array<string,mixed> */
    public static function onLinkTargets($payload): array
    {
        if (!is_array($payload)) {
            return ['targets' => []];
        }
        $list = is_array($payload['targets'] ?? null) ? $payload['targets'] : [];
        $list[] = [
            'id' => 'video.alerts',
            'module' => 'video',
            'label' => 'video.menu.alerts',
            'path' => '/video/alerts',
            'permission' => 'video.view',
        ];
        $list[] = [
            'id' => 'video.presence',
            'module' => 'video',
            'label' => 'video.menu.presence',
            'path' => '/video/presence',
            'permission' => 'video.view',
        ];
        $payload['targets'] = $list;

        return $payload;
    }
}
