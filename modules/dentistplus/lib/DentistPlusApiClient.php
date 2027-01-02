<?php
declare(strict_types=1);

/** Facade: stub or live REST. Sequential lock per connection. */
final class DentistPlusApiClient
{
    /** @var resource|null */
    private static $lockFh = null;

    /**
     * @param array<string,scalar|list<scalar>|null> $query
     * @return array{ok:bool,rows:list<array<string,mixed>>,total:int,page:int,lastPage:int,hasMore:bool,error?:string,raw?:string,json?:mixed}
     */
    public static function list(string $path, array $query = [], int $page = 1, int $perPage = 100): array
    {
        $perPage = max(1, min(200, $perPage));
        $query['page'] = $page;
        $query['per_page'] = $perPage;
        $qs = DentistPlusFields::query($query);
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
            $lastPage = (int)($meta['last_page'] ?? $page);
            $hasMore = ($lastPage > $page) || (count($rows) >= $perPage && $total > $page * $perPage);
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
     * Unpaged GET (schedule, record_statuses).
     *
     * @param array<string,scalar|list<scalar>|null> $query
     * @return array{ok:bool,rows:list<array<string,mixed>>,error?:string}
     */
    public static function getRows(string $path, array $query = []): array
    {
        $qs = DentistPlusFields::query($query);
        $full = $path;
        if ($qs !== '') {
            $full .= (str_contains($path, '?') ? '&' : '?') . $qs;
        }
        $res = self::call('GET', $full);
        if (empty($res['ok'])) {
            return ['ok' => false, 'rows' => [], 'error' => (string)($res['error'] ?? 'get failed')];
        }
        $json = $res['json'];
        $rows = [];
        if (is_array($json) && isset($json['data']) && is_array($json['data'])) {
            foreach ($json['data'] as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }
        } elseif (is_array($json) && array_is_list($json)) {
            foreach ($json as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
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
            return DentistPlusConfig::isStub()
                ? DentistPlusMockTransport::request($httpMethod, $path, $body)
                : DentistPlusLiveTransport::request($httpMethod, $path, $body);
        });
    }

    /** @return array{ok:bool,count?:int,branch_id?:int,error?:string} */
    public static function ping(): array
    {
        if (!DentistPlusConfig::apiReady()) {
            return ['ok' => false, 'error' => 'api config incomplete'];
        }
        if (DentistPlusConfig::isStub()) {
            $auth = self::call('POST', 'auth', ['login' => 'stub', 'pass' => 'stub']);
            if (empty($auth['ok'])) {
                return ['ok' => false, 'error' => (string)($auth['error'] ?? 'stub auth failed')];
            }
        }
        $res = self::list('doctors', [], 1, 10);
        if (!$res['ok']) {
            return ['ok' => false, 'error' => (string)($res['error'] ?? 'ping failed')];
        }
        $branch = DentistPlusConfig::branchId();
        if ($branch < 1) {
            $branches = self::list('branches', [], 1, 10);
            if (!empty($branches['ok']) && $branches['rows'] !== []) {
                $branch = (int)($branches['rows'][0]['id'] ?? 0);
            }
        }
        return ['ok' => true, 'count' => count($res['rows']), 'branch_id' => $branch];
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
        $path = $dir . '/dentistplus-api.lock';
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
