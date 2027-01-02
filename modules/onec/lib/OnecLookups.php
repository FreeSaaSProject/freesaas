<?php
declare(strict_types=1);

/**
 * Reference data an entity needs beside its own set (states, departments, client cards, …).
 * Every lookup goes through OnecProjector, so the same field policy applies. Lookups live in memory for one run
 * only and are never stored.
 *
 * Shape of `lookups.<name>` in an entity definition:
 *   set, key, fields            as for an entity
 *   order, filter, allowed_only optional query options
 *   match                       canonical field of the entity: load only the rows whose `match_field` (default key)
 *                               is one of the values on the current page
 *   match_type                  guid (default) | cast | scan; `match_cast` = set name, or `match_cast_from` = another lookup
 *                               scan: the set is read once per run and matched in memory (for references 1C cannot filter)
 *   scan_when                   `section.key` config flag: when the scoped query is refused, scan the whole set once
 *   scan_pages, scan_page_size  bounds of a scan (default 400 pages of 5000 rows)
 *   when_config                 `section.key` config flag: the lookup is used only when the flag is on
 *   required                    true: the entity is unavailable without this lookup
 *   identified_only             only in the identified data mode
 *   max_pages                   cap of a full lookup (default 50 pages of 1000)
 *   cursor_field, lookback_days only records from `lookback_days` before the connection's data horizon
 */
final class OnecLookups
{
    public const UNAVAILABLE = ['http_400', 'http_401', 'http_403', 'http_404', 'bad_filter'];

    /** @var array<string,array<string,list<array<string,mixed>>>|null> */
    private static array $cache = [];

    /** @var array<string,array{keys:list<string>,rows:array<string,string>}|null> */
    private static array $scans = [];

    /** @var array<string,list<string>> */
    private static array $dropped = [];

    private static string $horizon = '';

    public static function reset(string $horizon = ''): void
    {
        self::$cache = [];
        self::$scans = [];
        self::$dropped = [];
        self::$horizon = $horizon;
    }

    /**
     * @param array<string,mixed> $def
     * @return array<string,array<string,mixed>>
     */
    public static function active(array $def, bool $pseudo): array
    {
        $out = [];
        foreach ((array)($def['lookups'] ?? []) as $name => $l) {
            if (!is_array($l) || ($pseudo && !empty($l['identified_only']))) {
                continue;
            }
            if (isset($l['when_config']) && !self::flag((string)$l['when_config'])) {
                continue;
            }
            $out[(string)$name] = $l;
        }
        return $out;
    }

    /**
     * Load the full (unscoped) lookups of an entity.
     *
     * @param array<string,mixed> $def
     * @return array{ok:bool,error:string,data:array<string,array<string,list<array<string,mixed>>>>}
     */
    public static function full(OnecTransport $t, array $def, bool $pseudo): array
    {
        $data = [];
        foreach (self::active($def, $pseudo) as $name => $l) {
            if (isset($l['match'])) {
                continue;
            }
            $r = self::all($t, $l, $pseudo);
            if ($r['rows'] === null) {
                if (!empty($l['required']) || !in_array($r['error'], self::UNAVAILABLE, true)) {
                    return ['ok' => false, 'error' => $r['error'], 'data' => []];
                }
                $data[$name] = [];
                continue;
            }
            $data[$name] = $r['rows'];
        }
        return ['ok' => true, 'error' => '', 'data' => $data];
    }

    /**
     * Load the scoped lookups for one page of projected records.
     *
     * @param array<string,mixed> $def
     * @param list<array<string,mixed>> $page projected records
     * @return array{ok:bool,error:string,data:array<string,array<string,list<array<string,mixed>>>>}
     */
    public static function scoped(OnecTransport $t, array $def, array $page, bool $pseudo): array
    {
        $data = [];
        $all = (array)($def['lookups'] ?? []);
        foreach (self::active($def, $pseudo) as $name => $l) {
            if (!isset($l['match'])) {
                continue;
            }
            $ids = [];
            foreach ($page as $rec) {
                $v = (string)($rec[(string)$l['match']] ?? '');
                if (OnecODataTransport::isGuid($v)) {
                    $ids[$v] = true;
                }
            }
            $ids = array_map('strval', array_keys($ids));
            $data[$name] = [];
            if ($ids === []) {
                continue;
            }
            $field = (string)($l['match_field'] ?? $l['key']);
            $type = (string)($l['match_type'] ?? 'guid');
            if ($type === 'scan') {
                $r = self::scan($t, self::withoutMissing($t, $l, $pseudo), $pseudo, $field, $ids);
                if ($r['rows'] !== null) {
                    $data[$name] = $r['rows'];
                } elseif (!empty($l['required']) || !in_array($r['error'], self::UNAVAILABLE, true)) {
                    return ['ok' => false, 'error' => $r['error'], 'data' => []];
                }
                continue;
            }
            $cast = (string)($l['match_cast'] ?? '');
            if (isset($l['match_cast_from'])) {
                $cast = (string)($all[(string)$l['match_cast_from']]['set'] ?? '');
            }
            $l = self::withoutMissing($t, $l, $pseudo);
            $plan = OnecProjector::plan($l, $pseudo, ImportDataMode::keepStaffNames());
            $base = self::query($l, $plan);
            if (!in_array($field, $base['select'], true)) {
                $base['select'][] = $field;
            }
            $probe = OnecODataTransport::filterExpr(['field' => $field, 'op' => 'in', 'type' => $type, 'cast' => $cast, 'value' => [$ids[0]]]);
            $room = 1700 - strlen(OnecODataTransport::query($base)) - strlen(rawurlencode((string)$l['set']));
            $chunk = max(1, min(40, (int)floor($room / max(1, strlen(rawurlencode($probe . ' or '))))));
            $error = '';
            $cacheKey = 'scoped-fail:' . $l['set'] . ':' . $field . ':' . $cast;
            if (array_key_exists($cacheKey, self::$cache)) {
                $error = 'http_400';
            } else {
                foreach (array_chunk($ids, $chunk) as $part) {
                    $q = $base;
                    $q['filter'][] = ['field' => $field, 'op' => 'in', 'type' => $type, 'cast' => $cast, 'value' => $part];
                    $q['top'] = 1000;
                    $res = $t->fetch($q);
                    if (!$res['ok']) {
                        $error = $res['error'];
                        break;
                    }
                    foreach ($res['rows'] as $row) {
                        $p = OnecProjector::project($plan, $row, $l);
                        $k = (string)($row[$field] ?? $p['external_id']);
                        $data[$name][$k][] = $p;
                    }
                }
            }
            if ($error === '') {
                continue;
            }
            if (!in_array($error, self::UNAVAILABLE, true)) {
                return ['ok' => false, 'error' => $error, 'data' => []];
            }
            self::$cache[$cacheKey] = null;
            $data[$name] = [];
            if (self::flag((string)($l['scan_when'] ?? ''))) {
                $r = self::scan($t, $l, $pseudo, $field, $ids);
                if ($r['rows'] !== null) {
                    $data[$name] = $r['rows'];
                    continue;
                }
                if (!in_array($r['error'], self::UNAVAILABLE, true)) {
                    return ['ok' => false, 'error' => $r['error'], 'data' => []];
                }
            }
            if (!empty($l['required'])) {
                return ['ok' => false, 'error' => $error, 'data' => []];
            }
        }
        return ['ok' => true, 'error' => '', 'data' => $data];
    }

    /**
     * Read a whole set once per run and keep it packed in memory; returns the rows of `$ids` only.
     *
     * @param array<string,mixed> $l
     * @param list<string> $ids
     * @return array{rows:array<string,list<array<string,mixed>>>|null,error:string}
     */
    private static function scan(OnecTransport $t, array $l, bool $pseudo, string $index, array $ids): array
    {
        $plan = OnecProjector::plan($l, $pseudo, ImportDataMode::keepStaffNames());
        $q = self::query($l, $plan);
        if (!in_array($index, $q['select'], true)) {
            $q['select'][] = $index;
        }
        $q['top'] = max(100, min(5000, (int)($l['scan_page_size'] ?? 5000)));
        $ck = md5((string)json_encode([$q, $index]));
        if (!array_key_exists($ck, self::$scans)) {
            self::raiseMemory();
            $keys = array_merge(['external_id'], array_map('strval', array_keys($plan['map'])));
            $rows = [];
            $pages = max(1, (int)($l['scan_pages'] ?? 400));
            $complete = false;
            for ($i = 0; $i < $pages; $i++) {
                $res = $t->fetch($q);
                if (!$res['ok'] && !in_array($res['error'], self::UNAVAILABLE, true)) {
                    $res = $t->fetch($q);
                }
                if (!$res['ok']) {
                    if (in_array($res['error'], self::UNAVAILABLE, true)) {
                        self::$scans[$ck] = null;
                    }
                    return ['rows' => null, 'error' => $res['error']];
                }
                foreach ($res['rows'] as $row) {
                    $k = (string)($row[$index] ?? '');
                    if ($k === '') {
                        continue;
                    }
                    $p = OnecProjector::project($plan, $row, $l);
                    $vals = [];
                    foreach ($keys as $key) {
                        $vals[] = $key === 'external_id' && (string)$p['external_id'] === $k ? null : ($p[$key] ?? null);
                    }
                    $packed = (string)json_encode($vals, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                    $rows[$k] = isset($rows[$k]) ? $rows[$k] . "\n" . $packed : $packed;
                }
                $n = count($res['rows']);
                unset($res);
                if ($n < $q['top']) {
                    $complete = true;
                    break;
                }
                $q['skip'] += $n;
            }
            if (!$complete) {
                return ['rows' => null, 'error' => 'scan_limit'];
            }
            self::$scans[$ck] = ['keys' => $keys, 'rows' => $rows];
        }
        $scan = self::$scans[$ck];
        if ($scan === null) {
            return ['rows' => null, 'error' => 'http_404'];
        }
        $out = [];
        foreach ($ids as $id) {
            if (!isset($scan['rows'][$id])) {
                continue;
            }
            foreach (explode("\n", $scan['rows'][$id]) as $line) {
                $vals = (array)json_decode($line, true);
                $p = [];
                foreach ($scan['keys'] as $i => $key) {
                    $p[$key] = $key === 'external_id' ? ($vals[$i] ?? $id) : ($vals[$i] ?? null);
                }
                $out[$id][] = $p;
            }
        }
        return ['rows' => $out, 'error' => ''];
    }

    private static function raiseMemory(): void
    {
        $limit = trim((string)ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return;
        }
        $bytes = (int)$limit;
        $unit = strtolower(substr($limit, -1));
        $bytes *= ['g' => 1 << 30, 'm' => 1 << 20, 'k' => 1 << 10][$unit] ?? 1;
        if ($bytes < 1 << 30) {
            @ini_set('memory_limit', '1G');
        }
    }

    /**
     * Resolve the structured filters of an entity. `from_lookup` => [lookup, field] takes the most common value.
     *
     * @param array<string,mixed> $def
     * @param array<string,array<string,list<array<string,mixed>>>> $lookups
     * @return list<array<string,mixed>>|null null when a derived value is missing
     */
    public static function filters(array $def, array $lookups): ?array
    {
        $out = [];
        foreach ((array)($def['filter'] ?? []) as $f) {
            if (isset($f['from_config'])) {
                [$section, $key] = array_pad(explode('.', (string)$f['from_config'], 2), 2, '');
                $v = trim((string)Config::get($section, $key, ''));
                unset($f['from_config']);
                if ($v !== '') {
                    unset($f['from_lookup']);
                    $f['value'] = $v;
                    $out[] = $f;
                    continue;
                }
            }
            if (isset($f['from_lookup'])) {
                [$name, $field] = $f['from_lookup'];
                $count = [];
                foreach ($lookups[$name] ?? [] as $rows) {
                    foreach ($rows as $row) {
                        $v = (string)($row[$field] ?? '');
                        if ($v !== '') {
                            $count[$v] = ($count[$v] ?? 0) + 1;
                        }
                    }
                }
                if ($count === []) {
                    return null;
                }
                arsort($count);
                $f['value'] = (string)array_key_first($count);
                unset($f['from_lookup']);
            }
            $out[] = $f;
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $def
     * @param array{map:array<string,string>,select:list<string>} $plan
     * @return array<string,mixed>
     */
    public static function query(array $def, array $plan): array
    {
        $order = array_map('strval', (array)($def['order'] ?? []));
        return [
            'set' => (string)$def['set'],
            'select' => array_values(array_unique(array_merge($plan['select'], $order))),
            'key' => (string)$def['key'],
            'cursor_field' => '', 'after' => '', 'top' => 1000, 'skip' => 0,
            'order' => $order,
            'filter' => array_values((array)($def['filter'] ?? [])),
            'allowed_only' => !empty($def['allowed_only']),
        ];
    }

    /**
     * @param array<string,mixed> $l
     * @return array{rows:array<string,list<array<string,mixed>>>|null,error:string}
     */
    private static function all(OnecTransport $t, array $l, bool $pseudo, string $index = ''): array
    {
        $l = self::withoutMissing($t, $l, $pseudo);
        $plan = OnecProjector::plan($l, $pseudo, ImportDataMode::keepStaffNames());
        $q = self::query($l, $plan);
        if (isset($l['cursor_field'])) {
            $base = self::$horizon !== '' ? (int)strtotime(self::$horizon) : time();
            $q['cursor_field'] = (string)$l['cursor_field'];
            $q['after'] = date('Y-m-d', $base - max(1, (int)($l['lookback_days'] ?? 90)) * 86400) . 'T00:00:00';
            $q['select'][] = (string)$l['cursor_field'];
            $q['select'] = array_values(array_unique($q['select']));
            $q['top'] = max(10, min(1000, (int)($l['page_size'] ?? 200)));
        }
        $index = $index !== '' ? $index : (string)$l['key'];
        if (!in_array($index, $q['select'], true)) {
            $q['select'][] = $index;
        }
        $ck = md5((string)json_encode([$q, $index]));
        if (array_key_exists($ck, self::$cache)) {
            return ['rows' => self::$cache[$ck], 'error' => self::$cache[$ck] === null ? 'http_404' : ''];
        }
        $rows = [];
        $pages = max(1, (int)($l['max_pages'] ?? 50));
        for ($i = 0; $i < $pages; $i++) {
            $res = $t->fetch($q);
            if (!$res['ok']) {
                if (in_array($res['error'], self::UNAVAILABLE, true)) {
                    self::$cache[$ck] = null;
                }
                return ['rows' => null, 'error' => $res['error']];
            }
            foreach ($res['rows'] as $row) {
                $k = (string)($row[$index] ?? '');
                if ($k !== '') {
                    $rows[$k][] = OnecProjector::project($plan, $row, $l);
                }
            }
            if (count($res['rows']) < $q['top']) {
                break;
            }
            $q['skip'] += count($res['rows']);
        }
        self::$cache[$ck] = $rows;
        return ['rows' => $rows, 'error' => ''];
    }

    /**
     * Drop `optional` fields of a lookup when 1C does not know one of them (probed once per run).
     *
     * @param array<string,mixed> $l
     * @return array<string,mixed>
     */
    private static function withoutMissing(OnecTransport $t, array $l, bool $pseudo): array
    {
        $optional = array_keys(array_filter((array)$l['fields'], static fn ($f): bool => is_array($f) && !empty($f['optional'])));
        if ($optional === []) {
            return $l;
        }
        $ck = 'probe:' . md5((string)json_encode($l));
        if (!isset(self::$dropped[$ck])) {
            $probe = self::query($l, OnecProjector::plan($l, $pseudo, ImportDataMode::keepStaffNames()));
            $probe['top'] = 1;
            $res = $t->fetch($probe);
            $drop = [];
            if (!$res['ok'] && $res['error'] === 'http_400') {
                foreach ($optional as $k) {
                    $one = ['top' => 1, 'skip' => 0, 'set' => (string)$l['set'], 'key' => (string)$l['key'], 'cursor_field' => '', 'after' => '',
                        'select' => [(string)$l['key'], (string)$l['fields'][$k]['src']]];
                    $r1 = $t->fetch($one);
                    if (!$r1['ok']) {
                        $drop[] = (string)$k;
                    }
                }
            }
            self::$dropped[$ck] = $drop;
        }
        foreach (self::$dropped[$ck] as $k) {
            unset($l['fields'][$k]);
        }
        return $l;
    }

    private static function flag(string $spec): bool
    {
        if (!str_contains($spec, '.')) {
            return false;
        }
        [$section, $key] = explode('.', $spec, 2);
        return in_array(strtolower(trim((string)Config::get($section, $key, '0'))), ['1', 'true', 'yes', 'on'], true);
    }
}
