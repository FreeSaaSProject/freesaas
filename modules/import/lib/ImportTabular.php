<?php
declare(strict_types=1);

/**
 * CSV/TSV/XLSX (simple) tabular ingest → ImportApply (RM-12).
 * XLSX: first sheet as CSV-like rows when ZipArchive + SimpleXML available; else refuse.
 */
final class ImportTabular
{
    /** @var list<string> */
    public const SCHEMAS = ['clients', 'staff', 'services', 'procedures', 'cash_moves'];

    /**
     * @return array{ok:bool,headers?:list<string>,rows?:list<list<string>>,error?:string,format?:string}
     */
    public static function parseFile(string $path, string $originalName = ''): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return ['ok' => false, 'error' => 'file unreadable'];
        }
        $ext = strtolower(pathinfo($originalName !== '' ? $originalName : $path, PATHINFO_EXTENSION));
        if (in_array($ext, ['xlsx'], true)) {
            return self::parseXlsx($path);
        }
        $raw = file_get_contents($path);
        if ($raw === false || $raw === '') {
            return ['ok' => false, 'error' => 'empty file'];
        }
        if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
            $raw = substr($raw, 3);
        }
        $delim = ($ext === 'tsv' || substr_count($raw, "\t") > substr_count($raw, ',')) ? "\t" : ',';
        $lines = preg_split("/\r\n|\n|\r/", $raw) ?: [];
        $matrix = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $matrix[] = str_getcsv($line, $delim);
        }
        if ($matrix === []) {
            return ['ok' => false, 'error' => 'no rows'];
        }
        $headers = array_map(static fn ($h) => trim((string)$h), $matrix[0]);
        $rows = [];
        for ($i = 1, $n = count($matrix); $i < $n; $i++) {
            $rows[] = array_map(static fn ($c) => (string)$c, $matrix[$i]);
        }
        return ['ok' => true, 'headers' => $headers, 'rows' => $rows, 'format' => $delim === "\t" ? 'tsv' : 'csv'];
    }

    /**
     * @param list<string> $headers
     * @param list<list<string>> $rows
     * @param array<string,string> $mapping field => header
     * @return list<array<string,mixed>>
     */
    public static function mapRows(string $schema, array $headers, array $rows, array $mapping): array
    {
        $headerIndex = [];
        foreach ($headers as $i => $h) {
            $headerIndex[mb_strtolower(trim($h))] = $i;
        }
        $out = [];
        foreach ($rows as $row) {
            $item = [];
            foreach ($mapping as $field => $header) {
                $hi = $headerIndex[mb_strtolower(trim((string)$header))] ?? null;
                if ($hi === null) {
                    continue;
                }
                $item[$field] = isset($row[$hi]) ? trim((string)$row[$hi]) : '';
            }
            if ($item === []) {
                continue;
            }
            if (!isset($item['external_id']) || $item['external_id'] === '') {
                // Synthesize from phone/name when missing.
                $seed = (string)($item['phone'] ?? $item['tel'] ?? $item['name'] ?? '');
                if ($seed !== '') {
                    $item['external_id'] = 'row:' . substr(hash('sha1', $seed), 0, 16);
                }
            }
            $out[] = $item;
        }
        return $out;
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return array<string,mixed>
     */
    public static function toPayload(string $schema, array $items, array $opts = []): array
    {
        $section = match ($schema) {
            'clients' => 'clients',
            'staff' => 'staff',
            'services' => 'services',
            'procedures' => 'procedures',
            'cash_moves' => 'cash_moves',
            default => 'clients',
        };
        return [
            'schema_version' => '1',
            'source' => (string)($opts['source'] ?? 'tabular'),
            'tenant' => (string)($opts['tenant'] ?? ''),
            'external_batch_id' => (string)($opts['external_batch_id'] ?? ('tabular-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)))),
            'dry_run' => !empty($opts['dry_run']),
            'user_id' => (int)($opts['user_id'] ?? Auth::userId()),
            $section => $items,
            'meta' => ['schema' => $schema, 'channel' => 'tabular'],
        ];
    }

    /** Suggested field list for UI mapping. @return list<string> */
    public static function fieldsForSchema(string $schema): array
    {
        return match ($schema) {
            'clients' => ['external_id', 'name', 'phone', 'email', 'birthday', 'notes'],
            'staff' => ['external_id', 'name', 'phone', 'email', 'login', 'enabled'],
            'services' => ['external_id', 'name', 'price', 'category_id', 'time_sec', 'type_id'],
            'procedures' => [
                'external_id', 'dtstart', 'dtend', 'summ',
                'client_external_id', 'staff_external_id', 'service_external_id',
                'id_good', 'id_operator', 'id_user', 'notice',
            ],
            'cash_moves' => ['external_id', 'account_id', 'type_id', 'summ', 'dt', 'descr', 'direction'],
            default => ['external_id', 'name'],
        };
    }

    /**
     * Heuristic auto-map by header name similarity.
     *
     * @param list<string> $headers
     * @return array<string,string>
     */
    public static function autoMap(string $schema, array $headers): array
    {
        $aliases = [
            'external_id' => ['external_id', 'ext_id', 'id', 'код', 'ид'],
            'name' => ['name', 'фио', 'название', 'client', 'клиент', 'услуга'],
            'phone' => ['phone', 'tel', 'телефон', 'мобильный'],
            'email' => ['email', 'mail', 'e-mail', 'почта'],
            'birthday' => ['birthday', 'birth', 'др', 'дата рождения'],
            'notes' => ['notes', 'comment', 'комментарий', 'заметки'],
            'login' => ['login', 'логин'],
            'price' => ['price', 'цена', 'стоимость'],
            'summ' => ['summ', 'sum', 'amount', 'сумма'],
            'dtstart' => ['dtstart', 'start', 'начало', 'дата', 'datetime'],
            'dtend' => ['dtend', 'end', 'конец'],
            'account_id' => ['account_id', 'account', 'счет', 'счёт'],
            'type_id' => ['type_id', 'type', 'тип'],
            'descr' => ['descr', 'description', 'назначение', 'описание'],
            'client_external_id' => ['client_external_id', 'client_id', 'клиент_id'],
            'staff_external_id' => ['staff_external_id', 'staff_id', 'сотрудник'],
            'service_external_id' => ['service_external_id', 'service_id', 'услуга_id'],
        ];
        $map = [];
        $fields = self::fieldsForSchema($schema);
        $used = [];
        foreach ($fields as $field) {
            $cands = $aliases[$field] ?? [$field];
            foreach ($headers as $h) {
                $hl = mb_strtolower(trim($h));
                if ($hl === '' || isset($used[$hl])) {
                    continue;
                }
                foreach ($cands as $a) {
                    if ($hl === mb_strtolower($a) || str_contains($hl, mb_strtolower($a))) {
                        $map[$field] = $h;
                        $used[$hl] = true;
                        break 2;
                    }
                }
            }
        }
        return $map;
    }

    /**
     * Optional LLM header suggestion when llm module is on (best-effort).
     *
     * @param list<string> $headers
     * @return array<string,string>|null
     */
    public static function suggestMapWithLlm(string $schema, array $headers): ?array
    {
        if (!Config::moduleEnabled('llm') || !class_exists('LlmClient', false)) {
            return null;
        }
        // Soft: do not call network by default from UI path without explicit opt-in.
        return null;
    }

    /** @return array{ok:bool,headers?:list<string>,rows?:list<list<string>>,error?:string,format?:string} */
    private static function parseXlsx(string $path): array
    {
        if (!class_exists('ZipArchive')) {
            return ['ok' => false, 'error' => 'ZipArchive required for xlsx'];
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return ['ok' => false, 'error' => 'cannot open xlsx'];
        }
        $shared = [];
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        if (is_string($sharedXml) && $sharedXml !== '' && class_exists('SimpleXMLElement')) {
            $sx = @simplexml_load_string($sharedXml);
            if ($sx !== false) {
                foreach ($sx->si as $si) {
                    $shared[] = trim((string)($si->t ?? $si->r->t ?? ''));
                }
            }
        }
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        if (!is_string($sheet) || $sheet === '' || !class_exists('SimpleXMLElement')) {
            return ['ok' => false, 'error' => 'xlsx sheet1 unreadable'];
        }
        $xml = @simplexml_load_string($sheet);
        if ($xml === false) {
            return ['ok' => false, 'error' => 'xlsx xml parse failed'];
        }
        $matrix = [];
        foreach ($xml->sheetData->row as $row) {
            $cells = [];
            $col = 0;
            foreach ($row->c as $c) {
                $ref = (string)($c['r'] ?? '');
                $idx = self::colIndex($ref);
                while ($col < $idx) {
                    $cells[] = '';
                    $col++;
                }
                $type = (string)($c['t'] ?? '');
                $v = (string)($c->v ?? '');
                if ($type === 's' && isset($shared[(int)$v])) {
                    $v = $shared[(int)$v];
                }
                $cells[] = $v;
                $col++;
            }
            if ($cells !== []) {
                $matrix[] = $cells;
            }
        }
        if ($matrix === []) {
            return ['ok' => false, 'error' => 'xlsx empty'];
        }
        $headers = array_map(static fn ($h) => trim((string)$h), $matrix[0]);
        $rows = [];
        for ($i = 1, $n = count($matrix); $i < $n; $i++) {
            $rows[] = array_map(static fn ($c) => (string)$c, $matrix[$i]);
        }
        return ['ok' => true, 'headers' => $headers, 'rows' => $rows, 'format' => 'xlsx'];
    }

    private static function colIndex(string $ref): int
    {
        if (!preg_match('/^([A-Z]+)/i', $ref, $m)) {
            return 0;
        }
        $letters = strtoupper($m[1]);
        $n = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $n = $n * 26 + (ord($letters[$i]) - 64);
        }
        return max(0, $n - 1);
    }
}
