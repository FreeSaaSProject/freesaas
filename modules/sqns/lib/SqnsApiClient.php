<?php
declare(strict_types=1);

/** Facade: stub or live REST. Sequential lock per connection. */
final class SqnsApiClient
{
    /** @var resource|null */
    private static $lockFh = null;

    /**
     * @param array<string,scalar|list<scalar>|null> $query
     * @return array{ok:bool,rows:list<array<string,mixed>>,total:int,page:int,lastPage:int,hasMore:bool,error?:string,raw?:string,json?:mixed}
     */
    public static function list(string $path, array $query = [], int $page = 1, int $perPage = 100): array
    {
        $isPayments = str_contains($path, '/payments') || str_ends_with($path, 'payments');
        $query['page'] = $page;
        if ($isPayments) {
            $query['pageSize'] = $perPage;
        } else {
            $query['perPage'] = $perPage;
        }
        $qs = SqnsFields::query($query);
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
                'page' => $page,
                'lastPage' => $page,
                'hasMore' => false,
                'error' => (string)($res['error'] ?? 'list failed'),
                'raw' => (string)($res['raw'] ?? ''),
            ];
        }
        $json = $res['json'];
        $rows = [];
        $total = 0;
        $lastPage = $page;
        $hasMore = false;
        if (is_array($json) && isset($json['data']) && is_array($json['data'])) {
            foreach ($json['data'] as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }
            $meta = is_array($json['meta'] ?? null) ? $json['meta'] : [];
            $total = (int)($meta['total'] ?? count($rows));
            $lastPage = (int)($meta['lastPage'] ?? $page);
            $hasMore = !empty($meta['hasMore']) || ($lastPage > $page) || (count($rows) >= $perPage && $total > $page * $perPage);
        } elseif (is_array($json) && array_is_list($json)) {
            foreach ($json as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }
            $total = count($rows);
            $hasMore = false;
        } elseif (is_array($json)) {
            $rows[] = $json;
            $total = 1;
        }
        return [
            'ok' => true,
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'lastPage' => $lastPage,
            'hasMore' => $hasMore,
            'json' => $json,
        ];
    }

    /**
     * @param array<string,scalar|list<scalar>|null> $query
     * @return array{ok:bool,rows:list<array<string,mixed>>,error?:string}
     */
    public static function listAll(string $path, array $query = [], int $maxPages = 50, int $perPage = 100): array
    {
        $rows = [];
        for ($page = 1; $page <= $maxPages; $page++) {
            $res = self::list($path, $query, $page, $perPage);
            if (empty($res['ok'])) {
                return ['ok' => false, 'rows' => $rows, 'error' => (string)($res['error'] ?? 'list failed')];
            }
            foreach ($res['rows'] as $row) {
                $rows[] = $row;
            }
            if (empty($res['hasMore']) || count($res['rows']) < 1) {
                break;
            }
            if ($res['lastPage'] > 0 && $page >= $res['lastPage']) {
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
            return SqnsConfig::isStub()
                ? SqnsMockTransport::request($httpMethod, $path, $body)
                : SqnsLiveTransport::request($httpMethod, $path, $body);
        });
    }

    /** @return array{ok:bool,count?:int,org_id?:int,error?:string} */
    public static function ping(): array
    {
        if (!SqnsConfig::apiReady()) {
            return ['ok' => false, 'error' => 'api config incomplete'];
        }
        if (SqnsConfig::isStub()) {
            $auth = self::call('POST', 'api/v2/auth', ['email' => 'stub@example.test', 'password' => 'stub']);
            if (empty($auth['ok'])) {
                return ['ok' => false, 'error' => (string)($auth['error'] ?? 'stub auth failed')];
            }
        }
        $res = self::list('api/v2/employee', [], 1, 10);
        if (!$res['ok']) {
            return ['ok' => false, 'error' => (string)($res['error'] ?? 'ping failed')];
        }
        $org = SqnsConfig::isStub() ? 42 : SqnsLiveTransport::orgId();
        return ['ok' => true, 'count' => count($res['rows']), 'org_id' => $org];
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
        $path = $dir . '/sqns-api.lock';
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
