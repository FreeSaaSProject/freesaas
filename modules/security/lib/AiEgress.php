<?php
declare(strict_types=1);

/**
 * Egress control for calls to external AI services.
 *
 * Off by default: with `[security] ai_egress_mode` absent or `off` every method returns at once and the
 * request is untouched (legacy behaviour). Modes:
 *   observe — scan the outgoing payload, journal what was found (SecurityEvent `ai.egress`), never block;
 *   enforce — block (or mask, see ai_egress_action) when a blocked data class goes to a destination
 *             that is not local and not trusted.
 *
 * Keys in `[security]` (cfg/modules/security.ini):
 *   ai_egress_mode            off | observe | enforce
 *   ai_egress_block_classes   comma list, default "health,biometric,secret"
 *   ai_egress_action          block (default) | mask — mask redacts personal/financial/secret findings and
 *                             still blocks classes that cannot be masked (health, biometric)
 *   ai_egress_trusted_hosts   comma list of hosts or ".suffix" treated like a local model server
 *                             (e.g. a provider inside your contour or one covered by a processing agreement)
 *   ai_egress_external        allow (default) | deny — "deny" blocks every request to a non-local,
 *                             non-trusted destination whatever it contains (isolated / local-AI profile).
 *                             This is the only rule that does not depend on recognising data in the text.
 *
 * "Local" destination: loopback, RFC1918 / ULA addresses, single-label intranet names, *.local / *.lan,
 * or a host name that resolves only to such addresses. Everything else is external.
 *
 * Extension point: EventBus `ai.egress.check` (payload: destination, purpose, user_id, classes, allow, reason);
 * a listener may add classes or set allow=false with a reason. Matched values are never logged or returned.
 */
final class AiEgress
{
    public const MODES = ['off', 'observe', 'enforce'];
    public const DEFAULT_BLOCK = ['health', 'biometric', 'secret'];

    /** Request keys that never carry user content. */
    private const SKIP_KEYS = [
        'model', 'tools', 'tool_choice', 'temperature', 'max_tokens', 'stream', 'response_format',
        'top_p', 'n', 'stop', 'seed', 'role', 'name', 'tool_call_id', 'id', 'type',
    ];

    /** @var array<string,bool> */
    private static $localCache = [];

    public static function mode(): string
    {
        $m = strtolower(trim((string)Config::get('security', 'ai_egress_mode', 'off')));

        return in_array($m, self::MODES, true) ? $m : 'off';
    }

    public static function enabled(): bool
    {
        return self::mode() !== 'off';
    }

    /** @return list<string> */
    public static function blockClasses(): array
    {
        $raw = trim((string)Config::get('security', 'ai_egress_block_classes', ''));
        if ($raw === '') {
            return self::DEFAULT_BLOCK;
        }
        $out = [];
        foreach (explode(',', $raw) as $c) {
            $c = strtolower(trim($c));
            if (DataClass::isValid($c) && $c !== DataClass::PUBLIC && !in_array($c, $out, true)) {
                $out[] = $c;
            }
        }

        return $out === [] ? self::DEFAULT_BLOCK : $out;
    }

    public static function externalDenied(): bool
    {
        return strtolower(trim((string)Config::get('security', 'ai_egress_external', 'allow'))) === 'deny';
    }

    public static function action(): string
    {
        return strtolower(trim((string)Config::get('security', 'ai_egress_action', 'block'))) === 'mask' ? 'mask' : 'block';
    }

    /** @return list<string> */
    public static function trustedHosts(): array
    {
        $out = [];
        foreach (explode(',', (string)Config::get('security', 'ai_egress_trusted_hosts', '')) as $h) {
            $h = strtolower(trim($h));
            if ($h !== '') {
                $out[] = $h;
            }
        }

        return $out;
    }

    /** True when the URL points at a local model server or a trusted host. */
    public static function isLocalDestination(string $url): bool
    {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        $host = trim($host, '[]');
        if ($host === '') {
            return false;
        }
        foreach (self::trustedHosts() as $t) {
            if ($t === $host || ($t[0] === '.' && substr($host, -strlen($t)) === $t)) {
                return true;
            }
        }
        if (isset(self::$localCache[$host])) {
            return self::$localCache[$host];
        }
        $local = false;
        if (SafeHttp::isPrivateLanHost($host)) {
            $local = true;
        } elseif (filter_var($host, FILTER_VALIDATE_IP)) {
            $local = false;
        } elseif (strpos($host, '.') === false || substr($host, -6) === '.local' || substr($host, -4) === '.lan') {
            $local = true;
        } else {
            $ips = @gethostbynamel($host);
            $local = is_array($ips) && $ips !== [];
            if ($local) {
                foreach ($ips as $ip) {
                    if (!SafeHttp::isPrivateLanIp((string)$ip)) {
                        $local = false;
                        break;
                    }
                }
            }
        }
        self::$localCache[$host] = $local;

        return $local;
    }

    /**
     * Decide about an outgoing payload. Never throws; on internal errors the request is allowed
     * in observe mode and in off mode, and blocked only if the failure happens in enforce mode before a
     * verdict (fail closed there).
     *
     * @param mixed $payload request body (array) or text
     * @param array{url:string,profile?:string,purpose?:string,user_id?:int} $dest
     * @return array{allow:bool,mode:string,payload:mixed,classes:array<string,int>,local:bool,reason:string,masked:bool}
     */
    public static function evaluate($payload, array $dest): array
    {
        $mode = self::mode();
        $res = ['allow' => true, 'mode' => $mode, 'payload' => $payload, 'classes' => [], 'local' => true, 'reason' => '', 'masked' => false];
        if ($mode === 'off') {
            return $res;
        }
        try {
            $url = (string)($dest['url'] ?? '');
            $local = self::isLocalDestination($url);
            $res['local'] = $local;
            $classes = is_string($payload)
                ? DataClass::detect($payload)
                : DataClass::detectDeep($payload, self::SKIP_KEYS);

            $hook = EventBus::emit('ai.egress.check', [
                'destination' => ['host' => (string)parse_url($url, PHP_URL_HOST), 'local' => $local, 'profile' => (string)($dest['profile'] ?? '')],
                'purpose' => (string)($dest['purpose'] ?? ''),
                'user_id' => (int)($dest['user_id'] ?? 0),
                'classes' => $classes,
                'allow' => true,
                'reason' => '',
            ]);
            $hookDeny = false;
            if (is_array($hook)) {
                if (isset($hook['classes']) && is_array($hook['classes'])) {
                    $classes = [];
                    foreach ($hook['classes'] as $c => $n) {
                        if (DataClass::isValid((string)$c)) {
                            $classes[(string)$c] = max(1, (int)$n);
                        }
                    }
                }
                $hookDeny = isset($hook['allow']) && $hook['allow'] === false;
                if ($hookDeny) {
                    $res['reason'] = substr((string)($hook['reason'] ?? 'policy'), 0, 120);
                }
            }
            $res['classes'] = $classes;
            $violating = $local ? [] : array_values(array_intersect(array_keys($classes), self::blockClasses()));
            $denyExternal = !$local && self::externalDenied();
            if ($denyExternal) {
                $violating[] = 'destination';
            }
            if ($hookDeny && $local) {
                // A listener veto applies to every destination.
                $violating = ['policy'];
            } elseif ($hookDeny) {
                $violating[] = 'policy';
            }

            if ($violating === []) {
                return $res;
            }
            $res['reason'] = $res['reason'] !== '' ? $res['reason'] : ($denyExternal ? 'external destination denied' : 'blocked classes: ' . implode(',', $violating));
            if ($mode === 'observe') {
                $res['verdict'] = 'would_block';

                return $res;
            }
            // enforce
            $unmaskable = array_diff($violating, DataClass::MASKABLE);
            if (self::action() === 'mask' && $unmaskable === [] && !$hookDeny) {
                $m = DataClass::maskDeep($payload, self::SKIP_KEYS, array_values(array_intersect($violating, DataClass::MASKABLE)));
                $res['payload'] = $m['value'];
                $res['masked'] = true;
                $res['verdict'] = 'masked';

                return $res;
            }
            $res['allow'] = false;
            $res['verdict'] = 'blocked';

            return $res;
        } catch (Throwable $e) {
            error_log('[ai_egress] ' . $e->getMessage());
            if ($mode === 'enforce') {
                $res['allow'] = false;
                $res['reason'] = 'egress check failed';
                $res['verdict'] = 'blocked';
            }

            return $res;
        }
    }

    /**
     * Guard for a chat request about to leave for an LLM profile. Returns the (possibly masked) body.
     *
     * @param array<string,mixed> $body
     * @param array{id?:string,api_base:string} $cfg
     * @return array{allow:bool,body:array<string,mixed>,error:string}
     */
    public static function guardLlm(array $body, array $cfg, string $purpose = ''): array
    {
        if (self::mode() === 'off') {
            return ['allow' => true, 'body' => $body, 'error' => ''];
        }
        $uid = class_exists('Auth', false) ? Auth::userId() : 0;
        $r = self::evaluate($body, [
            'url' => (string)($cfg['api_base'] ?? ''),
            'profile' => (string)($cfg['id'] ?? ''),
            'purpose' => $purpose,
            'user_id' => $uid,
        ]);
        self::journal($r, $cfg, $purpose, $body, $uid);
        if (!$r['allow']) {
            return ['allow' => false, 'body' => $body, 'error' => t('security.egress.blocked')];
        }

        return ['allow' => true, 'body' => is_array($r['payload']) ? $r['payload'] : $body, 'error' => ''];
    }

    /**
     * @param array<string,mixed> $r result of evaluate()
     * @param array{id?:string,api_base:string} $cfg
     * @param mixed $payload
     */
    private static function journal(array $r, array $cfg, string $purpose, $payload, int $userId): void
    {
        $verdict = (string)($r['verdict'] ?? '');
        if ($r['classes'] === [] && $verdict === '') {
            return; // nothing sensitive detected: do not flood the journal
        }
        $severity = $verdict === 'blocked' ? 'alert' : ($verdict === 'would_block' ? 'warn' : 'info');
        $bytes = 0;
        if (is_array($payload)) {
            $enc = json_encode($payload, JSON_PARTIAL_OUTPUT_ON_ERROR);
            $bytes = is_string($enc) ? strlen($enc) : 0;
        }
        SecurityEventsRepository::log([
            'type' => 'ai.egress',
            'severity' => $severity,
            'user_id' => $userId,
            'ip' => class_exists('Auth', false) ? Auth::requestIp() : '',
            'data' => [
                'verdict' => $verdict !== '' ? $verdict : 'allowed',
                'mode' => $r['mode'],
                'classes' => $r['classes'],
                'host' => (string)parse_url((string)($cfg['api_base'] ?? ''), PHP_URL_HOST),
                'local' => $r['local'],
                'profile' => (string)($cfg['id'] ?? ''),
                'purpose' => $purpose,
                'bytes' => $bytes,
                'reason' => $r['reason'],
            ],
        ]);
    }
}
