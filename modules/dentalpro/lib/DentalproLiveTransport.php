<?php
declare(strict_types=1);

/**
 * Live POST JSON transport to a DentalPRO clinic API.
 * Auth is token + secret. Method paths are a draft until the clinic method list is confirmed.
 */
final class DentalproLiveTransport
{
    private static float $lastAt = 0.0;

    /**
     * @param array<string,mixed>|null $body
     * @return array{ok:bool,http:int,json:mixed,raw:string,error?:string}
     */
    public static function request(string $method, string $path, ?array $body = null): array
    {
        unset($method);
        if (!DentalproConfig::apiReady()) {
            return ['ok' => false, 'http' => 0, 'json' => null, 'raw' => '', 'error' => 'live transport: api_base_url, api_token and api_secret required'];
        }
        self::throttle($path);
        $payload = $body ?? [];
        $payload['token'] = DentalproConfig::apiToken();
        $payload['secret'] = DentalproConfig::apiSecret();
        $url = DentalproConfig::apiBaseUrl() . '/' . ltrim($path, '/');
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'http' => 0, 'json' => null, 'raw' => '', 'error' => 'curl_init failed'];
        }
        $jsonBody = (string)json_encode($payload, JSON_UNESCAPED_UNICODE);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json; charset=utf-8',
                'X-Token: ' . DentalproConfig::apiToken(),
                'X-Secret: ' . DentalproConfig::apiSecret(),
            ],
            CURLOPT_POSTFIELDS => $jsonBody,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => DentalproConfig::timeoutSec(),
        ]);
        $raw = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        self::$lastAt = microtime(true);
        if ($raw === false) {
            return ['ok' => false, 'http' => $http, 'json' => null, 'raw' => '', 'error' => $err !== '' ? $err : 'curl failed'];
        }
        $json = json_decode((string)$raw, true);
        if ($http < 200 || $http >= 300) {
            $msg = self::errorMessage($json, 'HTTP ' . $http);
            return ['ok' => false, 'http' => $http, 'json' => $json, 'raw' => (string)$raw, 'error' => $msg];
        }
        if (is_array($json) && ((int)($json['error'] ?? 0) === 1 || (isset($json['success']) && $json['success'] === false))) {
            return [
                'ok' => false,
                'http' => $http,
                'json' => $json,
                'raw' => (string)$raw,
                'error' => self::errorMessage($json, 'api error'),
            ];
        }
        return ['ok' => true, 'http' => $http, 'json' => $json, 'raw' => (string)$raw];
    }

    private static function throttle(string $path): void
    {
        unset($path);
        $minGap = 0.35;
        if (self::$lastAt <= 0) {
            return;
        }
        $elapsed = microtime(true) - self::$lastAt;
        if ($elapsed < $minGap) {
            usleep((int)(($minGap - $elapsed) * 1_000_000));
        }
    }

    /** @param mixed $json */
    private static function errorMessage($json, string $fallback): string
    {
        if (!is_array($json)) {
            return $fallback;
        }
        $data = $json['data'] ?? null;
        if (is_array($data)) {
            $desc = trim((string)($data['desc'] ?? $data['message'] ?? $data['error'] ?? ''));
            if ($desc !== '') {
                return $desc;
            }
        }
        $msg = trim((string)($json['error'] ?? $json['message'] ?? $json['msg'] ?? ''));
        return $msg !== '' && $msg !== '1' ? $msg : $fallback;
    }
}
