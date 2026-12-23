<?php
declare(strict_types=1);

/**
 * Advisor provider (EventBus advisor.collect / advisor.deep_steps). The live part is cheap (applied profile vs
 * settings); the full audit runs only in the advisor's "Recalculate" job. Facts and counts only.
 */
final class SecurityAdvisor
{
    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function collect($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        try {
            $applied = SecurityProfiles::current();
            if ($applied !== SecurityProfiles::DEFAULT) {
                $drift = count(array_filter(SecurityProfiles::diff($applied), static fn (array $r): bool => $r['status'] === 'differs'));
                if ($drift > 0) {
                    $items[] = self::item('security.profile_drift', 'warn', t('security.advisor.drift.title', ['n' => (string)$drift, 'profile' => $applied]), t('security.advisor.drift.detail'), t('security.advisor.drift.why'), t('security.advisor.drift.risk'));
                }
            }
        } catch (Throwable $e) {
            error_log('[security advisor] ' . $e->getMessage());
        }
        $payload['items'] = $items;

        return $payload;
    }

    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function deepSteps($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $payload['steps'][] = [
            'id' => 'security.audit',
            'label' => t('security.advisor.step'),
            'run' => static function (): array {
                $a = SecurityAudit::run();
                $s = $a['summary'];
                if ($s['fail'] === 0 && $s['warn'] === 0) {
                    return [];
                }

                return [self::item(
                    'security.audit_findings',
                    $s['fail'] > 0 ? 'warn' : 'info',
                    t('security.advisor.audit.title', ['fail' => (string)$s['fail'], 'warn' => (string)$s['warn']]),
                    t('security.advisor.audit.detail', ['profile' => (string)$a['profile']]),
                    t('security.advisor.audit.why'),
                    t('security.advisor.audit.risk')
                )];
            },
        ];

        return $payload;
    }

    /** @return array<string,mixed> */
    private static function item(string $id, string $severity, string $title, string $detail, string $why, string $risk): array
    {
        return [
            'id' => $id,
            'owner' => 'security',
            'severity' => $severity,
            'title' => $title,
            'detail' => $detail,
            'why' => $why,
            'risk' => $risk,
            'href' => '/advisor?tab=audit',
            'capability' => 'SUPERADMIN_ACCESS',
        ];
    }
}
