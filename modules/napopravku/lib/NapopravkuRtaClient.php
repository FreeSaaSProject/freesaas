<?php
declare(strict_types=1);

/**
 * NaPopravku RTA API HTTP transport.
 * Supports "stub" (local dry-run) and "live" (RTA API with Bearer token).
 */
final class NapopravkuRtaClient
{
    /**
     * @return array{ok:bool,mode:string,status:int,message:string}
     */
    public static function ping(): array
    {
        $mode = NapopravkuConfig::mode();
        if ($mode === 'stub') {
            return [
                'ok' => true,
                'mode' => 'stub',
                'status' => 200,
                'message' => 'stub mode active (no outbound HTTP call)',
            ];
        }

        $token = NapopravkuConfig::apiToken();
        if ($token === '') {
            return ['ok' => false, 'mode' => 'live', 'status' => 0, 'message' => 'api_token is empty'];
        }

        $res = self::request('GET', '/v1/clinics?per_page=1', null, $token);
        return [
            'ok' => $res['ok'],
            'mode' => 'live',
            'status' => $res['status'],
            'message' => $res['ok'] ? 'ok' : $res['error'],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok:bool,mode:string,status:int,error:string}
     */
    public static function pushClinics(array $payload): array
    {
        return self::pushEndpoint('/v1/clinics', $payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok:bool,mode:string,status:int,error:string}
     */
    public static function pushDoctors(array $payload): array
    {
        return self::pushEndpoint('/v1/doctors', $payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok:bool,mode:string,status:int,error:string}
     */
    public static function pushServices(array $payload): array
    {
        return self::pushEndpoint('/v1/services', $payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok:bool,mode:string,status:int,error:string}
     */
    public static function pushSlots(array $payload): array
    {
        return self::pushEndpoint('/v1/slots', $payload);
    }

    /**
     * Fetch unreceived appointments (is_received=0).
     *
     * @return array{ok:bool,mode:string,items:list<array<string,mixed>>,error:string}
     */
    public static function getUnreceivedAppointments(): array
    {
        $mode = NapopravkuConfig::mode();
        if ($mode === 'stub') {
            return ['ok' => true, 'mode' => 'stub', 'items' => [], 'error' => ''];
        }
        $token = NapopravkuConfig::apiToken();
        if ($token === '') {
            return ['ok' => false, 'mode' => 'live', 'items' => [], 'error' => 'api_token is empty'];
        }
        $res = self::request('GET', '/v1/appointments?is_received=0', null, $token);
        if (!$res['ok']) {
            return ['ok' => false, 'mode' => 'live', 'items' => [], 'error' => $res['error']];
        }
        $data = is_array($res['body']) ? $res['body'] : [];
        $items = isset($data['appointments']) && is_array($data['appointments'])
            ? array_values($data['appointments'])
            : (isset($data['data']) && is_array($data['data']) ? array_values($data['data']) : (array_is_list($data) ? $data : []));
        return ['ok' => true, 'mode' => 'live', 'items' => $items, 'error' => ''];
    }

    /**
     * Acknowledge appointment receipt on NaPopravku RTA API.
     *
     * @return array{ok:bool,mode:string,status:int,error:string}
     */
    public static function receiveAppointment(string $appointmentId): array
    {
        $mode = NapopravkuConfig::mode();
        if ($mode === 'stub') {
            return ['ok' => true, 'mode' => 'stub', 'status' => 200, 'error' => ''];
        }
        $token = NapopravkuConfig::apiToken();
        if ($token === '') {
            return ['ok' => false, 'mode' => 'live', 'status' => 0, 'error' => 'api_token is empty'];
        }
        $res = self::request('POST', '/v1/appointments/' . rawurlencode($appointmentId) . '/receive', [], $token);
        return ['ok' => $res['ok'], 'mode' => 'live', 'status' => $res['status'], 'error' => $res['error']];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok:bool,mode:string,status:int,error:string}
     */
    private static function pushEndpoint(string $path, array $payload): array
    {
        $mode = NapopravkuConfig::mode();
        if ($mode === 'stub') {
            return ['ok' => true, 'mode' => 'stub', 'status' => 200, 'error' => ''];
        }
        $token = NapopravkuConfig::apiToken();
        if ($token === '') {
            return ['ok' => false, 'mode' => 'live', 'status' => 0, 'error' => 'api_token is empty'];
        }
        $res = self::request('POST', $path, $payload, $token);
        return ['ok' => $res['ok'], 'mode' => 'live', 'status' => $res['status'], 'error' => $res['error']];
    }

    /**
     * @param array<string, mixed>|null $jsonBody
     * @return array{ok:bool,status:int,body:mixed,error:string}
     */
    private static function request(string $method, string $path, ?array $jsonBody, string $token): array
    {
        $url = NapopravkuConfig::apiBaseUrl() . '/' . ltrim($path, '/');
        $headers = [
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
        ];
        $encoded = null;
        if ($jsonBody !== null) {
            $encoded = json_encode($jsonBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_CONNECTTIMEOUT => 8,
            ]);
            if ($encoded !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $encoded);
            }
            $raw = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            if ($raw === false) {
                return ['ok' => false, 'status' => 0, 'body' => null, 'error' => $err !== '' ? $err : 'curl_exec failed'];
            }
            $decoded = json_decode((string)$raw, true);
            $ok = $status >= 200 && $status < 300;
            return [
                'ok' => $ok,
                'status' => $status,
                'body' => $decoded,
                'error' => $ok ? '' : ('HTTP ' . $status),
            ];
        }

        return ['ok' => false, 'status' => 0, 'body' => null, 'error' => 'ext-curl is required for live mode'];
    }
}
