<?php
declare(strict_types=1);

/**
 * Branch directory CRUD (base_branches).
 */
final class BranchesRepository
{
    /** @var list<string> */
    public const PRICE_FIELDS = ['price', 'price2', 'price3', 'price4', 'price5'];

    /** @var list<array<string,mixed>>|null */
    private static $allCache = null;

    public static function tableReady(): bool
    {
        return Database::tableExists('base_branches');
    }

    public static function clearCache(): void
    {
        self::$allCache = null;
    }

    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        return [
            'id' => 'ID',
            'name' => 'NAME',
            'code' => 'CODE',
            'num' => 'NUM',
            'enabled' => 'ENABLED',
        ];
    }

    /** @return array<string,string> */
    public static function priceFieldOptions(): array
    {
        $out = [];
        foreach (self::PRICE_FIELDS as $f) {
            $out[$f] = t('branches.price.' . $f);
        }
        return $out;
    }

    /**
     * @param array{q?:string,enabled?:string|int|null,limit?:int,offset?:int,order?:string} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!self::tableReady()) {
            return ['items' => [], 'total' => 0];
        }
        $pdo = Database::pdo();
        $where = ['1=1'];
        $params = [];

        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            if (ctype_digit($q)) {
                $where[] = '(ID = ? OR NAME LIKE ? OR CODE LIKE ? OR ADDRESS LIKE ? OR TEL LIKE ?)';
                $params[] = (int)$q;
                $like = '%' . $q . '%';
                array_push($params, $like, $like, $like, $like);
            } else {
                $where[] = '(NAME LIKE ? OR CODE LIKE ? OR ADDRESS LIKE ? OR TEL LIKE ?)';
                $like = '%' . $q . '%';
                array_push($params, $like, $like, $like, $like);
            }
        }

        if (array_key_exists('enabled', $opts) && $opts['enabled'] !== null && $opts['enabled'] !== '') {
            $where[] = 'ENABLED = ?';
            $params[] = (int)$opts['enabled'] > 0 ? 1 : 0;
        }

        $sqlWhere = implode(' AND ', $where);
        $stc = $pdo->prepare("SELECT COUNT(*) FROM base_branches WHERE $sqlWhere");
        $stc->execute($params);
        $total = (int)$stc->fetchColumn();

        $order = trim((string)($opts['order'] ?? '')) ?: 'NUM ASC, ID ASC';
        $limit = max(0, (int)($opts['limit'] ?? 100));
        $offset = max(0, (int)($opts['offset'] ?? 0));

        $sql = "SELECT * FROM base_branches WHERE $sqlWhere ORDER BY $order";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $items = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $items[] = self::normalizeRow($row);
        }
        return ['items' => $items, 'total' => $total];
    }

    /**
     * Request-memoized list of all branches ordered by NUM ASC, ID ASC.
     *
     * @return list<array<string,mixed>>
     */
    public static function all(bool $enabledOnly = false): array
    {
        if (self::$allCache === null) {
            if (!self::tableReady()) {
                self::$allCache = [];
            } else {
                $rows = Database::pdo()->query(
                    'SELECT * FROM base_branches ORDER BY NUM ASC, ID ASC'
                )->fetchAll(PDO::FETCH_ASSOC) ?: [];
                $list = [];
                foreach ($rows as $r) {
                    $list[] = self::normalizeRow($r);
                }
                self::$allCache = $list;
            }
        }
        if (!$enabledOnly) {
            return self::$allCache;
        }
        return array_values(array_filter(
            self::$allCache,
            static fn (array $b): bool => !empty($b['enabled'])
        ));
    }

    /**
     * @return array<int,string> id => name
     */
    public static function names(bool $enabledOnly = false): array
    {
        $out = [];
        foreach (self::all($enabledOnly) as $b) {
            $out[(int)$b['id']] = (string)$b['name'];
        }
        return $out;
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function find(int $id): ?array
    {
        if ($id < 1) {
            return null;
        }
        foreach (self::all(false) as $b) {
            if ((int)$b['id'] === $id) {
                return $b;
            }
        }
        return null;
    }

    /**
     * Working hours [hour_start, minute_start, hour_end, minute_end] for a branch, or null if inheriting calendar.
     *
     * @return array{hour_start:int,minute_start:int,hour_end:int,minute_end:int}|null
     */
    public static function workHours(int $branchId): ?array
    {
        $b = self::find($branchId);
        if ($b === null) {
            return null;
        }
        if ($b['hour_start'] === null || $b['hour_end'] === null) {
            return null;
        }
        return [
            'hour_start' => max(0, min(23, (int)$b['hour_start'])),
            'minute_start' => max(0, min(59, (int)($b['minute_start'] ?? 0))),
            'hour_end' => max(0, min(23, (int)$b['hour_end'])),
            'minute_end' => max(0, min(59, (int)($b['minute_end'] ?? 0))),
        ];
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,mixed>|null $existing
     * @return array<string,mixed>
     */
    public static function dataFromPost(array $post, ?array $existing = null): array
    {
        $name = array_key_exists('name', $post)
            ? trim((string)$post['name'])
            : trim((string)($existing['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException(t('branches.err.name_required'));
        }

        $codeRaw = array_key_exists('code', $post)
            ? trim((string)$post['code'])
            : trim((string)($existing['code'] ?? ''));
        $code = strtolower((string)preg_replace('/[^a-zA-Z0-9_-]+/', '-', $codeRaw));
        $code = trim($code, '-');

        $address = array_key_exists('address', $post)
            ? trim((string)$post['address'])
            : trim((string)($existing['address'] ?? ''));
        $tel = array_key_exists('tel', $post)
            ? trim((string)$post['tel'])
            : trim((string)($existing['tel'] ?? ''));

        [$hs, $ms] = self::parseHmInput($post, 'open_hm', 'hour_start', 'minute_start', $existing);
        [$he, $me] = self::parseHmInput($post, 'close_hm', 'hour_end', 'minute_end', $existing);
        if ($hs === null || $he === null) {
            $hs = null;
            $ms = null;
            $he = null;
            $me = null;
        }

        $priceField = array_key_exists('price_field', $post)
            ? trim((string)$post['price_field'])
            : (string)($existing['price_field'] ?? 'price');
        if (!in_array($priceField, self::PRICE_FIELDS, true)) {
            $priceField = 'price';
        }

        if (array_key_exists('catalog_root_ids', $post) || array_key_exists('catalog_roots_present', $post)) {
            $roots = self::parseRootIds($post['catalog_root_ids'] ?? []);
        } else {
            $roots = self::parseRootIds($existing['catalog_root_ids'] ?? []);
        }

        if (array_key_exists('enabled', $post)) {
            $enabled = !empty($post['enabled']) ? 1 : 0;
        } elseif ($existing !== null && !empty($post['form_submitted'])) {
            $enabled = 0;
        } else {
            $enabled = $existing !== null ? ((int)!empty($existing['enabled'])) : 1;
        }

        $num = array_key_exists('num', $post)
            ? (int)$post['num']
            : (int)($existing['num'] ?? 0);

        return [
            'name' => mb_substr($name, 0, 255),
            'code' => mb_substr($code, 0, 64),
            'address' => mb_substr($address, 0, 255),
            'tel' => mb_substr($tel, 0, 64),
            'hour_start' => $hs,
            'minute_start' => $ms,
            'hour_end' => $he,
            'minute_end' => $me,
            'catalog_root_ids' => $roots,
            'price_field' => $priceField,
            'enabled' => $enabled,
            'num' => $num,
        ];
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function create(array $data): int
    {
        self::assertUniqueCode((string)($data['code'] ?? ''), 0);
        $rootsJson = json_encode(array_values($data['catalog_root_ids'] ?? []), JSON_UNESCAPED_UNICODE);
        $st = Database::pdo()->prepare(
            'INSERT INTO base_branches
             (NAME, CODE, ADDRESS, TEL, HOUR_START, MINUTE_START, HOUR_END, MINUTE_END, CATALOG_ROOT_IDS, PRICE_FIELD, ENABLED, NUM, DT_CREATE)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            (string)$data['name'],
            (string)$data['code'],
            (string)$data['address'],
            (string)$data['tel'],
            $data['hour_start'],
            $data['minute_start'],
            $data['hour_end'],
            $data['minute_end'],
            $rootsJson,
            (string)$data['price_field'],
            (int)$data['enabled'],
            (int)$data['num'],
            time(),
        ]);
        self::clearCache();
        return (int)Database::pdo()->lastInsertId();
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function update(int $id, array $data): void
    {
        if ($id < 1) {
            return;
        }
        self::assertUniqueCode((string)($data['code'] ?? ''), $id);
        $rootsJson = json_encode(array_values($data['catalog_root_ids'] ?? []), JSON_UNESCAPED_UNICODE);
        $st = Database::pdo()->prepare(
            'UPDATE base_branches
             SET NAME = ?, CODE = ?, ADDRESS = ?, TEL = ?,
                 HOUR_START = ?, MINUTE_START = ?, HOUR_END = ?, MINUTE_END = ?,
                 CATALOG_ROOT_IDS = ?, PRICE_FIELD = ?, ENABLED = ?, NUM = ?
             WHERE ID = ?'
        );
        $st->execute([
            (string)$data['name'],
            (string)$data['code'],
            (string)$data['address'],
            (string)$data['tel'],
            $data['hour_start'],
            $data['minute_start'],
            $data['hour_end'],
            $data['minute_end'],
            $rootsJson,
            (string)$data['price_field'],
            (int)$data['enabled'],
            (int)$data['num'],
            $id,
        ]);
        self::clearCache();
    }

    /**
     * Count references across foreign operational tables (blocks hard delete).
     */
    public static function countReferences(int $branchId): int
    {
        if ($branchId < 1) {
            return 0;
        }
        $pdo = Database::pdo();
        $total = 0;
        foreach (BranchesSchema::SCOPED_TABLES as $table) {
            if (!Database::tableExists($table) || !Database::columnExists($table, 'ID_BRANCH')) {
                continue;
            }
            $st = $pdo->prepare('SELECT COUNT(*) FROM `' . $table . '` WHERE ID_BRANCH = ?');
            $st->execute([$branchId]);
            $total += (int)$st->fetchColumn();
            if ($total > 0) {
                return $total;
            }
        }
        return $total;
    }

    /**
     * @param list<int> $ids
     */
    public static function deleteByIds(array $ids): int
    {
        if (!self::tableReady()) {
            return 0;
        }
        $pdo = Database::pdo();
        $done = 0;
        foreach ($ids as $raw) {
            $id = (int)$raw;
            if ($id < 1 || self::countReferences($id) > 0) {
                continue;
            }
            if (Database::tableExists('base_staff_branches')) {
                $pdo->prepare('DELETE FROM base_staff_branches WHERE BRANCH_ID = ?')->execute([$id]);
            }
            if (Database::tableExists('base_branch_products')) {
                $pdo->prepare('DELETE FROM base_branch_products WHERE BRANCH_ID = ?')->execute([$id]);
            }
            $st = $pdo->prepare('DELETE FROM base_branches WHERE ID = ?');
            $st->execute([$id]);
            if ($st->rowCount() > 0) {
                $done++;
            }
        }
        self::clearCache();
        return $done;
    }

    /**
     * @param mixed $raw
     * @return list<int>
     */
    public static function parseRootIds($raw): array
    {
        if (is_string($raw)) {
            $trim = trim($raw);
            if ($trim === '') {
                return [];
            }
            $decoded = json_decode($trim, true);
            if (is_array($decoded)) {
                $raw = $decoded;
            } else {
                $raw = explode(',', $trim);
            }
        }
        if (!is_array($raw)) {
            return [];
        }
        $ids = [];
        foreach ($raw as $v) {
            $n = (int)$v;
            if ($n > 0) {
                $ids[$n] = $n;
            }
        }
        return array_values($ids);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function normalizeRow(array $row): array
    {
        $hs = $row['HOUR_START'] !== null ? (int)$row['HOUR_START'] : null;
        $ms = $row['MINUTE_START'] !== null ? (int)$row['MINUTE_START'] : null;
        $he = $row['HOUR_END'] !== null ? (int)$row['HOUR_END'] : null;
        $me = $row['MINUTE_END'] !== null ? (int)$row['MINUTE_END'] : null;
        $openHm = $hs !== null ? sprintf('%02d:%02d', $hs, $ms ?? 0) : '';
        $closeHm = $he !== null ? sprintf('%02d:%02d', $he, $me ?? 0) : '';
        $pf = (string)($row['PRICE_FIELD'] ?? 'price');
        if (!in_array($pf, self::PRICE_FIELDS, true)) {
            $pf = 'price';
        }
        return [
            'id' => (int)($row['ID'] ?? 0),
            'name' => (string)($row['NAME'] ?? ''),
            'code' => (string)($row['CODE'] ?? ''),
            'address' => (string)($row['ADDRESS'] ?? ''),
            'tel' => (string)($row['TEL'] ?? ''),
            'hour_start' => $hs,
            'minute_start' => $ms,
            'hour_end' => $he,
            'minute_end' => $me,
            'open_hm' => $openHm,
            'close_hm' => $closeHm,
            'hours_label' => ($openHm !== '' && $closeHm !== '') ? ($openHm . '–' . $closeHm) : '',
            'catalog_root_ids' => self::parseRootIds($row['CATALOG_ROOT_IDS'] ?? null),
            'price_field' => $pf,
            'enabled' => (int)($row['ENABLED'] ?? 0) > 0 ? 1 : 0,
            'num' => (int)($row['NUM'] ?? 0),
            'dt_create' => (int)($row['DT_CREATE'] ?? 0),
        ];
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,mixed>|null $existing
     * @return array{0:int|null,1:int|null}
     */
    private static function parseHmInput(
        array $post,
        string $hmKey,
        string $hKey,
        string $mKey,
        ?array $existing
    ): array {
        if (array_key_exists($hmKey, $post)) {
            $raw = trim((string)$post[$hmKey]);
            if ($raw === '') {
                return [null, null];
            }
            if (preg_match('/^(\d{1,2}):(\d{2})/', $raw, $m)) {
                return [max(0, min(23, (int)$m[1])), max(0, min(59, (int)$m[2]))];
            }
            return [null, null];
        }
        if (array_key_exists($hKey, $post)) {
            $hr = trim((string)$post[$hKey]);
            if ($hr === '') {
                return [null, null];
            }
            $mr = trim((string)($post[$mKey] ?? '0'));
            return [max(0, min(23, (int)$hr)), max(0, min(59, (int)$mr))];
        }
        if ($existing !== null && $existing[$hKey] !== null) {
            return [(int)$existing[$hKey], (int)($existing[$mKey] ?? 0)];
        }
        return [null, null];
    }

    private static function assertUniqueCode(string $code, int $excludeId): void
    {
        if ($code === '' || !self::tableReady()) {
            return;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID FROM base_branches WHERE CODE = ? AND ID <> ? LIMIT 1'
        );
        $st->execute([$code, $excludeId]);
        if ($st->fetchColumn()) {
            throw new InvalidArgumentException(t('branches.err.code_taken'));
        }
    }
}
