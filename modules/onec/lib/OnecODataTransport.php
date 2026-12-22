<?php
declare(strict_types=1);

require_once __DIR__ . '/OnecTransport.php';

/**
 * Standard OData interface of 1C:Enterprise (`.../odata/standard.odata`), GET only, HTTP Basic.
 * Every request goes through SafeHttp (https only, DNS pinned, size cap); LAN targets only when the connection
 * allows them. Error text from 1C is never kept: it can quote a record.
 */
final class OnecODataTransport implements OnecTransport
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

    public function __construct(string $baseUrl, string $user, string $pass, bool $allowPrivate = false, int $timeout = 30)
    {
        $this->base = rtrim(trim($baseUrl), '/');
        $this->user = $user;
        $this->pass = $pass;
        $this->allowPrivate = $allowPrivate;
        $this->timeout = max(5, min(120, $timeout));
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
        $r = $this->get($this->base . '/' . rawurlencode($set) . '?' . self::query($q), self::MAX_PAGE_BYTES, true);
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
        $parts = ['$format=json', '$top=' . max(1, min(1000, (int)($q['top'] ?? 200)))];
        $skip = max(0, (int)($q['skip'] ?? 0));
        if ($skip > 0) {
            $parts[] = '$skip=' . $skip;
        }
        $select = array_values(array_unique(array_filter(array_map('strval', (array)($q['select'] ?? [])), static fn (string $f): bool => preg_match('/^[\p{L}\p{N}_.]+$/u', $f) === 1)));
        if ($select !== []) {
            $parts[] = '$select=' . implode(',', array_map('rawurlencode', $select));
        }
        $field = (string)($q['cursor_field'] ?? '');
        $after = (string)($q['after'] ?? '');
        if ($field !== '' && preg_match('/^[\p{L}\p{N}_.]+$/u', $field) === 1 && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', $after) === 1) {
            $parts[] = '$filter=' . rawurlencode($field . " ge datetime'" . $after . "'");
        }
        $key = (string)($q['key'] ?? '');
        $order = array_values(array_filter([$field, $key], static fn (string $f): bool => $f !== '' && preg_match('/^[\p{L}\p{N}_.]+$/u', $f) === 1));
        if ($order !== []) {
            $parts[] = '$orderby=' . implode(',', array_map('rawurlencode', $order));
        }

        return implode('&', $parts);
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
        $res = SafeHttp::get($url, $maxBytes, $this->timeout, 0, $headers, $this->allowPrivate);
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
