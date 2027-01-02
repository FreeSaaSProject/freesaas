<?php
declare(strict_types=1);

/**
 * Facade: stub or live. One sequential lock per clinic (portal requirement).
 */
final class InfodentApiClient
{
    /** @var resource|null */
    private static $lockFh = null;

    /**
     * @param array<string, scalar|null> $fields
     * @return array{ok:bool,spresult:int,spcomment:string,rows:list<array<string,string>>,raw:string,error?:string,http?:int}
     */
    public static function call(string $method, array $fields = [], ?int $filial = null): array
    {
        $xml = InfodentXml::envelope($method, $fields, $filial);
        return self::callXml($xml);
    }

    /**
     * @param list<string> $changeIds
     * @return array{ok:bool,spresult:int,spcomment:string,rows:list<array<string,string>>,raw:string,error?:string}
     */
    public static function accept(string $method, array $changeIds, ?int $filial = null): array
    {
        if ($changeIds === []) {
            return ['ok' => true, 'spresult' => 1, 'spcomment' => '', 'rows' => [], 'raw' => ''];
        }
        return self::callXml(InfodentXml::acceptEnvelope($method, $changeIds, $filial));
    }

    /**
     * @return array{ok:bool,spresult:int,spcomment:string,rows:list<array<string,string>>,raw:string,error?:string,http?:int}
     */
    public static function callXml(string $xml): array
    {
        return self::withLock(static function () use ($xml): array {
            $res = InfodentConfig::isStub()
                ? InfodentMockTransport::xml($xml)
                : InfodentLiveTransport::xml($xml);
            if (empty($res['ok'])) {
                return [
                    'ok' => false,
                    'spresult' => 0,
                    'spcomment' => '',
                    'rows' => [],
                    'raw' => (string)($res['body'] ?? ''),
                    'error' => (string)($res['error'] ?? 'transport failed'),
                    'http' => (int)($res['http'] ?? 0),
                ];
            }
            $parsed = InfodentXml::parse((string)$res['body']);
            $parsed['http'] = (int)($res['http'] ?? 0);
            return $parsed;
        });
    }

    /**
     * @param list<mixed> $params
     * @return array{ok:bool,rows:list<array<string,mixed>>,error?:string}
     */
    public static function biQuery(string $sql, array $params = []): array
    {
        return self::withLock(static function () use ($sql, $params): array {
            $res = InfodentConfig::isStub()
                ? InfodentMockTransport::bi($sql, $params)
                : InfodentLiveTransport::bi($sql, $params);
            if (empty($res['ok'])) {
                return ['ok' => false, 'rows' => [], 'error' => (string)($res['error'] ?? 'bi failed')];
            }
            $data = $res['result']['data'] ?? [];
            $rows = [];
            if (is_array($data)) {
                foreach ($data as $row) {
                    if (is_array($row)) {
                        $rows[] = $row;
                    }
                }
            }
            return ['ok' => true, 'rows' => $rows];
        });
    }

    /** @return array{ok:bool,count?:int,error?:string} */
    public static function ping(): array
    {
        if (!InfodentConfig::apiReady()) {
            return ['ok' => false, 'error' => 'api config incomplete'];
        }
        $res = self::call('GET_FILIAL_LIST', ['FILLIST' => '-1', 'VIEWINWEB' => '-1'], null);
        if (!$res['ok']) {
            return ['ok' => false, 'error' => (string)($res['error'] ?? 'ping failed')];
        }
        return ['ok' => true, 'count' => count($res['rows'])];
    }

    /** @return list<array<string,string>> */
    public static function filialRows(): array
    {
        $res = self::call('GET_FILIAL_LIST', ['FILLIST' => '-1', 'VIEWINWEB' => '-1'], null);
        return $res['ok'] ? $res['rows'] : [];
    }

    /**
     * Full client card from the portal (address, SNILS, passport when the feed is thin).
     *
     * @return array<string,string>
     */
    public static function clientInfo(string $pcode, ?int $filial = null): array
    {
        $pcode = trim($pcode);
        if ($pcode === '') {
            return [];
        }
        $res = self::call('CLIENT_INFO', ['PCODE' => $pcode], $filial);
        if (empty($res['ok'])) {
            return [];
        }
        foreach ($res['rows'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $code = trim((string)($row['PCODE'] ?? ''));
            if ($code === '' || $code === $pcode) {
                return $row;
            }
        }
        return [];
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
        $path = $dir . '/infodent-clinic.lock';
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
