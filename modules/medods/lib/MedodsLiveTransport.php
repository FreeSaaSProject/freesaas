<?php
declare(strict_types=1);

/** Live JWT transport to a clinic MEDODS host. Token is minted per request. */
final class MedodsLiveTransport
{
    /**
     * @param array<string,mixed>|null $body
     * @return array{ok:bool,http:int,json:mixed,raw:string,error?:string}
     */
    public static function request(string $method, string $path, ?array $body = null): array
    {
        if (!MedodsConfig::apiReady()) {
            return ['ok' => false, 'http' => 0, 'json' => null, 'raw' => '', 'error' => 'live transport: api_identity and api_secret required'];
        }
        $url = MedodsConfig::apiBaseUrl() . '/' . ltrim($path, '/');
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'http' => 0, 'json' => null, 'raw' => '', 'error' => 'curl_init failed'];
        }
        $jwt = MedodsJwt::token(MedodsConfig::apiIdentity(), MedodsConfig::apiSecret(), 60);
        $headers = [
            'Authorization: Bearer ' . $jwt,
            'Accept: application/json',
        ];
        $opts = [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => MedodsConfig::timeoutSec(),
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
        usleep(500000);
        $json = json_decode((string)$raw, true);
        if ($http < 200 || $http >= 300) {
            $msg = is_array($json) ? (string)($json['message'] ?? $json['error'] ?? $json['reason'] ?? ('HTTP ' . $http)) : ('HTTP ' . $http);
            return ['ok' => false, 'http' => $http, 'json' => $json, 'raw' => (string)$raw, 'error' => $msg];
        }
        return ['ok' => true, 'http' => $http, 'json' => $json, 'raw' => (string)$raw];
    }
}
