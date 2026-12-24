<?php
declare(strict_types=1);

/** Public site hosts: storefront domains and external sites (embeds / analytics). */
final class SiteHostsRepository
{
    public const KIND_STOREFRONT = 'storefront';
    public const KIND_EXTERNAL = 'external';

    public static function tableReady(): bool
    {
        return Database::tableExists('base_site_hosts');
    }

    public static function hasKindColumn(): bool
    {
        return self::tableReady() && Database::columnExists('base_site_hosts', 'kind');
    }

    public static function normalizeKind(string $raw): string
    {
        $raw = strtolower(trim($raw));
        return $raw === self::KIND_EXTERNAL ? self::KIND_EXTERNAL : self::KIND_STOREFRONT;
    }

    public static function isStorefrontRow(?array $row): bool
    {
        if ($row === null) {
            return false;
        }
        return self::normalizeKind((string)($row['kind'] ?? self::KIND_STOREFRONT)) === self::KIND_STOREFRONT;
    }

    /**
     * Extra CORS / embed origins: hostnames, one per line or JSON list.
     *
     * @param mixed $raw
     * @return list<string>
     */
    public static function parseOrigins($raw): array
    {
        if (is_array($raw)) {
            $parts = $raw;
        } else {
            $s = trim((string)$raw);
            if ($s === '') {
                return [];
            }
            if ($s[0] === '[') {
                $decoded = json_decode($s, true);
                $parts = is_array($decoded) ? $decoded : [];
            } else {
                $parts = preg_split('/[\s,]+/', $s) ?: [];
            }
        }
        $out = [];
        foreach ($parts as $p) {
            $h = self::normalizeHost((string)$p);
            if ($h !== '' && strlen($h) <= 255 && !in_array($h, $out, true)) {
                $out[] = $h;
            }
        }
        return $out;
    }

    /** @param list<string> $origins */
    public static function encodeOrigins(array $origins): string
    {
        $origins = self::parseOrigins($origins);
        if ($origins === []) {
            return '';
        }
        $json = json_encode($origins, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($json) ? $json : '';
    }

    /** True when Origin/Referer host matches the row host or an extra origin. */
    public static function originMatches(array $row, string $originHost): bool
    {
        $originHost = self::normalizeHost($originHost);
        if ($originHost === '') {
            return false;
        }
        $host = self::normalizeHost((string)($row['host'] ?? ''));
        if ($host !== '' && ($originHost === $host || $originHost === 'www.' . $host || 'www.' . $originHost === $host)) {
            return true;
        }
        $origins = isset($row['origins']) && is_array($row['origins'])
            ? $row['origins']
            : self::parseOrigins($row['origins'] ?? '');
        foreach ($origins as $o) {
            $o = self::normalizeHost((string)$o);
            if ($o !== '' && ($originHost === $o || $originHost === 'www.' . $o || 'www.' . $originHost === $o)) {
                return true;
            }
        }
        return false;
    }

    private static function storefrontSql(): string
    {
        return self::hasKindColumn() ? " AND kind = 'storefront'" : '';
    }

    public static function normalizeHost(string $raw): string
    {
        $h = trim($raw);
        $h = preg_replace('#^https?://#i', '', $h) ?? $h;
        $h = strtolower(rtrim($h, '/'));
        if (($p = strpos($h, '/')) !== false) {
            $h = substr($h, 0, $p);
        }
        // Strip port for matching (keep in storage only if user entered host:port intentionally — we store without).
        if (($p = strpos($h, ':')) !== false) {
            $h = substr($h, 0, $p);
        }
        return $h;
    }

    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        return [
            'id' => 'id',
            'host' => 'host',
            'name' => 'name',
            'num' => 'num',
            'enabled' => 'enabled',
            'is_default' => 'is_default',
        ];
    }

    /**
     * @param array{q?:string,enabled?:string,order?:string,limit?:int,offset?:int} $opts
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
            $where[] = '(host LIKE ? OR name LIKE ? OR CAST(id AS CHAR) = ?)';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $q;
        }
        $en = (string)($opts['enabled'] ?? '');
        if ($en === '1' || $en === '0') {
            $where[] = 'enabled = ?';
            $params[] = (int)$en;
        }
        $sqlWhere = implode(' AND ', $where);
        $stc = $pdo->prepare("SELECT COUNT(*) FROM base_site_hosts WHERE $sqlWhere");
        $stc->execute($params);
        $total = (int)$stc->fetchColumn();

        $order = trim((string)($opts['order'] ?? ''));
        if ($order === '') {
            $order = 'is_default DESC, num ASC, host ASC';
        }
        $limit = max(0, (int)($opts['limit'] ?? 50));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $sql = 'SELECT ' . self::selectCols() . '
                FROM base_site_hosts WHERE ' . $sqlWhere . ' ORDER BY ' . $order;
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $items = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $items[] = self::normalizeRow($r);
        }
        return ['items' => $items, 'total' => $total];
    }

    /**
     * @return array<int,string> id => label; 0 = shared across all domains
     */
    public static function options(bool $includeShared = false): array
    {
        $out = [];
        if ($includeShared) {
            $out[0] = t('sites.hosts.option_shared');
        }
        if (!self::tableReady()) {
            return $out;
        }
        $kindSql = self::hasKindColumn() ? " WHERE kind = 'storefront'" : '';
        foreach (
            Database::pdo()->query(
                'SELECT id, host, name FROM base_site_hosts' . $kindSql . ' ORDER BY is_default DESC, num ASC, host ASC'
            )->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r
        ) {
            $label = (string)$r['host'];
            $n = trim((string)($r['name'] ?? ''));
            if ($n !== '') {
                $label .= ' — ' . $n;
            }
            $out[(int)$r['id']] = $label;
        }
        return $out;
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ' . self::selectCols() . ' FROM base_site_hosts WHERE id = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ? self::normalizeRow($row) : null;
    }

    public static function findByHost(string $host): ?array
    {
        $host = self::normalizeHost($host);
        if ($host === '' || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ' . self::selectCols() . '
             FROM base_site_hosts WHERE host = ? AND enabled = 1' . self::storefrontSql() . ' LIMIT 1'
        );
        $st->execute([$host]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ? self::normalizeRow($row) : null;
    }

    /** Enabled external registry row for this Host, or null. */
    public static function findExternalByHost(string $host): ?array
    {
        $row = self::findAnyByHost($host);
        if ($row === null || self::isStorefrontRow($row)) {
            return null;
        }
        return $row;
    }

    /** Any enabled row, including external (analytics / future embeds). */
    public static function findAnyByHost(string $host): ?array
    {
        $host = self::normalizeHost($host);
        if ($host === '' || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ' . self::selectCols() . '
             FROM base_site_hosts WHERE host = ? AND enabled = 1 LIMIT 1'
        );
        $st->execute([$host]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ? self::normalizeRow($row) : null;
    }

    public static function findDefault(): ?array
    {
        if (!self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->query(
            'SELECT ' . self::selectCols() . '
             FROM base_site_hosts WHERE is_default = 1 AND enabled = 1' . self::storefrontSql() . ' ORDER BY id ASC LIMIT 1'
        );
        $row = $st ? $st->fetch(PDO::FETCH_ASSOC) : false;
        if ($row) {
            return self::normalizeRow($row);
        }
        $st = Database::pdo()->query(
            'SELECT ' . self::selectCols() . '
             FROM base_site_hosts WHERE enabled = 1' . self::storefrontSql() . ' ORDER BY num ASC, id ASC LIMIT 1'
        );
        $row = $st ? $st->fetch(PDO::FETCH_ASSOC) : false;
        return $row ? self::normalizeRow($row) : null;
    }

    /**
     * @param array<string,mixed> $post
     * @return array<string,mixed>
     */
    public static function dataFromPost(array $post): array
    {
        $host = self::normalizeHost((string)($post['host'] ?? ''));
        if ($host === '') {
            throw new InvalidArgumentException(t('sites.hosts.err.host_required'));
        }
        if (strlen($host) > 255) {
            throw new InvalidArgumentException(t('sites.hosts.err.host_too_long'));
        }
        $theme = trim((string)($post['theme'] ?? 'default'));
        if ($theme === '' || !preg_match('/^[a-zA-Z0-9_-]+$/', $theme)) {
            $theme = 'default';
        }
        $roots = self::parseCatalogRootIds($post['catalog_root_ids'] ?? ($post['catalog_root_id'] ?? []));
        $kind = self::normalizeKind((string)($post['kind'] ?? self::KIND_STOREFRONT));
        $isDefault = !empty($post['is_default']) ? 1 : 0;
        if ($kind === self::KIND_EXTERNAL) {
            $isDefault = 0;
        }
        // free_ticket is set by product overlays via EventBus sites.host_edit.save (not here).
        return [
            'host' => $host,
            'kind' => $kind,
            'origins' => self::parseOrigins($post['origins'] ?? ''),
            'enabled' => !empty($post['enabled']) ? 1 : 0,
            'name' => mb_substr(trim((string)($post['name'] ?? '')), 0, 255),
            'theme' => $theme,
            'locale' => self::normalizeLocale((string)($post['locale'] ?? '')),
            'promo_id' => max(0, (int)($post['promo_id'] ?? 0)),
            'catalog_root_ids' => $roots,
            // BC: first selected folder (0 = entire catalog).
            'catalog_root_id' => $roots[0] ?? 0,
            'tel' => mb_substr(trim((string)($post['tel'] ?? '')), 0, 64),
            'is_default' => $isDefault,
            'num' => (int)($post['num'] ?? 0),
        ];
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        self::assertHostUnique((string)$data['host'], 0);
        $pdo = Database::pdo();
        if (!empty($data['is_default'])) {
            $pdo->exec('UPDATE base_site_hosts SET is_default = 0');
        }
        $roots = self::normalizeCatalogRootIds($data['catalog_root_ids'] ?? ($data['catalog_root_id'] ?? []));
        $rootId = $roots[0] ?? 0;
        $rootsJson = self::encodeCatalogRootIds($roots);
        $hasFt = Database::columnExists('base_site_hosts', 'free_ticket')
            && array_key_exists('free_ticket', $data);
        $hasMulti = Database::columnExists('base_site_hosts', 'catalog_root_ids');
        if ($hasMulti && $hasFt) {
            $st = $pdo->prepare(
                'INSERT INTO base_site_hosts
                    (host, enabled, name, theme, promo_id, catalog_root_id, catalog_root_ids, free_ticket, tel, is_default, num)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $data['host'],
                (int)$data['enabled'],
                $data['name'],
                $data['theme'],
                (int)$data['promo_id'],
                $rootId,
                $rootsJson,
                (int)$data['free_ticket'],
                $data['tel'],
                (int)$data['is_default'],
                (int)$data['num'],
            ]);
        } elseif ($hasMulti) {
            $st = $pdo->prepare(
                'INSERT INTO base_site_hosts
                    (host, enabled, name, theme, promo_id, catalog_root_id, catalog_root_ids, tel, is_default, num)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $data['host'],
                (int)$data['enabled'],
                $data['name'],
                $data['theme'],
                (int)$data['promo_id'],
                $rootId,
                $rootsJson,
                $data['tel'],
                (int)$data['is_default'],
                (int)$data['num'],
            ]);
        } elseif ($hasFt) {
            $st = $pdo->prepare(
                'INSERT INTO base_site_hosts
                    (host, enabled, name, theme, promo_id, catalog_root_id, free_ticket, tel, is_default, num)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $data['host'],
                (int)$data['enabled'],
                $data['name'],
                $data['theme'],
                (int)$data['promo_id'],
                $rootId,
                (int)$data['free_ticket'],
                $data['tel'],
                (int)$data['is_default'],
                (int)$data['num'],
            ]);
        } else {
            $st = $pdo->prepare(
                'INSERT INTO base_site_hosts
                    (host, enabled, name, theme, promo_id, catalog_root_id, tel, is_default, num)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $data['host'],
                (int)$data['enabled'],
                $data['name'],
                $data['theme'],
                (int)$data['promo_id'],
                $rootId,
                $data['tel'],
                (int)$data['is_default'],
                (int)$data['num'],
            ]);
        }
        $newId = (int)$pdo->lastInsertId();
        self::saveLocale($newId, $data);
        self::saveKindOrigins($newId, $data);
        self::saveBranch($newId, $data);
        return $newId;
    }

    /** Empty or a supported I18n locale code. */
    public static function normalizeLocale(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        return I18n::normalize($raw) ?? '';
    }

    /** @param array<string,mixed> $data */
    private static function saveLocale(int $id, array $data): void
    {
        if ($id < 1 || !array_key_exists('locale', $data)
            || !Database::columnExists('base_site_hosts', 'locale')) {
            return;
        }
        Database::pdo()->prepare('UPDATE base_site_hosts SET locale = ? WHERE id = ?')
            ->execute([self::normalizeLocale((string)$data['locale']), $id]);
    }

    /** @param array<string,mixed> $data */
    private static function saveBranch(int $id, array $data): void
    {
        if ($id < 1 || !array_key_exists('id_branch', $data)) {
            return;
        }
        $hasCol = class_exists('BranchesSchema', false)
            ? BranchesSchema::hasBranchColumn('base_site_hosts')
            : Database::columnExists('base_site_hosts', 'ID_BRANCH');
        if (!$hasCol) {
            return;
        }
        Database::pdo()->prepare('UPDATE base_site_hosts SET ID_BRANCH = ? WHERE id = ?')
            ->execute([max(0, (int)$data['id_branch']), $id]);
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Invalid host id');
        }
        self::assertHostUnique((string)$data['host'], $id);
        $pdo = Database::pdo();
        if (!empty($data['is_default'])) {
            $pdo->prepare('UPDATE base_site_hosts SET is_default = 0 WHERE id <> ?')->execute([$id]);
        }
        $roots = self::normalizeCatalogRootIds($data['catalog_root_ids'] ?? ($data['catalog_root_id'] ?? []));
        $rootId = $roots[0] ?? 0;
        $rootsJson = self::encodeCatalogRootIds($roots);
        $hasFt = Database::columnExists('base_site_hosts', 'free_ticket')
            && array_key_exists('free_ticket', $data);
        $hasMulti = Database::columnExists('base_site_hosts', 'catalog_root_ids');
        if ($hasMulti && $hasFt) {
            $st = $pdo->prepare(
                'UPDATE base_site_hosts SET
                    host = ?, enabled = ?, name = ?, theme = ?, promo_id = ?,
                    catalog_root_id = ?, catalog_root_ids = ?, free_ticket = ?, tel = ?, is_default = ?, num = ?
                 WHERE id = ?'
            );
            $st->execute([
                $data['host'],
                (int)$data['enabled'],
                $data['name'],
                $data['theme'],
                (int)$data['promo_id'],
                $rootId,
                $rootsJson,
                (int)$data['free_ticket'],
                $data['tel'],
                (int)$data['is_default'],
                (int)$data['num'],
                $id,
            ]);
        } elseif ($hasMulti) {
            $st = $pdo->prepare(
                'UPDATE base_site_hosts SET
                    host = ?, enabled = ?, name = ?, theme = ?, promo_id = ?,
                    catalog_root_id = ?, catalog_root_ids = ?, tel = ?, is_default = ?, num = ?
                 WHERE id = ?'
            );
            $st->execute([
                $data['host'],
                (int)$data['enabled'],
                $data['name'],
                $data['theme'],
                (int)$data['promo_id'],
                $rootId,
                $rootsJson,
                $data['tel'],
                (int)$data['is_default'],
                (int)$data['num'],
                $id,
            ]);
        } elseif ($hasFt) {
            $st = $pdo->prepare(
                'UPDATE base_site_hosts SET
                    host = ?, enabled = ?, name = ?, theme = ?, promo_id = ?,
                    catalog_root_id = ?, free_ticket = ?, tel = ?, is_default = ?, num = ?
                 WHERE id = ?'
            );
            $st->execute([
                $data['host'],
                (int)$data['enabled'],
                $data['name'],
                $data['theme'],
                (int)$data['promo_id'],
                $rootId,
                (int)$data['free_ticket'],
                $data['tel'],
                (int)$data['is_default'],
                (int)$data['num'],
                $id,
            ]);
        } else {
            $st = $pdo->prepare(
                'UPDATE base_site_hosts SET
                    host = ?, enabled = ?, name = ?, theme = ?, promo_id = ?,
                    catalog_root_id = ?, tel = ?, is_default = ?, num = ?
                 WHERE id = ?'
            );
            $st->execute([
                $data['host'],
                (int)$data['enabled'],
                $data['name'],
                $data['theme'],
                (int)$data['promo_id'],
                $rootId,
                $data['tel'],
                (int)$data['is_default'],
                (int)$data['num'],
                $id,
            ]);
        }
        self::saveLocale($id, $data);
        self::saveKindOrigins($id, $data);
        self::saveBranch($id, $data);
    }

    /** @param array<string,mixed> $data */
    private static function saveKindOrigins(int $id, array $data): void
    {
        if ($id < 1 || !self::hasKindColumn()) {
            return;
        }
        $kind = self::normalizeKind((string)($data['kind'] ?? self::KIND_STOREFRONT));
        $origins = self::encodeOrigins(
            isset($data['origins']) && is_array($data['origins'])
                ? $data['origins']
                : self::parseOrigins($data['origins'] ?? '')
        );
        if (strlen($origins) > 1024) {
            throw new InvalidArgumentException(t('sites.hosts.err.origins_too_long'));
        }
        Database::pdo()->prepare('UPDATE base_site_hosts SET kind = ?, origins = ? WHERE id = ?')
            ->execute([$kind, $origins, $id]);
        if ($kind === self::KIND_EXTERNAL) {
            Database::pdo()->prepare('UPDATE base_site_hosts SET is_default = 0 WHERE id = ?')->execute([$id]);
        }
    }

    /** Narrow write: switch only the skin of one host (agent ops / CLI); other fields untouched. */
    public static function setTheme(int $id, string $theme): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Invalid host id');
        }
        if (!preg_match('/^[a-zA-Z0-9_-]+$/', $theme)) {
            throw new InvalidArgumentException('Invalid theme id');
        }
        Database::pdo()->prepare('UPDATE base_site_hosts SET theme = ? WHERE id = ?')->execute([$theme, $id]);
    }

    /**
     * @param mixed $raw
     * @return list<int>
     */
    public static function parseCatalogRootIds($raw): array
    {
        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '' || $raw === '0') {
                return [];
            }
            if ($raw[0] === '[') {
                $decoded = json_decode($raw, true);
                return self::normalizeCatalogRootIds(is_array($decoded) ? $decoded : []);
            }
            $parts = preg_split('/[\s,]+/', $raw) ?: [];
            return self::normalizeCatalogRootIds($parts);
        }
        if (is_int($raw) || is_float($raw)) {
            $id = (int)$raw;
            return $id > 0 ? [$id] : [];
        }
        if (!is_array($raw)) {
            return [];
        }
        return self::normalizeCatalogRootIds($raw);
    }

    /**
     * @param mixed $raw
     * @return list<int>
     */
    public static function normalizeCatalogRootIds($raw): array
    {
        if (!is_array($raw)) {
            return self::parseCatalogRootIds($raw);
        }
        $out = [];
        foreach ($raw as $v) {
            $id = (int)$v;
            if ($id > 0 && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }
        sort($out, SORT_NUMERIC);
        return $out;
    }

    /** @param list<int> $ids */
    public static function encodeCatalogRootIds(array $ids): string
    {
        $ids = self::normalizeCatalogRootIds($ids);
        if ($ids === []) {
            return '';
        }
        $json = json_encode($ids, JSON_UNESCAPED_UNICODE);
        return is_string($json) ? $json : '';
    }

    /** @param list<int> $ids */
    public static function deleteByIds(array $ids): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        }));
        if ($ids === [] || !self::tableReady()) {
            return 0;
        }
        $in = implode(',', $ids);
        return (int)Database::pdo()->exec("DELETE FROM base_site_hosts WHERE id IN ($in)");
    }

    private static function assertHostUnique(string $host, int $exceptId): void
    {
        $st = Database::pdo()->prepare(
            'SELECT id FROM base_site_hosts WHERE host = ? AND id <> ? LIMIT 1'
        );
        $st->execute([$host, $exceptId]);
        if ($st->fetchColumn()) {
            throw new InvalidArgumentException(t('sites.hosts.err.host_taken'));
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function selectCols(): string
    {
        $cols = ['id', 'host', 'enabled', 'name', 'theme', 'promo_id', 'catalog_root_id'];
        if (Database::columnExists('base_site_hosts', 'kind')) {
            $cols[] = 'kind';
        }
        if (Database::columnExists('base_site_hosts', 'origins')) {
            $cols[] = 'origins';
        }
        if (Database::columnExists('base_site_hosts', 'locale')) {
            $cols[] = 'locale';
        }
        if (Database::columnExists('base_site_hosts', 'catalog_root_ids')) {
            $cols[] = 'catalog_root_ids';
        }
        if (Database::columnExists('base_site_hosts', 'free_ticket')) {
            $cols[] = 'free_ticket';
        }
        if (Database::columnExists('base_site_hosts', 'ID_BRANCH')) {
            $cols[] = 'ID_BRANCH AS id_branch';
        }
        $cols = array_merge($cols, ['tel', 'is_default', 'num']);
        return implode(', ', $cols);
    }

    private static function normalizeRow(array $row): array
    {
        $row['id'] = (int)$row['id'];
        $row['enabled'] = (int)$row['enabled'];
        $row['promo_id'] = (int)$row['promo_id'];
        $row['id_branch'] = (int)($row['id_branch'] ?? ($row['ID_BRANCH'] ?? 0));
        $legacyRoot = (int)($row['catalog_root_id'] ?? 0);
        if (array_key_exists('catalog_root_ids', $row)) {
            $roots = self::parseCatalogRootIds($row['catalog_root_ids']);
        } else {
            $roots = $legacyRoot > 0 ? [$legacyRoot] : [];
        }
        if ($roots === [] && $legacyRoot > 0) {
            $roots = [$legacyRoot];
        }
        $row['catalog_root_ids'] = $roots;
        $row['catalog_root_id'] = $roots[0] ?? 0;
        $row['free_ticket'] = (int)($row['free_ticket'] ?? 0);
        $row['is_default'] = (int)$row['is_default'];
        $row['num'] = (int)$row['num'];
        $row['host'] = (string)$row['host'];
        $row['kind'] = self::normalizeKind((string)($row['kind'] ?? self::KIND_STOREFRONT));
        $row['origins'] = self::parseOrigins($row['origins'] ?? '');
        $row['name'] = (string)($row['name'] ?? '');
        $row['theme'] = (string)($row['theme'] ?? 'default');
        $row['locale'] = (string)($row['locale'] ?? '');
        $row['tel'] = (string)($row['tel'] ?? '');
        return $row;
    }
}
