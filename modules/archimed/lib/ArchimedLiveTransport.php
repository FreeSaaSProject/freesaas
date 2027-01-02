<?php
declare(strict_types=1);

/** Live JWT transport to the ArchiMed+ gateway. */
final class ArchimedLiveTransport
{
    /**
     * @param array<string,mixed>|null $body
     * @return array{ok:bool,http:int,json:mixed,raw:string,error?:string}
     */
    public static function request(string $method, string $path, ?array $body = null): array
    {
        if (!ArchimedConfig::apiReady()) {
            return ['ok' => false, 'http' => 0, 'json' => null, 'raw' => '', 'error' => 'live transport: api_id and api_secret required'];
        }
        $url = ArchimedConfig::apiBaseUrl() . '/' . ltrim($path, '/');
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'http' => 0, 'json' => null, 'raw' => '', 'error' => 'curl_init failed'];
        }
        $jwt = ArchimedJwt::token(
            ArchimedConfig::apiId(),
            ArchimedConfig::apiSecret(),
            3600,
            ArchimedConfig::apiUserId()
        );
        $headers = [
            'Authorization: Bearer ' . $jwt,
            'Accept: application/json',
        ];
        $opts = [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => ArchimedConfig::timeoutSec(),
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
            $msg = is_array($json) ? (string)($json['message'] ?? $json['reason'] ?? ('HTTP ' . $http)) : ('HTTP ' . $http);
            return ['ok' => false, 'http' => $http, 'json' => $json, 'raw' => (string)$raw, 'error' => $msg];
        }
        return ['ok' => true, 'http' => $http, 'json' => $json, 'raw' => (string)$raw];
    }
}
