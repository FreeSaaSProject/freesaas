<?php
declare(strict_types=1);

/**
 * Fill organization requisites by INN (RF).
 * Prefers optional DaData API key from docs.ini; falls back to free FNS egrul search.
 */
final class DocsInnLookup
{
    /**
     * @return array{ok:bool,source?:string,org?:array<string,string>,error?:string}
     */
    public static function lookup(string $inn): array
    {
        $inn = preg_replace('/\D+/', '', $inn) ?? '';
        if (!preg_match('/^(\d{10}|\d{12})$/', $inn)) {
            return ['ok' => false, 'error' => t('docs.settings.inn.err_format')];
        }
        $dadataErr = '';
        $dadataKey = DocsConfig::dadataApiKey();
        if ($dadataKey !== '') {
            $res = self::fromDadata($inn, $dadataKey);
            if ($res['ok']) {
                return $res;
            }
            $dadataErr = (string)($res['error'] ?? '');
        }
        $fns = self::fromFns($inn);
        if ($fns['ok']) {
            return $fns;
        }
        $err = (string)($fns['error'] ?? t('docs.settings.inn.err_not_found'));
        if ($dadataErr !== '') {
            $err = $dadataErr . '; ' . $err;
        }
        return ['ok' => false, 'error' => $err];
    }

    /**
     * @return array{ok:bool,source?:string,org?:array<string,string>,error?:string}
     */
    private static function fromDadata(string $inn, string $apiKey): array
    {
        $payload = json_encode(['query' => $inn, 'count' => 1], JSON_UNESCAPED_UNICODE);
        if ($payload === false) {
            return ['ok' => false, 'error' => t('docs.settings.inn.err_http')];
        }
        $ch = curl_init('https://suggestions.dadata.ru/suggestions/api/4_1/rs/findById/party');
        if ($ch === false) {
            return ['ok' => false, 'error' => t('docs.settings.inn.err_http')];
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Token ' . $apiKey,
            ],
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_error($ch);
        if ($raw === false || $code < 200 || $code >= 300) {
            return ['ok' => false, 'error' => t('docs.settings.inn.err_http') . ($cerr !== '' ? ' (' . $cerr . ')' : ' HTTP ' . $code)];
        }
        $data = json_decode((string)$raw, true);
        $sug = is_array($data) && is_array($data['suggestions'][0] ?? null) ? $data['suggestions'][0] : null;
        if ($sug === null) {
            return ['ok' => false, 'error' => t('docs.settings.inn.err_not_found')];
        }
        $d = is_array($sug['data'] ?? null) ? $sug['data'] : [];
        $addr = is_array($d['address'] ?? null) ? $d['address'] : [];
        $addrData = is_array($addr['data'] ?? null) ? $addr['data'] : [];
        $name = is_array($d['name'] ?? null) ? $d['name'] : [];
        $mgmt = is_array($d['management'] ?? null) ? $d['management'] : [];
        $state = is_array($d['state'] ?? null) ? $d['state'] : [];
        $org = [
            'inn' => (string)($d['inn'] ?? $inn),
            'kpp' => (string)($d['kpp'] ?? ''),
            'ogrn' => (string)($d['ogrn'] ?? ''),
            'okpo' => (string)($d['okpo'] ?? ''),
            'name' => trim((string)($name['full_with_opf'] ?? $name['full'] ?? $sug['value'] ?? '')),
            'short_name' => trim((string)($name['short_with_opf'] ?? $name['short'] ?? '')),
            'brand' => trim((string)($name['short'] ?? '')),
            'address' => trim((string)($addr['unrestricted_value'] ?? $addr['value'] ?? '')),
            'city' => trim((string)($addrData['city'] ?? $addrData['settlement'] ?? '')),
            'region' => trim((string)($addrData['region_with_type'] ?? $addrData['region'] ?? '')),
            'director' => trim((string)($mgmt['name'] ?? '')),
            'director_title' => trim((string)($mgmt['post'] ?? '')),
        ];
        $regTs = (int)($state['registration_date'] ?? 0);
        if ($regTs > 0) {
            if ($regTs > 9999999999) {
                $regTs = (int)floor($regTs / 1000);
            }
            $org['ogrn_date'] = date('d.m.Y', $regTs);
        }
        return ['ok' => true, 'source' => 'dadata', 'org' => self::trimOrg($org)];
    }

    /**
     * Free FNS egrul search (POST query → poll search-result). Best-effort.
     *
     * @return array{ok:bool,source?:string,org?:array<string,string>,error?:string}
     */
    private static function fromFns(string $inn): array
    {
        $url = 'https://egrul.nalog.ru/';
        $postCh = curl_init($url);
        if ($postCh === false) {
            return ['ok' => false, 'error' => t('docs.settings.inn.err_http')];
        }
        curl_setopt_array($postCh, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
                'Accept: application/json',
            ],
            CURLOPT_POSTFIELDS => http_build_query([
                'query' => $inn,
                'vyp3CaptchaToken' => '',
                'page' => '',
                'PreventChromeAutocomplete' => '',
            ]),
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $postRaw = curl_exec($postCh);
        $postCode = (int)curl_getinfo($postCh, CURLINFO_HTTP_CODE);
        if ($postRaw === false || $postCode < 200 || $postCode >= 300) {
            return ['ok' => false, 'error' => t('docs.settings.inn.err_fns')];
        }
        $postData = json_decode((string)$postRaw, true);
        if (!is_array($postData)) {
            return ['ok' => false, 'error' => t('docs.settings.inn.err_fns')];
        }
        $rows = is_array($postData['rows'] ?? null) ? $postData['rows'] : null;
        if (is_array($rows) && isset($rows[0]) && is_array($rows[0])) {
            return ['ok' => true, 'source' => 'fns', 'org' => self::orgFromFnsRow($rows[0], $inn)];
        }
        $token = trim((string)($postData['t'] ?? ''));
        if ($token === '') {
            return ['ok' => false, 'error' => t('docs.settings.inn.err_not_found')];
        }
        for ($i = 0; $i < 8; $i++) {
            usleep(400000);
            $get = curl_init($url . 'search-result/' . rawurlencode($token));
            if ($get === false) {
                break;
            }
            curl_setopt_array($get, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
                CURLOPT_TIMEOUT => 12,
                CURLOPT_CONNECTTIMEOUT => 5,
            ]);
            $raw = curl_exec($get);
            $code = (int)curl_getinfo($get, CURLINFO_HTTP_CODE);
            if ($raw === false || $code < 200 || $code >= 300) {
                continue;
            }
            $data = json_decode((string)$raw, true);
            $pollRows = is_array($data['rows'] ?? null) ? $data['rows'] : null;
            if (!is_array($pollRows) || $pollRows === []) {
                continue;
            }
            $row = is_array($pollRows[0] ?? null) ? $pollRows[0] : null;
            if ($row === null) {
                continue;
            }
            return ['ok' => true, 'source' => 'fns', 'org' => self::orgFromFnsRow($row, $inn)];
        }
        return ['ok' => false, 'error' => t('docs.settings.inn.err_not_found')];
    }

    /** @param array<string,mixed> $row */
    private static function orgFromFnsRow(array $row, string $inn): array
    {
        $name = trim((string)($row['n'] ?? $row['c'] ?? ''));
        return self::trimOrg([
            'inn' => $inn,
            'kpp' => trim((string)($row['p'] ?? '')),
            'ogrn' => trim((string)($row['o'] ?? '')),
            'name' => $name,
            'short_name' => $name,
            'address' => trim((string)($row['a'] ?? '')),
            'director_short' => trim((string)($row['g'] ?? '')),
            'director' => trim((string)($row['g'] ?? '')),
        ]);
    }

    /**
     * @param array<string,string> $org
     * @return array<string,string>
     */
    private static function trimOrg(array $org): array
    {
        $out = [];
        foreach ($org as $k => $v) {
            $v = trim($v);
            if ($v !== '' && in_array($k, DocsConfig::ORG_KEYS, true)) {
                $out[$k] = mb_substr($v, 0, 500);
            }
        }
        return $out;
    }
}
