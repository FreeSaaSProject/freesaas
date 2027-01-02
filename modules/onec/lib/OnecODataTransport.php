<?php
declare(strict_types=1);

require_once __DIR__ . '/OnecTransport.php';
require_once __DIR__ . '/OnecWriteTransport.php';

/**
 * Standard OData interface of 1C:Enterprise (`.../odata/standard.odata`), HTTP Basic.
 * Pull is GET. Writes (POST/PATCH/DELETE) are used only when a connection enables push.
 * Every request goes through SafeHttp (https, DNS pinned, size cap); LAN targets only when the connection
 * allows them, plain http only for hosts listed in `[onec] allow_http_hosts`. Error text from 1C is never kept: it can quote a record.
 */
final class OnecODataTransport implements OnecTransport, OnecWriteTransport
{
    private const MAX_PAGE_BYTES = 16 * 1024 * 1024;
    private const MAX_META_BYTES = 32 * 1024 * 1024;

    /** @var string */
    private $base;
    /** @var string */
    private $user;
    /** @var string */
    private $pass;
    /** @var bool */
    private $allowPrivate;
    /** @var int */
    private $timeout;
    /** @var string */
    private $httpBase;
    /** @var bool */
    private $allowHttp;

    public function __construct(string $baseUrl, string $user, string $pass, bool $allowPrivate = false, int $timeout = 30, string $httpBase = '', bool $allowHttp = false)
    {
        $this->base = rtrim(trim($baseUrl), '/');
        $this->user = $user;
        $this->pass = $pass;
        $this->allowPrivate = $allowPrivate;
        $this->timeout = max(5, min(120, $timeout));
        $this->allowHttp = $allowHttp;
        $derived = preg_replace('#/odata/standard\.odata$#i', '', $this->base) ?: $this->base;
        $this->httpBase = rtrim(trim($httpBase) !== '' ? trim($httpBase) : (string)$derived, '/');
    }

    public function entitySets(): array
    {
        $r = $this->get($this->base . '/$metadata', self::MAX_META_BYTES, false);
        if (!$r['ok']) {
            return ['ok' => false, 'sets' => [], 'error' => $r['error']];
        }

        return ['ok' => true, 'sets' => self::parseEntitySets($r['body']), 'error' => ''];
    }

    public function fetch(array $q): array
    {
        $set = (string)($q['set'] ?? '');
        if ($set === '' || preg_match('/^[\p{L}\p{N}_]+$/u', $set) !== 1) {
            return ['ok' => false, 'rows' => [], 'error' => 'bad_set'];
        }
        $query = self::query($q);
        if ($query === 'invalid') {
            return ['ok' => false, 'rows' => [], 'error' => 'bad_filter'];
        }
        $r = $this->get($this->base . '/' . rawurlencode($set) . '?' . $query, self::MAX_PAGE_BYTES, true);
        if (!$r['ok']) {
            return ['ok' => false, 'rows' => [], 'error' => $r['error']];
        }
        $j = json_decode($r['body'], true);
        if (!is_array($j)) {
            return ['ok' => false, 'rows' => [], 'error' => 'bad_json'];
        }
        if (isset($j['odata.error']) || isset($j['error'])) {
            $e = is_array($j['odata.error'] ?? null) ? $j['odata.error'] : (is_array($j['error'] ?? null) ? $j['error'] : []);

            return ['ok' => false, 'rows' => [], 'error' => 'odata_' . self::code($e['code'] ?? '')];
        }
        $rows = [];
        foreach (is_array($j['value'] ?? null) ? $j['value'] : [] as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return ['ok' => true, 'rows' => $rows, 'error' => ''];
    }

    /**
     * Query string of one page (public for tests: the allowlist is visible in `$select`).
     *
     * @param array<string,mixed> $q
     */
    public static function query(array $q): string
    {
        $parts = ['$format=json', '$top=' . max(1, min(5000, (int)($q['top'] ?? 200)))];
        $skip = max(0, (int)($q['skip'] ?? 0));
        if ($skip > 0) {
            $parts[] = '$skip=' . $skip;
        }
        $select = array_values(array_unique(array_filter(array_map('strval', (array)($q['select'] ?? [])), static fn (string $f): bool => preg_match('#^[\p{L}\p{N}_.]+(/[\p{L}\p{N}_]+)?$#u', $f) === 1)));
        if ($select !== []) {
            $parts[] = '$select=' . implode(',', array_map(static fn (string $f): string => str_replace('%2F', '/', rawurlencode($f)), $select));
        }
        $field = (string)($q['cursor_field'] ?? '');
        $after = (string)($q['after'] ?? '');
        $filters = [];
        if ($field !== '' && preg_match('/^[\p{L}\p{N}_.]+$/u', $field) === 1 && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', $after) === 1) {
            $filters[] = $field . " ge datetime'" . $after . "'";
        }
        foreach ((array)($q['filter'] ?? []) as $f) {
            $expr = is_array($f) ? self::filterExpr($f) : '';
            if ($expr === '') {
                return 'invalid';
            }
            $filters[] = $expr;
        }
        if ($filters !== []) {
            $parts[] = '$filter=' . rawurlencode(implode(' and ', $filters));
        }
        $key = (string)($q['key'] ?? '');
        $extra = array_map('strval', (array)($q['order'] ?? []));
        $order = array_values(array_unique(array_filter(array_merge([$field, $key], $extra), static fn (string $f): bool => $f !== '' && preg_match('/^[\p{L}\p{N}_.]+$/u', $f) === 1)));
        if ($order !== []) {
            $parts[] = '$orderby=' . implode(',', array_map('rawurlencode', $order));
        }
        if (!empty($q['allowed_only'])) {
            $parts[] = 'allowedOnly=true';
        }

        return implode('&', $parts);
    }

    /**
     * @param array<string,mixed> $f
     */
    public static function filterExpr(array $f): string
    {
        $field = (string)($f['field'] ?? '');
        $op = (string)($f['op'] ?? 'eq');
        $type = (string)($f['type'] ?? 'string');
        if (preg_match('/^[\p{L}\p{N}_]{1,100}$/u', $field) !== 1) {
            return '';
        }
        $lit = static function ($v) use ($type, $f): string {
            $v = is_scalar($v) ? (string)$v : '';
            switch ($type) {
                case 'guid':
                    return self::isGuid($v) ? "guid'" . $v . "'" : '';
                case 'cast':
                    $cast = (string)($f['cast'] ?? '');
                    return self::isGuid($v) && preg_match('/^[\p{L}\p{N}_]{1,100}$/u', $cast) === 1 ? "cast(guid'" . $v . "','" . $cast . "')" : '';
                case 'bool':
                    return in_array($v, ['1', 'true'], true) ? 'true' : 'false';
                case 'number':
                    return is_numeric($v) ? (string)(0 + $v) : '';
                case 'string':
                    return preg_match('/^[\p{L}\p{N}_ .-]{0,100}$/u', $v) === 1 ? "'" . $v . "'" : '';
            }

            return '';
        };
        if ($op === 'in') {
            $ors = [];
            foreach ((array)($f['value'] ?? []) as $v) {
                $l = $lit($v);
                if ($l === '') {
                    return '';
                }
                $ors[] = $field . ' eq ' . $l;
            }

            return $ors === [] ? '' : '(' . implode(' or ', $ors) . ')';
        }
        if ($op === 'startswith') {
            $l = $type === 'string' ? $lit($f['value'] ?? '') : '';

            return $l === '' || $l === "''" ? '' : 'startswith(' . $field . ',' . $l . ')';
        }
        if (!in_array($op, ['eq', 'ne', 'gt'], true)) {
            return '';
        }
        $l = $lit($f['value'] ?? '');

        return $l === '' ? '' : $field . ' ' . $op . ' ' . $l;
    }

    public static function isGuid(string $v): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v) === 1;
    }

    /** @return list<string> */
    public static function parseEntitySets(string $xml): array
    {
        if ($xml === '' || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            return [];
        }
        $prev = libxml_use_internal_errors(true);
        try {
            $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
            if ($doc === false) {
                return [];
            }
            $names = [];
            foreach ($doc->xpath("//*[local-name()='EntitySet']") ?: [] as $node) {
                $n = (string)($node['Name'] ?? '');
                if ($n !== '' && preg_match('/^[\p{L}\p{N}_]{1,120}$/u', $n) === 1) {
                    $names[$n] = true;
                }
            }

            return array_keys($names);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    public function odataCreate(string $set, array $fields): array
    {
        return $this->writeJson('POST', $this->entityUrl($set), $fields);
    }

    public function odataPatch(string $set, string $id, array $fields): array
    {
        $url = $this->entityUrl($set, $id);
        if ($url === '') {
            return ['ok' => false, 'id' => '', 'error' => 'bad_key'];
        }

        return $this->writeJson('PATCH', $url, $fields, $id);
    }

    public function odataDelete(string $set, string $id): array
    {
        $url = $this->entityUrl($set, $id);
        if ($url === '') {
            return ['ok' => false, 'id' => '', 'error' => 'bad_key'];
        }
        $r = $this->send('DELETE', $url, '', true);
        if (!$r['ok']) {
            return ['ok' => false, 'id' => '', 'error' => $r['error']];
        }

        return ['ok' => true, 'id' => $id, 'error' => ''];
    }

    public function http(string $method, string $path, array $headers, string $body): array
    {
        $path = '/' . ltrim($path, '/');
        if ($this->httpBase === '' || preg_match('#\s#', $path) === 1) {
            return ['ok' => false, 'http' => 0, 'body' => '', 'error' => 'bad_url'];
        }
        $headers = array_values($headers);
        $headers[] = 'User-Agent: FreeSaaS-onec/1.0';
        if ($this->user !== '' || $this->pass !== '') {
            $headers[] = 'Authorization: Basic ' . base64_encode($this->user . ':' . $this->pass);
        }
        $res = SafeHttp::send($method, $this->httpBase . $path, $body, $headers, self::MAX_PAGE_BYTES, $this->timeout, $this->allowPrivate, !$this->allowHttp);
        if (!$res['ok'] && (int)$res['http'] === 0) {
            return ['ok' => false, 'http' => 0, 'body' => '', 'error' => self::errorCode((string)$res['error'], 0)];
        }

        return [
            'ok' => !empty($res['ok']),
            'http' => (int)$res['http'],
            'body' => (string)$res['body'],
            'error' => !empty($res['ok']) ? '' : self::errorCode((string)$res['error'], (int)$res['http']),
        ];
    }

    private function entityUrl(string $set, string $id = ''): string
    {
        if ($set === '' || preg_match('/^[\p{L}\p{N}_]+$/u', $set) !== 1) {
            return '';
        }
        $url = $this->base . '/' . rawurlencode($set);
        if ($id !== '') {
            if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id) !== 1) {
                return '';
            }
            $url .= "(guid'" . $id . "')";
        }

        return $url . '?$format=json';
    }

    /**
     * @param array<string,mixed> $fields
     * @return array{ok:bool,id:string,error:string}
     */
    private function writeJson(string $method, string $url, array $fields, string $fallbackId = ''): array
    {
        if ($url === '') {
            return ['ok' => false, 'id' => '', 'error' => 'bad_set'];
        }
        $r = $this->send($method, $url, (string)json_encode($fields, JSON_UNESCAPED_UNICODE), true);
        if (!$r['ok']) {
            return ['ok' => false, 'id' => '', 'error' => $r['error']];
        }
        $j = json_decode($r['body'], true);
        $id = is_array($j) ? trim((string)($j['Ref_Key'] ?? '')) : '';
        if ($id === '') {
            $id = $fallbackId;
        }

        return ['ok' => true, 'id' => $id, 'error' => ''];
    }

    /** @return array{ok:bool,body:string,error:string} */
    private function send(string $method, string $url, string $body, bool $json): array
    {
        $headers = [
            'Accept: ' . ($json ? 'application/json' : 'application/xml'),
            'Content-Type: application/json',
            'User-Agent: FreeSaaS-onec/1.0',
        ];
        if ($this->user !== '' || $this->pass !== '') {
            $headers[] = 'Authorization: Basic ' . base64_encode($this->user . ':' . $this->pass);
        }
        $res = SafeHttp::send($method, $url, $body, $headers, self::MAX_PAGE_BYTES, $this->timeout, $this->allowPrivate, !$this->allowHttp);
        if (!$res['ok']) {
            return ['ok' => false, 'body' => '', 'error' => self::errorCode((string)$res['error'], (int)$res['http'])];
        }

        return ['ok' => true, 'body' => $res['body'], 'error' => ''];
    }

    /** @return array{ok:bool,body:string,error:string} */
    private function get(string $url, int $maxBytes, bool $json): array
    {
        $headers = [
            'Accept: ' . ($json ? 'application/json' : 'application/xml'),
            'User-Agent: FreeSaaS-onec/1.0',
        ];
        if ($this->user !== '' || $this->pass !== '') {
            $headers[] = 'Authorization: Basic ' . base64_encode($this->user . ':' . $this->pass);
        }
        $res = SafeHttp::get($url, $maxBytes, $this->timeout, 0, $headers, $this->allowPrivate, !$this->allowHttp);
        if (!$res['ok']) {
            return ['ok' => false, 'body' => '', 'error' => self::errorCode((string)$res['error'], (int)$res['http'])];
        }

        return ['ok' => true, 'body' => $res['body'], 'error' => ''];
    }

    private static function errorCode(string $error, int $http): string
    {
        if ($http > 0 && preg_match('/^http \d+$/', $error) === 1) {
            return 'http_' . $http;
        }
        $e = strtolower($error);
        if (str_contains($e, 'private target') || str_contains($e, 'blocked host')) {
            return 'blocked_target';
        }
        if (str_contains($e, 'https required')) {
            return 'https_required';
        }
        if (str_contains($e, 'too large')) {
            return 'too_large';
        }
        if (str_contains($e, 'timed out') || str_contains($e, 'timeout')) {
            return 'timeout';
        }
        if (str_contains($e, 'ssl') || str_contains($e, 'certificate')) {
            return 'tls';
        }

        return 'transport_error';
    }

    /** @param mixed $v */
    private static function code($v): string
    {
        $s = strtolower(trim(is_scalar($v) ? (string)$v : ''));
        $s = (string)preg_replace('/[^a-z0-9]+/', '_', $s);

        return $s === '' ? 'error' : substr($s, 0, 24);
    }
}
