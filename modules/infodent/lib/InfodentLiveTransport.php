<?php
declare(strict_types=1);

/** Live mTLS transport to api.infoclinica.ru. Sequential lock is applied by InfodentApiClient. */
final class InfodentLiveTransport
{
    /**
     * @return array{ok:bool,body:string,http:int,error?:string}
     */
    public static function xml(string $requestXml): array
    {
        $url = trim(InfodentConfig::string('api_xml_url', 'https://api.infoclinica.ru/api/xml'));
        return self::post($url, $requestXml, 'application/xml; charset=utf-8');
    }

    /**
     * @param list<mixed> $params
     * @return array{ok:bool,success:bool,result?:array<string,mixed>,error?:string,http?:int}
     */
    public static function bi(string $sql, array $params = []): array
    {
        $url = trim(InfodentConfig::string('api_bi_url', 'https://api.infoclinica.ru/api/dbproxy'));
        $payload = json_encode([
            'action' => 'query',
            'sql' => $sql,
            'params' => $params,
        ], JSON_UNESCAPED_UNICODE);
        $res = self::post($url, (string)$payload, 'application/json');
        if (!$res['ok']) {
            return ['ok' => false, 'success' => false, 'error' => (string)($res['error'] ?? 'bi failed'), 'http' => $res['http']];
        }
        $json = json_decode($res['body'], true);
        if (!is_array($json)) {
            return ['ok' => false, 'success' => false, 'error' => 'bi json parse failed', 'http' => $res['http']];
        }
        $success = !empty($json['success']);
        return [
            'ok' => $success,
            'success' => $success,
            'result' => is_array($json['result'] ?? null) ? $json['result'] : ['data' => []],
            'error' => $success ? null : (string)($json['error'] ?? $json['message'] ?? 'bi query failed'),
            'http' => $res['http'],
        ];
    }

    /**
     * @return array{ok:bool,body:string,http:int,error?:string}
     */
    private static function post(string $url, string $body, string $contentType): array
    {
        $host = InfodentConfig::clinicHost();
        $cert = trim(InfodentConfig::string('cert_path'));
        if ($host === '' || $cert === '' || !is_readable($cert)) {
            return ['ok' => false, 'body' => '', 'http' => 0, 'error' => 'live transport: clinic_host and readable cert_path required'];
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'body' => '', 'http' => 0, 'error' => 'curl_init failed'];
        }
        $headers = [
            'Content-Type: ' . $contentType,
            'X-Forwarded-Host: ' . $host,
        ];
        $opts = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => InfodentConfig::timeoutSec(),
            CURLOPT_SSLCERT => $cert,
        ];
        $key = trim(InfodentConfig::string('cert_key_path'));
        if ($key !== '') {
            $opts[CURLOPT_SSLKEY] = $key;
        }
        $pass = (string)Config::get('infodent', 'cert_key_pass', '');
        if ($pass !== '') {
            $opts[CURLOPT_SSLCERTPASSWD] = $pass;
            $opts[CURLOPT_SSLKEYPASSWD] = $pass;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        if ($raw === false) {
            return ['ok' => false, 'body' => '', 'http' => $http, 'error' => $err !== '' ? $err : 'curl failed'];
        }
        if ($http < 200 || $http >= 300) {
            return ['ok' => false, 'body' => (string)$raw, 'http' => $http, 'error' => 'HTTP ' . $http];
        }
        return ['ok' => true, 'body' => (string)$raw, 'http' => $http];
    }
}
