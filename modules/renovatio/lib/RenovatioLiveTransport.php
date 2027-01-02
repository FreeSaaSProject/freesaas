<?php
declare(strict_types=1);

/** Live POST form transport to the Renovatio public API. Auth is api_key in the body. */
final class RenovatioLiveTransport
{
    private static float $lastAt = 0.0;

    /**
     * @param array<string,mixed>|null $body
     * @return array{ok:bool,http:int,json:mixed,raw:string,error?:string}
     */
    public static function request(string $method, string $path, ?array $body = null): array
    {
        unset($method);
        if (!RenovatioConfig::apiReady()) {
            return ['ok' => false, 'http' => 0, 'json' => null, 'raw' => '', 'error' => 'live transport: api_key required'];
        }
        self::throttle($path);
        $fields = $body ?? [];
        $fields['api_key'] = RenovatioConfig::apiKey();
        $url = RenovatioConfig::apiBaseUrl() . '/' . ltrim($path, '/');
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'http' => 0, 'json' => null, 'raw' => '', 'error' => 'curl_init failed'];
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/x-www-form-urlencoded',
            ],
            CURLOPT_POSTFIELDS => RenovatioFields::form($fields),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => RenovatioConfig::timeoutSec(),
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
        if (is_array($json) && (int)($json['error'] ?? 0) === 1) {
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
        $method = strtolower(basename(str_replace('\\', '/', $path)));
        $heavy = [
            'getappointments', 'getappointmentservices', 'getinvoices', 'getinvoiceservices',
            'getpatient', 'getpatientbalance', 'checkappointmentstatus',
        ];
        $minGap = in_array($method, $heavy, true) ? 1.05 : 0.35;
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
            $desc = trim((string)($data['desc'] ?? $data['message'] ?? ''));
            if ($desc !== '') {
                return $desc;
            }
        }
        $msg = trim((string)($json['error'] ?? $json['message'] ?? ''));
        return $msg !== '' && $msg !== '1' ? $msg : $fallback;
    }
}
