<?php
declare(strict_types=1);

/**
 * Advisor hub panels: protection measures, configuration audit, access and exports.
 * Advisor emits `advisor.hub`; this class fills html/json when the tab belongs to security.
 */
final class SecurityHub
{
    public const TABS = ['measures', 'audit', 'access'];

    /**
     * @param mixed $payload
     * @return array<string,mixed>
     */
    public static function onHub($payload): array
    {
        if (!is_array($payload)) {
            return ['handled' => false];
        }
        $tab = (string)($payload['tab'] ?? '');
        if (!in_array($tab, self::TABS, true)) {
            return $payload;
        }
        if (!Auth::check() || !Auth::can('security.view')) {
            $payload['handled'] = true;
            $payload['denied'] = true;
            $payload['html'] = '<p class="muted">' . e(t('security.hub.need_view')) . '</p>';

            return $payload;
        }
        if (class_exists('Assets', false)) {
            Assets::need('security');
        }
        if ($tab === 'measures') {
            return self::measures($payload);
        }
        if ($tab === 'audit') {
            return self::audit($payload);
        }

        return self::access($payload);
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private static function measures(array $payload): array
    {
        $posture = SecurityPosture::items();
        $payload['handled'] = true;
        $payload['json'] = ['ok' => true, 'posture' => $posture];
        $payload['html'] = View::capture('hub_measures', ['posture' => $posture], 'security');

        return $payload;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private static function audit(array $payload): array
    {
        $requested = strtolower(trim((string)($_GET['profile'] ?? '')));
        $profiles = SecurityProfiles::all();
        if ($requested !== '' && !isset($profiles[$requested])) {
            $requested = '';
        }
        $audit = SecurityAudit::run($requested === '' ? null : $requested);
        $format = strtolower((string)($_GET['format'] ?? ''));
        if ($format === 'md' || $format === 'markdown') {
            $payload['handled'] = true;
            $payload['download'] = [
                'content_type' => 'text/markdown; charset=utf-8',
                'filename' => 'security-assessment-' . date('Ymd') . '.md',
                'body' => SecurityReport::markdown($audit),
            ];

            return $payload;
        }
        $preview = $audit['profile'] !== SecurityProfiles::DEFAULT ? SecurityProfiles::apply($audit['profile'], true) : null;
        $payload['handled'] = true;
        $payload['json'] = [
            'ok' => true,
            'audit' => $audit,
            'profiles' => array_values(array_map(static fn (array $p): array => ['id' => $p['id'], 'settings' => count($p['settings']), 'extends' => $p['extends']], $profiles)),
            'profile_preview' => $preview,
        ];
        $payload['html'] = View::capture('hub_audit', [
            'audit' => $audit,
            'profiles' => $profiles,
            'preview' => $preview,
            'canApply' => Auth::capability('SUPERADMIN_ACCESS'),
        ], 'security');

        return $payload;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private static function access(array $payload): array
    {
        $days = max(1, min(365, (int)($_GET['days'] ?? 30)));
        $data = SecurityAccess::build($days);
        $payload['handled'] = true;
        $payload['json'] = ['ok' => true] + $data;
        $payload['html'] = View::capture('hub_access', [
            'sections' => $data['sections'],
            'exports' => $data['exports'],
            'days' => $days,
        ], 'security');

        return $payload;
    }
}
