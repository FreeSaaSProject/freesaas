<?php
declare(strict_types=1);

/**
 * EventBus subscribers of the security module. Platform and modules only announce facts through generic
 * events; this class decides what is worth keeping. Journaling never breaks a request: every handler
 * swallows its own errors (the LLM guard fails closed in enforce mode, see AiEgress).
 */
final class SecurityListeners
{
    /**
     * Settings whose change is a policy decision worth journaling (`policy.changed`).
     * section => keys. Secret-bearing keys are never listed.
     */
    public const WATCHED_CONFIG = [
        'app' => [
            'secret_file_mode', 'login_uniform_errors', 'worker_token_header_only', 'oauth_revoke_on_epoch',
            'outbound_guard_integrations', 'outbound_allow_private', 'agent_allow_delete',
            'session_idle_minutes', 'session_remember_days', 'trusted_proxies', 'demo_readonly', 'secrets_encrypt',
        ],
        'llm' => ['profile_fallback', 'oauth_dcr_enabled', 'oauth_dcr_max', 'oauth_agents_allowed', 'oauth_refresh_reuse', 'oauth_superadmin_ops', 'oauth_deny_classes', 'oauth_deny_modules', 'oauth_deny_ops', 'model_superadmin_ops', 'model_deny_classes', 'model_deny_modules', 'model_deny_ops'],
        'mail' => ['sends_scope_strict'],
        'backups' => ['encrypt', 'ftp_ssl', 'verify_on_restore'],
        'security' => [
            'ai_egress_mode', 'ai_egress_block_classes', 'ai_egress_action', 'ai_egress_trusted_hosts',
            'ai_egress_external', 'packs_disabled', 'retention_days', 'profile',
        ],
    ];

    public static function isWatchedConfig(string $section, string $key): bool
    {
        return in_array($key, self::WATCHED_CONFIG[strtolower($section)] ?? [], true);
    }

    /** `security.event` — any module may report a fact: type, severity, user_id, ip, data. */
    public static function onSecurityEvent($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $type = substr(preg_replace('/[^a-z0-9_.\-]/', '', strtolower((string)($payload['type'] ?? ''))) ?? '', 0, 64);
        SecurityEventsRepository::log([
            'type' => $type,
            'severity' => (string)($payload['severity'] ?? 'info'),
            'user_id' => (int)($payload['user_id'] ?? self::userId()),
            'ip' => (string)($payload['ip'] ?? self::ip()),
            'data' => is_array($payload['data'] ?? null) ? $payload['data'] : [],
        ]);
        if ($type === 'db.restore' || $type === 'db.restore.failed' || strncmp($type, 'db.drop', 7) === 0) {
            SecurityJournal::reconcile();
        }

        return $payload;
    }

    public static function onLogin($payload)
    {
        if (is_array($payload)) {
            SecurityEventsRepository::log([
                'type' => 'auth.login',
                'user_id' => (int)($payload['user_id'] ?? 0),
                'ip' => self::ip(),
                'subject' => (string)($payload['login'] ?? ''),
            ]);
        }

        return $payload;
    }

    public static function onLogout($payload)
    {
        if (is_array($payload)) {
            SecurityEventsRepository::log([
                'type' => 'auth.logout',
                'user_id' => (int)($payload['user_id'] ?? 0),
                'ip' => self::ip(),
            ]);
        }

        return $payload;
    }

    /**
     * `core.auth.login_failed` (login, status). The attempted login is kept only when it names a real
     * account; otherwise a short hash, because people sometimes type a password into the login field.
     */
    public static function onLoginFailed($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        try {
            $login = trim((string)($payload['login'] ?? ''));
            $status = (string)($payload['status'] ?? '');
            $st = Database::pdo()->prepare('SELECT id FROM base_users WHERE login = ? LIMIT 1');
            $st->execute([$login]);
            $uid = (int)$st->fetchColumn();
            $data = ['status' => $status];
            if ($uid > 0) {
                $data['login'] = $login;
                $data['target_user_id'] = $uid;
            } else {
                $data['login_hash'] = substr(hash('sha256', strtolower($login)), 0, 12);
            }
            SecurityEventsRepository::log([
                'type' => 'auth.login_failed',
                'severity' => $status === 'locked' ? 'alert' : 'warn',
                'user_id' => 0,
                'ip' => self::ip(),
                'data' => $data,
            ]);
        } catch (Throwable $e) {
            // never break the login form because of journaling
        }

        return $payload;
    }

    /** Sessions of a user were invalidated (logout everywhere, disable, role/password change). */
    public static function onEpochBumped($payload)
    {
        if (is_array($payload)) {
            $target = (int)($payload['user_id'] ?? 0);
            SecurityEventsRepository::log([
                'type' => 'auth.sessions_revoked',
                'severity' => 'warn',
                'user_id' => self::userId(),
                'ip' => self::ip(),
                'subject' => $target > 0 ? (string)$target : '',
                'data' => ['target_user_id' => $target, 'epoch' => (int)($payload['epoch'] ?? 0)],
            ]);
        }

        return $payload;
    }

    /** `core.agent.auth_failed` (path, throttled, window_sec): a wrong or missing platform agent/cron token. */
    public static function onAgentAuthFailed($payload)
    {
        if (is_array($payload)) {
            $throttled = !empty($payload['throttled']);
            $data = ['path' => (string)($payload['path'] ?? '')];
            if ($throttled) {
                $data['window_sec'] = (int)($payload['window_sec'] ?? 0);
            }
            SecurityEventsRepository::log([
                'type' => $throttled ? 'agent.throttled' : 'agent.auth_failed',
                'severity' => $throttled ? 'alert' : 'warn',
                'user_id' => 0,
                'ip' => self::ip(),
                'data' => $data,
            ]);
        }

        return $payload;
    }

    /** `core.config.changed` (section, key, from, to): only watched keys are journaled. */
    public static function onConfigChanged($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $section = (string)($payload['section'] ?? '');
        $key = (string)($payload['key'] ?? '');
        if (!self::isWatchedConfig($section, $key)) {
            return $payload;
        }
        SecurityEventsRepository::log([
            'type' => 'policy.changed',
            'severity' => 'warn',
            'user_id' => self::userId(),
            'ip' => self::ip(),
            'data' => [
                'section' => $section,
                'key' => $key,
                'from' => $payload['from'] === null ? '(unset)' : (string)$payload['from'],
                'to' => (string)($payload['to'] ?? ''),
            ],
        ]);

        return $payload;
    }

    public static function onModuleToggled($payload)
    {
        if (is_array($payload)) {
            SecurityEventsRepository::log([
                'type' => 'module.toggled',
                'user_id' => self::userId(),
                'ip' => self::ip(),
                'data' => ['module' => (string)($payload['module'] ?? ''), 'enabled' => (int)($payload['enabled'] ?? 0)],
            ]);
        }

        return $payload;
    }

    public static function onOauthRegistered($payload)
    {
        if (is_array($payload)) {
            SecurityEventsRepository::log([
                'type' => 'oauth.client_registered',
                'ip' => self::ip(),
                'data' => [
                    'client_id' => (string)($payload['client_id'] ?? ''),
                    'client_name' => (string)($payload['client_name'] ?? ''),
                    'public' => (int)($payload['public'] ?? 0),
                ],
            ]);
        }

        return $payload;
    }

    public static function onClientDenied($payload)
    {
        if (is_array($payload)) {
            $stage = (string)($payload['stage'] ?? '');
            SecurityEventsRepository::log([
                'type' => 'oauth.client_denied',
                'severity' => $stage === 'bearer' ? 'alert' : 'warn',
                'ip' => self::ip(),
                'data' => [
                    'client_id' => (string)($payload['client_id'] ?? ''),
                    'client_name' => (string)($payload['client_name'] ?? ''),
                    'stage' => $stage,
                    'reason' => (string)($payload['reason'] ?? ''),
                    'profiles' => (string)($payload['profiles'] ?? ''),
                ],
            ]);
        }

        return $payload;
    }

    public static function onRefreshReused($payload)
    {
        if (is_array($payload)) {
            $late = !empty($payload['late']);
            SecurityEventsRepository::log([
                'type' => 'oauth.refresh_reused',
                'severity' => $late ? 'alert' : 'info',
                'user_id' => (int)($payload['user_id'] ?? 0),
                'ip' => self::ip(),
                'data' => [
                    'client_id' => (string)($payload['client_id'] ?? ''),
                    'mode' => (string)($payload['mode'] ?? ''),
                    'late' => $late ? 1 : 0,
                    'revoked' => (int)($payload['revoked'] ?? 0),
                    'age_sec' => (int)($payload['age_sec'] ?? 0),
                ],
            ]);
        }

        return $payload;
    }

    public static function onToolDenied($payload)
    {
        if (is_array($payload)) {
            SecurityEventsRepository::log([
                'type' => 'oauth.tool_denied',
                'severity' => 'warn',
                'user_id' => (int)($payload['user_id'] ?? 0),
                'ip' => self::ip(),
                'data' => [
                    'op_id' => (string)($payload['op_id'] ?? ''),
                    'module' => (string)($payload['module'] ?? ''),
                    'reason' => (string)($payload['reason'] ?? ''),
                    'client_id' => (string)($payload['client_id'] ?? ''),
                ],
            ]);
        }

        return $payload;
    }

    public static function onDcrDenied($payload)
    {
        if (is_array($payload)) {
            $reason = (string)($payload['reason'] ?? '');
            SecurityEventsRepository::log([
                'type' => 'oauth.dcr_denied',
                'severity' => $reason === 'disabled' ? 'info' : 'warn',
                'ip' => self::ip(),
                'data' => ['reason' => $reason],
            ]);
        }

        return $payload;
    }

    /**
     * `llm.request.guard` (body, profile, api_base, purpose, allow, error): egress control. Fails closed in
     * enforce mode, open in observe/off.
     */
    public static function onLlmGuard($payload)
    {
        if (!is_array($payload) || AiEgress::mode() === 'off') {
            return $payload;
        }
        try {
            $r = AiEgress::guardLlm(
                is_array($payload['body'] ?? null) ? $payload['body'] : [],
                ['id' => (string)($payload['profile'] ?? ''), 'api_base' => (string)($payload['api_base'] ?? '')],
                (string)($payload['purpose'] ?? '')
            );
            $payload['body'] = $r['body'];
            if (!$r['allow']) {
                $payload['allow'] = false;
                $payload['error'] = $r['error'];
            }
        } catch (Throwable $e) {
            error_log('[security.egress] ' . $e->getMessage());
            if (AiEgress::mode() === 'enforce') {
                $payload['allow'] = false;
                $payload['error'] = t('security.egress.blocked');
            }
        }

        return $payload;
    }

    /** `core.module.validate` — hints about the `data` section of a manifest. */
    public static function onModuleValidate($payload)
    {
        if (!is_array($payload) || !is_array($payload['manifest'] ?? null)) {
            return $payload;
        }
        foreach (DataMap::validateManifest($payload['manifest']) as $e) {
            $payload['errors'][] = $e;
        }
        $id = (string)($payload['module'] ?? '');
        $n = $id !== '' ? count(DataMap::undeclared($id)) : 0;
        if ($n > 0) {
            $cols = [];
            foreach (array_slice(DataMap::undeclared($id), 0, 6) as $u) {
                $cols[] = $u['table'] . '.' . $u['column'];
            }
            $payload['warnings'][] = "data: {$n} column(s) look like personal data but are not classified in module.json `data` (add them or list under data.ignore): " . implode(', ', $cols);
        }

        return $payload;
    }

    private static function userId(): int
    {
        try {
            return class_exists('Auth', false) ? max(0, (int)Auth::userId()) : 0;
        } catch (Throwable $e) {
            return 0;
        }
    }

    private static function ip(): string
    {
        try {
            return class_exists('Auth', false) ? Auth::requestIp() : '';
        } catch (Throwable $e) {
            return '';
        }
    }
}
