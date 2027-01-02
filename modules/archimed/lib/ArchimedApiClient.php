<?php
declare(strict_types=1);

/** Facade: stub or live REST. Sequential lock per connection. */
final class ArchimedApiClient
{
    /** @var resource|null */
    private static $lockFh = null;

    /**
     * @param list<string> $fields
     * @param array<string,scalar|null> $query
     * @return array{ok:bool,rows:list<array<string,mixed>>,total:int,page:int,error?:string,raw?:string,json?:mixed}
     */
    public static function list(string $method, array $fields = [], array $query = [], int $page = 1, int $limit = 100): array
    {
        $query['page'] = $page;
        $query['limit'] = $limit;
        $path = $method;
        $qs = ArchimedFields::query($fields, $query);
        if ($qs !== '') {
            $path .= '?' . $qs;
        }
        $res = self::call('GET', $path);
        if (empty($res['ok'])) {
            return [
                'ok' => false,
                'rows' => [],
                'total' => 0,
                'page' => $page,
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
            $total = (int)($json['total'] ?? count($rows));
        } elseif (is_array($json) && isset($json['doctors']) && is_array($json['doctors'])) {
            foreach ($json['doctors'] as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }
            $total = count($rows);
        }
        return ['ok' => true, 'rows' => $rows, 'total' => $total, 'page' => $page, 'json' => $json];
    }

    /**
     * @param list<string> $fields
     * @param array<string,scalar|null> $query
     * @return array{ok:bool,rows:list<array<string,mixed>>,error?:string}
     */
    public static function listAll(string $method, array $fields = [], array $query = [], int $maxPages = 50): array
    {
        $rows = [];
        for ($page = 1; $page <= $maxPages; $page++) {
            $res = self::list($method, $fields, $query, $page, 100);
            if (empty($res['ok'])) {
                return ['ok' => false, 'rows' => $rows, 'error' => (string)($res['error'] ?? 'list failed')];
            }
            foreach ($res['rows'] as $row) {
                $rows[] = $row;
            }
            if (count($res['rows']) < 100) {
                break;
            }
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
            return ArchimedConfig::isStub()
                ? ArchimedMockTransport::request($httpMethod, $path, $body)
                : ArchimedLiveTransport::request($httpMethod, $path, $body);
        });
    }

    /** @return array{ok:bool,count?:int,error?:string} */
    public static function ping(): array
    {
        if (!ArchimedConfig::apiReady()) {
            return ['ok' => false, 'error' => 'api config incomplete'];
        }
        $res = self::list('buildings', ['id', 'name'], [], 1, 10);
        if (!$res['ok']) {
            return ['ok' => false, 'error' => (string)($res['error'] ?? 'ping failed')];
        }
        return ['ok' => true, 'count' => count($res['rows'])];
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
        $path = $dir . '/archimed-api.lock';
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
