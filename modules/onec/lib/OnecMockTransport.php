<?php
declare(strict_types=1);

require_once __DIR__ . '/OnecTransport.php';
require_once __DIR__ . '/OnecWriteTransport.php';

/**
 * OData simulator: serves the synthetic fixtures of a plugin through the same OnecTransport contract as the real
 * transport. Used by tests, demos and acceptance before a real database is available.
 *
 * It honours `$select`, the lower bound on the cursor field, the ordering, `$top` and `$skip`; every request is
 * recorded so a test can prove which fields were asked for. With `$ignoreSelect` it behaves like a careless
 * server that returns whole records — the hub must still drop everything outside the allowlist.
 */
final class OnecMockTransport implements OnecTransport, OnecWriteTransport
{
    /** @var array<string,list<array<string,mixed>>> */
    private $data;
    /** @var bool */
    private $ignoreSelect;
    /** @var string */
    private $failWith = '';

    /** @var list<array<string,mixed>> */
    public array $requests = [];

    /** @var list<array<string,mixed>> recorded writes (OData and HTTP) */
    public array $writes = [];

    /** @var int */
    private $seq = 9000;

    /** @param array<string,list<array<string,mixed>>> $fixtures */
    public function __construct(array $fixtures, bool $ignoreSelect = false)
    {
        $this->data = $fixtures;
        $this->ignoreSelect = $ignoreSelect;
    }

    /** Make every following call fail with this code (`''` = healthy). */
    public function failWith(string $code): void
    {
        $this->failWith = $code;
    }

    public function entitySets(): array
    {
        if ($this->failWith !== '') {
            return ['ok' => false, 'sets' => [], 'error' => $this->failWith];
        }

        return ['ok' => true, 'sets' => array_keys($this->data), 'error' => ''];
    }

    public function fetch(array $q): array
    {
        $this->requests[] = $q;
        if ($this->failWith !== '') {
            return ['ok' => false, 'rows' => [], 'error' => $this->failWith];
        }
        $rows = $this->data[(string)($q['set'] ?? '')] ?? null;
        if ($rows === null) {
            return ['ok' => false, 'rows' => [], 'error' => 'http_404'];
        }
        $field = (string)($q['cursor_field'] ?? '');
        $key = (string)($q['key'] ?? '');
        $after = (string)($q['after'] ?? '');
        if ($field !== '' && $after !== '') {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => (string)($r[$field] ?? '') >= $after));
        }
        usort($rows, static function (array $a, array $b) use ($field, $key): int {
            if ($field !== '') {
                $c = strcmp((string)($a[$field] ?? ''), (string)($b[$field] ?? ''));
                if ($c !== 0) {
                    return $c;
                }
            }

            return strcmp((string)($a[$key] ?? ''), (string)($b[$key] ?? ''));
        });
        $rows = array_slice($rows, max(0, (int)($q['skip'] ?? 0)), max(1, (int)($q['top'] ?? 200)));
        $select = array_map('strval', (array)($q['select'] ?? []));
        if (!$this->ignoreSelect && $select !== []) {
            $rows = array_map(static fn (array $r): array => array_intersect_key($r, array_flip($select)), $rows);
        }

        return ['ok' => true, 'rows' => $rows, 'error' => ''];
    }

    public function odataCreate(string $set, array $fields): array
    {
        $this->writes[] = ['kind' => 'odata', 'op' => 'create', 'set' => $set, 'fields' => $fields];
        if ($this->failWith !== '') {
            return ['ok' => false, 'id' => '', 'error' => $this->failWith];
        }
        if ($set === '' || !isset($this->data[$set])) {
            $this->data[$set] = [];
        }
        $this->seq++;
        $id = sprintf('00000000-0000-4000-8000-%012d', $this->seq);
        $row = $fields;
        $row['Ref_Key'] = $id;
        $this->data[$set][] = $row;

        return ['ok' => true, 'id' => $id, 'error' => ''];
    }

    public function odataPatch(string $set, string $id, array $fields): array
    {
        $this->writes[] = ['kind' => 'odata', 'op' => 'patch', 'set' => $set, 'id' => $id, 'fields' => $fields];
        if ($this->failWith !== '') {
            return ['ok' => false, 'id' => '', 'error' => $this->failWith];
        }
        foreach ($this->data[$set] ?? [] as $i => $row) {
            if ((string)($row['Ref_Key'] ?? '') === $id) {
                $this->data[$set][$i] = array_merge($row, $fields);

                return ['ok' => true, 'id' => $id, 'error' => ''];
            }
        }

        return ['ok' => false, 'id' => '', 'error' => 'http_404'];
    }

    public function odataDelete(string $set, string $id): array
    {
        $this->writes[] = ['kind' => 'odata', 'op' => 'delete', 'set' => $set, 'id' => $id];
        if ($this->failWith !== '') {
            return ['ok' => false, 'id' => '', 'error' => $this->failWith];
        }
        foreach ($this->data[$set] ?? [] as $i => $row) {
            if ((string)($row['Ref_Key'] ?? '') === $id) {
                $this->data[$set][$i]['DeletionMark'] = true;

                return ['ok' => true, 'id' => $id, 'error' => ''];
            }
        }

        return ['ok' => true, 'id' => $id, 'error' => ''];
    }

    public function http(string $method, string $path, array $headers, string $body): array
    {
        unset($headers);
        $this->writes[] = ['kind' => 'http', 'method' => strtoupper($method), 'path' => $path, 'body' => $body];
        if ($this->failWith !== '') {
            return ['ok' => false, 'http' => 0, 'body' => '', 'error' => $this->failWith];
        }
        $this->seq++;
        $id = sprintf('mock-%d', $this->seq);
        $payload = ['Parameters' => ['id' => $id, 'UserToken' => 'mock-user-token', 'Result' => true, 'record_id' => $id], 'Errors' => ['code' => 0, 'message' => '']];

        return ['ok' => true, 'http' => 200, 'body' => (string)json_encode($payload), 'error' => ''];
    }
}
