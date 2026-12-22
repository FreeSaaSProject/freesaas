<?php
declare(strict_types=1);

/**
 * Read-only view of the hardening keys that are off by default: effective value vs recommended.
 * Informational — nothing here changes a setting, and "attention" does not mean the system is unsafe,
 * only that an optional control is not switched on (see docs/security/hardening-checklist.md).
 */
final class SecurityPosture
{
    /**
     * @return list<array{section:string,key:string,module:string,recommended:string,current:string,status:string,hint:string}>
     */
    public static function items(): array
    {
        $rows = [
            ['security', 'ai_egress_mode', 'core', ['enforce'], ['observe'], 'off', 'security.posture.hint.ai_egress_mode'],
            ['app', 'secret_file_mode', 'core', ['0600'], [], '', 'security.posture.hint.secret_file_mode'],
            ['app', 'login_uniform_errors', 'core', ['1'], [], '0', 'security.posture.hint.login_uniform_errors'],
            ['app', 'worker_token_header_only', 'core', ['1'], [], '0', 'security.posture.hint.worker_token_header_only'],
            ['app', 'oauth_revoke_on_epoch', 'llm', ['1'], [], '0', 'security.posture.hint.oauth_revoke_on_epoch'],
            ['app', 'outbound_guard_integrations', 'core', ['1'], [], '0', 'security.posture.hint.outbound_guard_integrations'],
            ['llm', 'oauth_agents_allowed', 'llm', ['!*'], [], '*', 'security.posture.hint.oauth_agents_allowed'],
            ['llm', 'oauth_superadmin_ops', 'llm', ['deny'], [], 'allow', 'security.posture.hint.oauth_superadmin_ops'],
            ['llm', 'oauth_refresh_reuse', 'llm', ['revoke'], ['log'], 'log', 'security.posture.hint.oauth_refresh_reuse'],
            ['llm', 'profile_fallback', 'llm', ['0'], [], '1', 'security.posture.hint.profile_fallback'],
            ['mail', 'sends_scope_strict', 'mail', ['1'], [], '0', 'security.posture.hint.sends_scope_strict'],
            ['backups', 'encrypt', 'backups', ['1'], [], '0', 'security.posture.hint.backups_encrypt'],
            ['backups', 'ftp_ssl', 'backups', ['1'], [], '0', 'security.posture.hint.backups_ftp_ssl'],
        ];
        $out = [];
        foreach ($rows as [$section, $key, $module, $good, $partial, $default, $hint]) {
            if ($module !== 'core' && !Config::moduleEnabled($module)) {
                continue;
            }
            $raw = Config::get($section, $key, null);
            $current = $raw === null ? '' : trim((string)$raw);
            $effective = $current === '' ? $default : $current;
            $status = (in_array($effective, $good, true) || (in_array('!*', $good, true) && $effective !== '*')) ? 'ok' : (in_array($effective, $partial, true) ? 'partial' : 'attention');
            $out[] = [
                'section' => $section,
                'key' => $key,
                'module' => $module,
                'recommended' => $good[0] === '!*' ? t('security.posture.not_all') : $good[0],
                'current' => $current === '' ? ($default === '' ? '—' : $default . ' (' . t('security.posture.default') . ')') : $current,
                'status' => $status,
                'hint' => $hint,
            ];
        }

        return $out;
    }
}
