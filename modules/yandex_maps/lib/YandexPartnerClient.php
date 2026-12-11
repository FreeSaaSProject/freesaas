<?php
declare(strict_types=1);

final class YandexPartnerClient
{
    public static function ping(): array
    {
        if (!YandexMapsConfig::isLive()) {
            YandexMapsRepository::log('ping', true, 'stub mode: ping ok');
            return ['ok' => true, 'mode' => 'stub', 'message' => 'stub mode: no external HTTP call'];
        }
        if (YandexMapsConfig::oauthToken() === '') {
            YandexMapsRepository::log('ping', false, 'live mode: oauth_token is empty');
            return ['ok' => false, 'mode' => 'live', 'error' => 'oauth_token is empty'];
        }
        $res = self::request('GET', '/v1/health');
        YandexMapsRepository::log('ping', (bool)$res['ok'], (string)($res['message'] ?? $res['error'] ?? ''));
        return $res;
    }

    public static function pushSchedulePayload(array $payload): array
    {
        if (!YandexMapsConfig::isLive()) {
            $days = count($payload['days'] ?? []);
            YandexMapsRepository::log('push_schedule', true, 'stub mode: prepared ' . $days . ' day(s)');
            return ['ok' => true, 'mode' => 'stub', 'days' => $days];
        }
        if (YandexMapsConfig::oauthToken() === '') {
            YandexMapsRepository::log('push_schedule', false, 'live mode: oauth_token is empty');
            return ['ok' => false, 'mode' => 'live', 'error' => 'oauth_token is empty'];
        }
        $res = self::request('POST', '/v1/booking/schedule', $payload);
        YandexMapsRepository::log('push_schedule', (bool)$res['ok'], (string)($res['message'] ?? $res['error'] ?? ''));
        return $res;
    }

    private static function request(string $method, string $path, ?array $body = null): array
    {
        $url = YandexMapsConfig::apiBaseUrl() . $path;
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'mode' => 'live', 'error' => 'curl_init failed'];
        }
        $headers = [
            'Authorization: OAuth ' . YandexMapsConfig::oauthToken(),
            'Accept: application/json',
        ];
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        if ($raw === false) {
            return ['ok' => false, 'mode' => 'live', 'error' => $err !== '' ? $err : 'HTTP request failed'];
        }
        $ok = $code >= 200 && $code < 300;
        return [
            'ok' => $ok,
            'mode' => 'live',
            'status' => $code,
            'message' => $ok ? ('HTTP ' . $code) : ('HTTP ' . $code . ': ' . mb_substr((string)$raw, 0, 200)),
        ];
    }
}
