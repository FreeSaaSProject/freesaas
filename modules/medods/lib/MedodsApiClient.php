<?php
declare(strict_types=1);

/** Facade: stub or live REST. Sequential lock per connection. Lists use limit/offset. */
final class MedodsApiClient
{
    /** @var resource|null */
    private static $lockFh = null;

    /**
     * @param array<string,scalar|list<scalar>|null> $query
     * @return array{ok:bool,rows:list<array<string,mixed>>,total:int,offset:int,hasMore:bool,error?:string,raw?:string,json?:mixed}
     */
    public static function list(string $path, array $query = [], int $offset = 0, int $limit = 100): array
    {
        $limit = max(1, min(100, $limit));
        $query['limit'] = $limit;
        $query['offset'] = max(0, $offset);
        $qs = MedodsFields::query($query);
        $full = $path;
        if ($qs !== '') {
            $full .= (str_contains($path, '?') ? '&' : '?') . $qs;
        }
        $res = self::call('GET', $full);
        if (empty($res['ok'])) {
            return [
                'ok' => false,
                'rows' => [],
                'total' => 0,
                'offset' => $offset,
                'hasMore' => false,
                'error' => (string)($res['error'] ?? 'list failed'),
                'raw' => (string)($res['raw'] ?? ''),
            ];
        }
        $json = $res['json'];
        $rows = [];
        $total = 0;
        if (is_array($json) && isset($json['data']) && is_array($json['data'])) {
            foreach ($json['data'] as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }
            $total = (int)($json['totalItems'] ?? count($rows));
        } elseif (is_array($json) && array_is_list($json)) {
            foreach ($json as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }
            $total = count($rows);
        } elseif (is_array($json)) {
            $rows[] = $json;
            $total = 1;
        }
        $hasMore = ($offset + count($rows)) < $total || (count($rows) >= $limit && $total > $offset + count($rows));
        if ($total === 0) {
            $hasMore = count($rows) >= $limit;
        }
        return [
            'ok' => true,
            'rows' => $rows,
            'total' => $total,
            'offset' => $offset,
            'hasMore' => $hasMore,
            'json' => $json,
        ];
    }

    /**
     * @param array<string,scalar|list<scalar>|null> $query
     * @return array{ok:bool,rows:list<array<string,mixed>>,error?:string}
     */
    public static function listAll(string $path, array $query = [], int $maxPages = 50, int $limit = 100): array
    {
        $rows = [];
        $offset = 0;
        for ($page = 0; $page < $maxPages; $page++) {
            $res = self::list($path, $query, $offset, $limit);
            if (empty($res['ok'])) {
                return ['ok' => false, 'rows' => $rows, 'error' => (string)($res['error'] ?? 'list failed')];
            }
            foreach ($res['rows'] as $row) {
                $rows[] = $row;
            }
            if (empty($res['hasMore']) || count($res['rows']) < 1) {
                break;
            }
            $offset += count($res['rows']);
        }
        return ['ok' => true, 'rows' => $rows];
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array{ok:bool,http:int,json:mixed,raw:string,error?:string}
     */
    public static function call(string $httpMethod, string $path, ?array $body = null): array
    {
        return self::withLock(static function () use ($httpMethod, $path, $body): array {
            return MedodsConfig::isStub()
                ? MedodsMockTransport::request($httpMethod, $path, $body)
                : MedodsLiveTransport::request($httpMethod, $path, $body);
        });
    }

    /** @return array{ok:bool,count?:int,clinic_id?:int,error?:string} */
    public static function ping(): array
    {
        if (!MedodsConfig::apiReady()) {
            return ['ok' => false, 'error' => 'api config incomplete'];
        }
        $res = self::list('users', [], 0, 10);
        if (!$res['ok']) {
            return ['ok' => false, 'error' => (string)($res['error'] ?? 'ping failed')];
        }
        $clinicId = MedodsConfig::clinicId();
        if ($clinicId < 1) {
            $clinics = self::list('clinics', [], 0, 10);
            if (!empty($clinics['ok']) && $clinics['rows'] !== []) {
                $clinicId = (int)($clinics['rows'][0]['id'] ?? 0);
            }
        }
        return ['ok' => true, 'count' => count($res['rows']), 'clinic_id' => $clinicId];
    }

    /**
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private static function withLock(callable $fn)
    {
        $dir = base_path('var');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $path = $dir . '/medods-api.lock';
        $fh = fopen($path, 'c');
        if ($fh === false) {
            return $fn();
        }
        flock($fh, LOCK_EX);
        self::$lockFh = $fh;
        try {
            return $fn();
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
            self::$lockFh = null;
        }
    }
}
