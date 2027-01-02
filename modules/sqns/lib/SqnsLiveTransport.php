<?php
declare(strict_types=1);

/** Live Bearer transport to Crm Exchange API 2.1. Auth is POST /api/v2/auth. */
final class SqnsLiveTransport
{
    private static string $token = '';
    private static int $orgId = 0;

    public static function orgId(): int
    {
        return self::$orgId;
    }

    public static function resetAuth(): void
    {
        self::$token = '';
        self::$orgId = 0;
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array{ok:bool,http:int,json:mixed,raw:string,error?:string}
     */
    public static function request(string $method, string $path, ?array $body = null): array
    {
        if (!SqnsConfig::apiReady()) {
            return ['ok' => false, 'http' => 0, 'json' => null, 'raw' => '', 'error' => 'live transport: api_email and api_password required'];
        }
        $path = ltrim($path, '/');
        $isAuth = str_starts_with($path, 'api/v2/auth');
        if (!$isAuth) {
            $auth = self::ensureToken();
            if (empty($auth['ok'])) {
                return $auth;
            }
        }
        $res = self::http($method, $path, $body, $isAuth ? '' : self::$token);
        if (!$isAuth && (int)($res['http'] ?? 0) === 401) {
            self::resetAuth();
            $auth = self::ensureToken();
            if (empty($auth['ok'])) {
                return $auth;
            }
            $res = self::http($method, $path, $body, self::$token);
        }
        return $res;
    }

    /** @return array{ok:bool,http:int,json:mixed,raw:string,error?:string} */
    private static function ensureToken(): array
    {
        if (self::$token !== '') {
            return ['ok' => true, 'http' => 200, 'json' => null, 'raw' => ''];
        }
        $res = self::http('POST', 'api/v2/auth', [
            'email' => SqnsConfig::apiEmail(),
            'password' => SqnsConfig::apiPassword(),
        ], '');
        if (empty($res['ok'])) {
            return $res;
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $token = trim((string)($json['token'] ?? ''));
        if ($token === '') {
            return ['ok' => false, 'http' => (int)$res['http'], 'json' => $json, 'raw' => (string)$res['raw'], 'error' => 'auth: token missing'];
        }
        self::$token = $token;
        $user = is_array($json['user'] ?? null) ? $json['user'] : [];
        self::$orgId = (int)($user['orgId'] ?? 0);
        return ['ok' => true, 'http' => 200, 'json' => $json, 'raw' => (string)$res['raw']];
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array{ok:bool,http:int,json:mixed,raw:string,error?:string}
     */
    private static function http(string $method, string $path, ?array $body, string $token): array
    {
        $url = SqnsConfig::apiBaseUrl() . '/' . ltrim($path, '/');
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'http' => 0, 'json' => null, 'raw' => '', 'error' => 'curl_init failed'];
        }
        $headers = ['Accept: application/json'];
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $opts = [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => SqnsConfig::timeoutSec(),
        ];
        if ($body !== null) {
            $payload = (string)json_encode($body, JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json; charset=utf-8';
            $opts[CURLOPT_HTTPHEADER] = $headers;
            $opts[CURLOPT_POSTFIELDS] = $payload;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        if ($raw === false) {
            return ['ok' => false, 'http' => $http, 'json' => null, 'raw' => '', 'error' => $err !== '' ? $err : 'curl failed'];
        }
        $json = json_decode((string)$raw, true);
        if ($http < 200 || $http >= 300) {
            $msg = is_array($json) ? (string)($json['message'] ?? $json['error'] ?? ('HTTP ' . $http)) : ('HTTP ' . $http);
            return ['ok' => false, 'http' => $http, 'json' => $json, 'raw' => (string)$raw, 'error' => $msg];
        }
        return ['ok' => true, 'http' => $http, 'json' => $json, 'raw' => (string)$raw];
    }
}
