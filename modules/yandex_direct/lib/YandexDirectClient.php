<?php
declare(strict_types=1);

/**
 * Yandex Direct API v5 Reports client (ACCOUNT_PERFORMANCE_REPORT, daily rows aggregated to months).
 *
 * TODO(alpha): the live path is unverified against production; the manual form / CSV import
 * (YandexDirectRepository) remains the reliable fallback. OAuth flow is a future step —
 * for now the operator pastes a token.
 */
final class YandexDirectClient
{
    /**
     * @return array{ok:bool,status:string,message:string,months:array<string,array{spend:float,clicks:int,impressions:int}>}
     */
    public static function fetchMonths(string $login, string $token, int $monthsBack): array
    {
        $fail = static function (string $status, string $msg): array {
            return ['ok' => false, 'status' => $status, 'message' => $msg, 'months' => []];
        };
        if ($token === '') {
            return $fail('no_token', 'no token');
        }
        if (!function_exists('curl_init')) {
            return $fail('error', 'curl extension missing');
        }
        $from = (new DateTimeImmutable('first day of this month'))->modify('-' . max(0, $monthsBack - 1) . ' months');
        $to = new DateTimeImmutable('today');
        $params = [
            'SelectionCriteria' => [
                'DateFrom' => $from->format('Y-m-d'),
                'DateTo' => $to->format('Y-m-d'),
            ],
            'FieldNames' => ['Date', 'Cost', 'Clicks', 'Impressions'],
            'ReportName' => 'fs_ym_' . substr(md5($login . $from->format('Ymd') . $to->format('Ymd')), 0, 12),
            'ReportType' => 'ACCOUNT_PERFORMANCE_REPORT',
            'DateRangeType' => 'CUSTOM_DATE',
            'Format' => 'TSV',
            'IncludeVAT' => 'NO',
            'IncludeDiscount' => 'NO',
        ];
        $headers = [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json; charset=utf-8',
            'Accept-Language: en',
            'processingMode: auto',
            'returnMoneyInMicros: false',
            'skipReportHeader: true',
            'skipColumnHeader: true',
            'skipReportSummary: true',
        ];
        if ($login !== '') {
            $headers[] = 'Client-Login: ' . $login;
        }
        $ch = curl_init(YandexDirectConfig::reportsUrl());
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['params' => $params], JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 40,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            return $fail('error', 'http: ' . $err);
        }
        if ($code === 201 || $code === 202) {
            return $fail('queued', 'report queued by Yandex, retry later');
        }
        if ($code !== 200) {
            return $fail('error', 'http ' . $code . ': ' . mb_substr(trim((string)$body), 0, 160));
        }

        $months = [];
        foreach (preg_split('/\R/', trim((string)$body)) ?: [] as $line) {
            $c = explode("\t", $line);
            if (count($c) < 4 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($c[0]))) {
                continue;
            }
            $ym = substr(trim($c[0]), 0, 7);
            $months[$ym] = $months[$ym] ?? ['spend' => 0.0, 'clicks' => 0, 'impressions' => 0];
            $months[$ym]['spend'] += is_numeric($c[1]) ? (float)$c[1] : 0.0;
            $months[$ym]['clicks'] += is_numeric($c[2]) ? (int)$c[2] : 0;
            $months[$ym]['impressions'] += is_numeric($c[3]) ? (int)$c[3] : 0;
        }
        return ['ok' => true, 'status' => 'ready', 'message' => 'ok', 'months' => $months];
    }
}
