<?php
declare(strict_types=1);

/**
 * Official IDENT HTTP contract: IDENT is the client, FreeSaaS is the service.
 * GET answers are a JSON array. Errors are plain text with 4xx/5xx.
 */
final class IdentInbound
{
    public static function assertKey(): void
    {
        $expected = IdentConfig::integrationKey();
        $got = (string)($_SERVER['HTTP_IDENT_INTEGRATION_KEY'] ?? '');
        if ($expected === '') {
            if (IdentConfig::isStub()) {
                return;
            }
            self::fail(503, 'integration key not configured');
        }
        if ($got === '' || !hash_equals($expected, $got)) {
            self::fail(401, 'unauthorized');
        }
    }

    public static function emitJson(mixed $payload): void
    {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }

    public static function fail(int $code, string $message): void
    {
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        echo $message;
        exit;
    }

    /** @return array<string,mixed> */
    public static function readBody(): array
    {
        $raw = file_get_contents('php://input');
        if (!is_string($raw) || trim($raw) === '') {
            self::fail(400, 'empty body');
        }
        $trim = ltrim($raw);
        if ($trim !== '' && $trim[0] === '<') {
            $parsed = self::parseXml($raw);
            if ($parsed === null) {
                self::fail(400, 'invalid xml');
            }
            return $parsed;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            self::fail(400, 'invalid json');
        }
        return $decoded;
    }

    /**
     * @return array{Doctors:list<array<string,mixed>>,Branches:list<array<string,mixed>>,Intervals:list<array<string,mixed>>}|null
     */
    public static function normalizeTimetable(array $body): ?array
    {
        $doctors = self::rowsOf($body['Doctors'] ?? $body['doctors'] ?? null);
        $branches = self::rowsOf($body['Branches'] ?? $body['branches'] ?? null);
        $intervals = self::rowsOf($body['Intervals'] ?? $body['intervals'] ?? null);
        if ($doctors === null || $branches === null || $intervals === null) {
            return null;
        }
        return [
            'Doctors' => $doctors,
            'Branches' => $branches,
            'Intervals' => $intervals,
        ];
    }

    public static function queryTime(string $key): int
    {
        $raw = trim((string)($_GET[$key] ?? ''));
        if ($raw === '') {
            return 0;
        }
        $ts = strtotime($raw);
        return $ts === false ? 0 : $ts;
    }

    public static function queryInt(string $key, int $default, int $min, int $max): int
    {
        if (!isset($_GET[$key]) || $_GET[$key] === '') {
            return $default;
        }
        $n = (int)$_GET[$key];
        return max($min, min($max, $n));
    }

    /**
     * @param mixed $raw
     * @return list<array<string,mixed>>|null
     */
    private static function rowsOf($raw): ?array
    {
        if ($raw === null) {
            return [];
        }
        if (!is_array($raw)) {
            return null;
        }
        $rows = [];
        foreach ($raw as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /** @return array<string,mixed>|null */
    private static function parseXml(string $raw): ?array
    {
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($raw);
        libxml_use_internal_errors($prev);
        if ($xml === false) {
            return null;
        }
        $out = ['Doctors' => [], 'Branches' => [], 'Intervals' => []];
        foreach (['Doctors' => 'Doctor', 'Branches' => 'Branch', 'Intervals' => 'Interval'] as $wrap => $item) {
            $node = $xml->{$wrap} ?? null;
            if ($node === null) {
                continue;
            }
            foreach ($node->{$item} as $el) {
                $row = [];
                foreach ($el->attributes() as $k => $v) {
                    $row[(string)$k] = (string)$v;
                }
                $out[$wrap][] = $row;
            }
        }
        return $out;
    }
}
