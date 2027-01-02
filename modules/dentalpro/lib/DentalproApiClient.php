<?php
declare(strict_types=1);

/** Facade: stub or live POST methods. Sequential lock per connection. */
final class DentalproApiClient
{
    /** @var resource|null */
    private static $lockFh = null;

    /**
     * @param array<string,mixed> $params
     * @return array{ok:bool,http:int,json:mixed,raw:string,error?:string,data?:mixed}
     */
    public static function method(string $name, array $params = [], bool $v2 = false): array
    {
        unset($v2);
        $path = ltrim($name, '/');
        $res = self::call('POST', $path, $params);
        if (empty($res['ok'])) {
            return $res;
        }
        $json = $res['json'];
        $data = is_array($json) && array_key_exists('data', $json) ? $json['data'] : $json;
        $res['data'] = $data;
        return $res;
    }

    /**
     * @param array<string,mixed> $params
     * @return array{ok:bool,rows:list<array<string,mixed>>,error?:string}
     */
    public static function rows(string $name, array $params = [], bool $v2 = false): array
    {
        $res = self::method($name, $params, $v2);
        if (empty($res['ok'])) {
            return ['ok' => false, 'rows' => [], 'error' => (string)($res['error'] ?? 'method failed')];
        }
        return ['ok' => true, 'rows' => self::asRows($res['data'] ?? null)];
    }

    /**
     * @param mixed $data
     * @return list<array<string,mixed>>
     */
    public static function asRows($data): array
    {
        $rows = [];
        if (!is_array($data)) {
            return $rows;
        }
        if (array_is_list($data)) {
            foreach ($data as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }
            return $rows;
        }
        foreach ([
            'items', 'list', 'records', 'mediline_records', 'facts',
            'medical_appointments_records_fact', 'patients', 'doctors',
            'services', 'branches', 'payments', 'receipts',
        ] as $key) {
            if (isset($data[$key]) && is_array($data[$key])) {
                return self::asRows($data[$key]);
            }
        }
        if (isset($data['id']) || isset($data['patient_id']) || isset($data['record_id']) || isset($data['appointment_id'])) {
            $rows[] = $data;
        }
        return $rows;
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array{ok:bool,http:int,json:mixed,raw:string,error?:string}
     */
    public static function call(string $httpMethod, string $path, ?array $body = null): array
    {
        return self::withLock(static function () use ($httpMethod, $path, $body): array {
            return DentalproConfig::isStub()
                ? DentalproMockTransport::request($httpMethod, $path, $body)
                : DentalproLiveTransport::request($httpMethod, $path, $body);
        });
    }

    /** @return array{ok:bool,count?:int,branch_id?:int,error?:string} */
    public static function ping(): array
    {
        if (!DentalproConfig::apiReady()) {
            return ['ok' => false, 'error' => 'api config incomplete'];
        }
        $res = self::rows('getDoctors');
        if (!$res['ok']) {
            return ['ok' => false, 'error' => (string)($res['error'] ?? 'ping failed')];
        }
        $branch = DentalproConfig::branchId();
        if ($branch < 1) {
            $branches = self::rows('getBranches');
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
        $path = $dir . '/dentalpro-api.lock';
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
