<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Optional reaction modes for presence alerts (domain-agnostic).
 *   group_appeals (default) — one-shot notify + appeals
 *   cascade — L1 ack → escalate L2
 */
final class VideoReaction
{
    public const MODE_GROUP = 'group_appeals';
    public const MODE_CASCADE = 'cascade';

    /** Latency presets (seconds until alert), not vertical labels. */
    public const LATENCY = [
        'A' => 30,
        'B' => 60,
        'C' => 120,
    ];

    /**
     * Effective reaction block: camera settings.reaction, else post, else defaults.
     *
     * @param array<string,mixed> $cam
     * @return array<string,mixed>
     */
    public static function effective(array $cam): array
    {
        $own = json_decode((string)($cam['SETTINGS_JSON'] ?? ''), true);
        if (is_array($own) && is_array($own['reaction'] ?? null) && $own['reaction'] !== []) {
            return self::normalize($own['reaction']);
        }
        $postId = (int)($cam['POST_ID'] ?? 0);
        $post = $postId > 0 ? VideoPostsRepository::find($postId) : null;
        if ($post) {
            $ps = json_decode((string)($post['SETTINGS_JSON'] ?? ''), true);
            if (is_array($ps) && is_array($ps['reaction'] ?? null)) {
                return self::normalize($ps['reaction']);
            }
        }

        return self::normalize([]);
    }

    /**
     * @param array<string,mixed> $raw
     * @return array{
     *   mode:string,auto_clear:bool,clear_seconds:int,escalate_after_sec:int,
     *   blind_after_sec:int,required_n:int,latency_class:string,latency_seconds:int,
     *   zone_closed:bool,presentation:bool,recipients:array<string,list<int>>
     * }
     */
    public static function normalize(array $raw): array
    {
        $mode = (string)($raw['mode'] ?? self::MODE_GROUP);
        if ($mode !== self::MODE_CASCADE) {
            $mode = self::MODE_GROUP;
        }
        $class = strtoupper(trim((string)($raw['latency_class'] ?? '')));
        $latency = (int)($raw['latency_seconds'] ?? 0);
        if ($latency <= 0 && isset(self::LATENCY[$class])) {
            $latency = self::LATENCY[$class];
        }
        if ($latency <= 0) {
            $latency = 0;
        }
        $recipients = is_array($raw['recipients'] ?? null) ? $raw['recipients'] : [];
        $normRecipients = [];
        foreach (['l1', 'l2', 'observers', 'tech'] as $k) {
            $ids = [];
            foreach (is_array($recipients[$k] ?? null) ? $recipients[$k] : [] as $v) {
                $n = (int)$v;
                if ($n > 0) {
                    $ids[$n] = $n;
                }
            }
            $normRecipients[$k] = array_values($ids);
        }

        return [
            'mode' => $mode,
            'auto_clear' => !empty($raw['auto_clear']),
            'clear_seconds' => max(1, min(600, (int)($raw['clear_seconds'] ?? 5))),
            'escalate_after_sec' => max(10, min(3600, (int)($raw['escalate_after_sec'] ?? 60))),
            'blind_after_sec' => max(10, min(3600, (int)($raw['blind_after_sec'] ?? 60))),
            'required_n' => max(1, min(16, (int)($raw['required_n'] ?? 1))),
            'latency_class' => isset(self::LATENCY[$class]) ? $class : '',
            'latency_seconds' => $latency,
            'zone_closed' => !empty($raw['zone_closed']),
            'presentation' => !empty($raw['presentation']),
            'recipients' => $normRecipients,
        ];
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    public static function mergeFromPost(array $post, array $settings): array
    {
        if (empty($post['reaction_form'])) {
            return $settings;
        }
        $r = is_array($settings['reaction'] ?? null) ? $settings['reaction'] : [];
        if (isset($post['reaction_mode'])) {
            $r['mode'] = (string)$post['reaction_mode'] === self::MODE_CASCADE
                ? self::MODE_CASCADE
                : self::MODE_GROUP;
        }
        $r['auto_clear'] = !empty($post['reaction_auto_clear']) ? 1 : 0;
        if (isset($post['reaction_clear_seconds'])) {
            $r['clear_seconds'] = (int)$post['reaction_clear_seconds'];
        }
        if (isset($post['reaction_escalate_after_sec'])) {
            $r['escalate_after_sec'] = (int)$post['reaction_escalate_after_sec'];
        }
        if (isset($post['reaction_blind_after_sec'])) {
            $r['blind_after_sec'] = (int)$post['reaction_blind_after_sec'];
        }
        if (isset($post['reaction_required_n'])) {
            $r['required_n'] = (int)$post['reaction_required_n'];
        }
        if (isset($post['reaction_latency_class'])) {
            $r['latency_class'] = (string)$post['reaction_latency_class'];
            if (isset(self::LATENCY[$r['latency_class']])) {
                $r['latency_seconds'] = self::LATENCY[$r['latency_class']];
            }
        }
        if (isset($post['reaction_latency_seconds']) && (string)$post['reaction_latency_class'] === 'custom') {
            $r['latency_class'] = '';
            $r['latency_seconds'] = (int)$post['reaction_latency_seconds'];
        }
        $r['zone_closed'] = !empty($post['reaction_zone_closed']) ? 1 : 0;
        $r['presentation'] = !empty($post['reaction_presentation']) ? 1 : 0;
        $recipients = is_array($r['recipients'] ?? null) ? $r['recipients'] : [];
        foreach (['l1', 'l2', 'observers', 'tech'] as $k) {
            $key = 'reaction_recipients_' . $k;
            if (array_key_exists($key, $post) || !empty($post['reaction_form'])) {
                $raw = $post[$key] ?? [];
                if (is_string($raw)) {
                    $raw = preg_split('/[\s,;]+/', $raw) ?: [];
                }
                $ids = [];
                foreach (is_array($raw) ? $raw : [] as $v) {
                    $n = (int)$v;
                    if ($n > 0) {
                        $ids[$n] = $n;
                    }
                }
                $recipients[$k] = array_values($ids);
            }
        }
        $r['recipients'] = $recipients;
        $settings['reaction'] = self::normalize($r);

        return $settings;
    }

    public static function isCascade(array $reaction): bool
    {
        return ($reaction['mode'] ?? '') === self::MODE_CASCADE;
    }

    public static function suppressExternal(array $reaction): bool
    {
        return !empty($reaction['presentation']);
    }
}
