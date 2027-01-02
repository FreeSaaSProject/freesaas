<?php
declare(strict_types=1);

final class ClientsRepository
{
    /** Portal password write path: password_hash (argon2id/bcrypt), never plaintext. */
    public static function hashClientPassword(string $plain): string
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        $hash = password_hash($plain, $algo);
        if (!is_string($hash) || $hash === '') {
            throw new RuntimeException('password_hash failed');
        }

        return $hash;
    }

    /** Tel/mail in list/view: director-only (not SHOW_ADMINISTRATOR_DATA). */
    /**
     * Business contacts (phone, mail). CLIENTS_CRM_ACCESS lets sales roles (human or digital
     * employee) see contacts of clients without SUPERADMIN_ACCESS.
     */
    public static function canViewPii(): bool
    {
        return Auth::capability('SUPERADMIN_ACCESS') || Auth::capability('CLIENTS_CRM_ACCESS');
    }

    /**
     * Non-super / non-CRM: only clients with an event or order touching today (local day).
     * SUPERADMIN_ACCESS and CLIENTS_CRM_ACCESS: unrestricted (sales + digital employees).
     */
    public static function canAccessClient(int $id): bool
    {
        if ($id < 1) {
            return false;
        }
        if (Auth::capability('SUPERADMIN_ACCESS') || Auth::capability('CLIENTS_CRM_ACCESS')) {
            return true;
        }
        return self::clientIdsActiveOnDay(self::todayBounds(), [$id]) !== [];
    }

    public const TRUST_VERIFIED = 'verified';
    public const TRUST_UNVERIFIED = 'unverified';

    public static function normalizeTrustTier(string $tier): string
    {
        $tier = strtolower(trim($tier));
        return $tier === self::TRUST_UNVERIFIED ? self::TRUST_UNVERIFIED : self::TRUST_VERIFIED;
    }

    public static function hasTrustTierColumn(): bool
    {
        return Database::tableExists('base_clients')
            && Database::columnExists('base_clients', 'trust_tier');
    }

    public static function setTrustTier(int $clientId, string $tier): void
    {
        if ($clientId < 1 || !self::hasTrustTierColumn()) {
            return;
        }
        $tier = self::normalizeTrustTier($tier);
        Database::pdo()->prepare('UPDATE base_clients SET trust_tier = ? WHERE id = ?')
            ->execute([$tier, $clientId]);
        EventBus::emit('clients.updated', ['id' => $clientId, 'data' => ['trust_tier' => $tier]]);
    }

    public static function trustTierOf(int $clientId): string
    {
        if ($clientId < 1 || !self::hasTrustTierColumn()) {
            return self::TRUST_VERIFIED;
        }
        $st = Database::pdo()->prepare('SELECT trust_tier FROM base_clients WHERE id = ? LIMIT 1');
        $st->execute([$clientId]);
        $raw = (string)($st->fetchColumn() ?: '');
        return self::normalizeTrustTier($raw);
    }

    /**
     * @return array{0:int,1:int} [dayStart, dayEnd] unix
     */
    public static function todayBounds(): array
    {
        $start = mktime(0, 0, 0) ?: time();
        $end = mktime(23, 59, 59) ?: ($start + 86399);
        return [$start, $end];
    }

    /**
     * Client ids with event (DTSTART) or order (DT_CREATE) in [from,to].
     *
     * @param array{0:int,1:int} $bounds
     * @param list<int>|null $limitIds optional IN filter
     * @return list<int>
     */
    public static function clientIdsActiveOnDay(array $bounds, ?array $limitIds = null): array
    {
        $from = (int)($bounds[0] ?? 0);
        $to = (int)($bounds[1] ?? 0);
        if ($from < 1 || $to < $from) {
            return [];
        }
        $ids = [];
        $limitSql = '';
        $limitParams = [];
        if ($limitIds !== null) {
            $clean = [];
            foreach ($limitIds as $id) {
                $id = (int)$id;
                if ($id > 0) {
                    $clean[$id] = true;
                }
            }
            $clean = array_keys($clean);
            if ($clean === []) {
                return [];
            }
            $limitSql = ' AND ID_USER IN (' . implode(',', array_fill(0, count($clean), '?')) . ')';
            $limitParams = $clean;
        }
        $pdo = Database::pdo();
        if (Database::tableExists('base_events') && Database::columnExists('base_events', 'ID_USER')) {
            $st = $pdo->prepare(
                'SELECT DISTINCT ID_USER FROM base_events
                 WHERE ID_USER > 0 AND DTSTART >= ? AND DTSTART <= ?' . $limitSql
            );
            $st->execute(array_merge([$from, $to], $limitParams));
            while ($id = $st->fetchColumn()) {
                $ids[(int)$id] = true;
            }
        }
        if (Database::tableExists('base_orders') && Database::columnExists('base_orders', 'ID_USER')) {
            $dtCol = Database::columnExists('base_orders', 'DT_CREATE') ? 'DT_CREATE' : 'DT_SAVE';
            $st = $pdo->prepare(
                "SELECT DISTINCT ID_USER FROM base_orders
                 WHERE ID_USER > 0 AND {$dtCol} >= ? AND {$dtCol} <= ?" . $limitSql
            );
            $st->execute(array_merge([$from, $to], $limitParams));
            while ($id = $st->fetchColumn()) {
                $ids[(int)$id] = true;
            }
        }
        return array_keys($ids);
    }

    /** @return array<string,string> request sort key => SQL expression */
    public static function listSortMap(): array
    {
        $map = [
            'id' => 'c.id',
            'name' => 'c.name',
            'tel' => 'c.tel',
            'mail' => 'c.mail',
            'birthday' => 'c.birthday',
            'registered' => 'c.registered_at',
            'enabled' => 'c.enabled',
        ];
        if (Database::tableExists('base_client_statuses')) {
            $map['status'] = 's.name';
        } else {
            $map['status'] = 'c.status_id';
        }
        return $map;
    }

    /**
     * @param array{q?:string,enabled?:string|null,status_id?:int|null,tag_id?:int|null,limit?:int,offset?:int,order?:string} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!Database::tableExists('base_clients')) {
            return ['items' => [], 'total' => 0];
        }
        $q = trim((string)($opts['q'] ?? ''));
        $enabled = $opts['enabled'] ?? null;
        $statusId = array_key_exists('status_id', $opts) ? $opts['status_id'] : null;
        $tagId = array_key_exists('tag_id', $opts) ? $opts['tag_id'] : null;
        $limit = (int)($opts['limit'] ?? 100);
        if ($limit < 0) {
            $limit = 0;
        } elseif ($limit > 0) {
            $limit = min(3000, max(1, $limit));
        }
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $order = trim((string)($opts['order'] ?? ''));
        if ($order === '') {
            // Legacy show_users default: ORDER BY id DESC (newest first).
            $order = 'c.id DESC';
        }

        $where = ['1=1'];
        $params = [];
        if ($enabled === '1' || $enabled === '0') {
            $where[] = 'c.enabled = ?';
            $params[] = (int)$enabled;
        }
        if ($statusId !== null && $statusId !== '' && (int)$statusId > 0) {
            $where[] = 'c.status_id = ?';
            $params[] = (int)$statusId;
        }
        if (
            $tagId !== null && $tagId !== '' && (int)$tagId > 0
            && Database::tableExists('base_client_tag_links')
        ) {
            $where[] = 'EXISTS (
                SELECT 1 FROM base_client_tag_links tl
                WHERE tl.client_id = c.id AND tl.tag_id = ?
            )';
            $params[] = (int)$tagId;
        }
        if ($q !== '') {
            if (self::canViewPii()) {
                $where[] = '(c.name LIKE ? OR c.tel LIKE ? OR c.mail LIKE ? OR c.id = ?)';
                $like = '%' . $q . '%';
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
                $params[] = ctype_digit($q) ? (int)$q : 0;
            } else {
                $where[] = '(c.name LIKE ? OR c.id = ?)';
                $like = '%' . $q . '%';
                $params[] = $like;
                $params[] = ctype_digit($q) ? (int)$q : 0;
            }
        }
        if (!Auth::capability('SUPERADMIN_ACCESS') && !Auth::capability('CLIENTS_CRM_ACCESS')) {
            $activeIds = self::clientIdsActiveOnDay(self::todayBounds());
            if ($activeIds === []) {
                return ['items' => [], 'total' => 0];
            }
            $where[] = 'c.id IN (' . implode(',', array_map('intval', $activeIds)) . ')';
        }
        $trustTier = $opts['trust_tier'] ?? null;
        if (
            is_string($trustTier) && $trustTier !== ''
            && self::hasTrustTierColumn()
        ) {
            $where[] = 'c.trust_tier = ?';
            $params[] = self::normalizeTrustTier($trustTier);
        }
        $sqlWhere = implode(' AND ', $where);
        $pdo = Database::pdo();

        $stCount = $pdo->prepare("SELECT COUNT(*) FROM base_clients c WHERE $sqlWhere");
        $stCount->execute($params);
        $total = (int)$stCount->fetchColumn();

        $joinStatus = Database::tableExists('base_client_statuses');
        $statusSelect = $joinStatus ? ', s.name AS status_name' : ', NULL AS status_name';
        $statusJoin = $joinStatus
            ? ' LEFT JOIN base_client_statuses s ON s.id = c.status_id'
            : '';

        $trustSelect = self::hasTrustTierColumn() ? ', c.trust_tier' : ", 'verified' AS trust_tier";
        $sql = "SELECT c.id, c.name, c.tel, c.mail, c.birthday, c.gender, c.enabled, c.status_id,
                    c.staff_user_id, c.subscribe, c.registered_at
                    $trustSelect
                    $statusSelect
             FROM base_clients c
             $statusJoin
             WHERE $sqlWhere
             ORDER BY $order";
        if ($limit > 0) {
            $sql .= " LIMIT $limit OFFSET $offset";
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $items = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $tagMap = self::tagNamesByClientIds(array_map(static function (array $r): int {
            return (int)$r['id'];
        }, $items));
        foreach ($items as &$item) {
            $item['tag_names'] = $tagMap[(int)$item['id']] ?? [];
        }
        unset($item);

        return ['items' => $items, 'total' => $total];
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_clients')) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_clients WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Client card linked to a staff user (Volga Thermy employee / oper ID_USER).
     *
     * @return array<string,mixed>|null
     */
    public static function findByStaffUserId(int $staffUserId): ?array
    {
        if ($staffUserId < 1 || !Database::tableExists('base_clients')) {
            return null;
        }
        if (!Database::columnExists('base_clients', 'staff_user_id')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_clients WHERE staff_user_id = ? ORDER BY id ASC LIMIT 1'
        );
        $st->execute([$staffUserId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Match by exact tel (caller should normalize phone first). */
    public static function findByTel(string $tel): ?array
    {
        $tel = trim($tel);
        if ($tel === '' || !Database::tableExists('base_clients')) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_clients WHERE tel = ? LIMIT 1');
        $st->execute([$tel]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Lookup by normalized digits (11-digit 7… or last 10).
     */
    public static function findByPhoneDigits(string $digits): ?array
    {
        $digits = preg_replace('/\D+/', '', $digits) ?? '';
        if ($digits === '') {
            return null;
        }
        if (strlen($digits) === 11 && $digits[0] === '8') {
            $digits = '7' . substr($digits, 1);
        }
        $row = self::findByTel($digits);
        if ($row !== null) {
            return $row;
        }
        if (strlen($digits) >= 10) {
            $tail = substr($digits, -10);
            $found = self::list([
                'q' => $tail,
                'enabled' => null,
                'limit' => 10,
                'offset' => 0,
            ]);
            foreach ($found['items'] as $item) {
                $d = preg_replace('/\D+/', '', (string)($item['tel'] ?? '')) ?? '';
                if ($d === $digits || substr($d, -10) === $tail) {
                    return self::find((int)$item['id']) ?? $item;
                }
            }
        }
        return null;
    }

    /**
     * Storefront gate: unknown client or status without block_online → allowed.
     *
     * @param array<string,mixed>|null $client
     */
    public static function canBookOnline(?array $client): bool
    {
        if ($client === null) {
            return true;
        }
        $statusId = (int)($client['status_id'] ?? 0);
        if ($statusId < 1) {
            return true;
        }
        if (!class_exists(ClientStatusesRepository::class, false)) {
            return true;
        }
        return !ClientStatusesRepository::blocksOnline($statusId);
    }

    public static function setStatusId(int $clientId, int $statusId): void
    {
        if ($clientId < 1 || !Database::tableExists('base_clients')) {
            throw new InvalidArgumentException('Invalid client id');
        }
        $statusId = max(0, $statusId);
        $st = Database::pdo()->prepare('UPDATE base_clients SET status_id = ? WHERE id = ?');
        $st->execute([$statusId, $clientId]);
    }

    /**
     * Strip secrets for AgentHttp / JSON twins.
     *
     * @param array<string,mixed>|null $row
     * @return array<string,mixed>|null
     */
    public static function forAgent(?array $row, bool $withTags = false): ?array
    {
        if ($row === null) {
            return null;
        }
        unset($row['password']);
        if ($withTags) {
            $id = (int)($row['id'] ?? 0);
            $row['tag_ids'] = $id > 0 ? self::tagIdsForClient($id) : [];
            $row['channels'] = $id > 0 && class_exists('ClientChannelsRepository')
                ? array_map(static fn(array $c): array => [
                    'type' => (string)$c['type'], 'value' => (string)$c['value'],
                    'label' => (string)$c['label'], 'is_primary' => (int)$c['is_primary'],
                ], ClientChannelsRepository::listFor($id))
                : [];
        }
        return $row;
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    public static function listForAgent(array $items): array
    {
        $viewPii = self::canViewPii();
        $out = [];
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            unset($row['password']);
            $out[] = self::maskPiiRow($row, $viewPii);
        }
        return $out;
    }

    /** Direct identifiers hidden from list rows for roles without PII access (mirrors views/list.php). */
    public const LIST_PII_FIELDS = [
        'tel', 'mail',
        'passport_serie', 'passport_number', 'passport_issued_by', 'passport_issued_at', 'passport_birthday',
        'address_passport', 'address_fact',
    ];

    /**
     * Same masking as the HTML list: without PII access the JSON/MCP list must not expose
     * what the list screen hides. Keys are removed (not blanked) so nothing is inferred from shape.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function maskPiiRow(array $row, bool $canViewPii): array
    {
        if ($canViewPii) {
            return $row;
        }
        foreach (self::LIST_PII_FIELDS as $f) {
            unset($row[$f]);
        }
        return $row;
    }

    /**
     * @param array<string,mixed> $post
     * @return array<string,mixed>
     */
    public static function dataFromPost(array $post): array
    {
        $name = trim((string)($post['name'] ?? ''));
        $tel = trim((string)($post['tel'] ?? ''));
        $mail = trim((string)($post['mail'] ?? ''));
        // Phone is the online login, but a contact may be reachable only via Telegram/Max/email: require any channel.
        $channels = class_exists('ClientChannelsRepository') ? ClientChannelsRepository::parse($post['channels'] ?? null) : [];
        if ($tel === '' && $mail === '' && $channels === []) {
            throw new InvalidArgumentException(t('clients.err.contact_required'));
        }
        if ($name === '') {
            $name = $tel !== '' ? $tel : ($mail !== '' ? $mail : (string)$channels[0]['value']);
        }

        $genderRaw = (string)($post['gender'] ?? '');
        $gender = null;
        if ($genderRaw === '0' || $genderRaw === '1') {
            $gender = (int)$genderRaw;
        }

        $birthday = trim((string)($post['birthday'] ?? ''));
        if ($birthday === '') {
            $birthdayDate = null;
        } else {
            $ts = strtotime($birthday);
            if ($ts === false) {
                throw new InvalidArgumentException(t('clients.err.bad_birthday'));
            }
            $birthdayDate = date('Y-m-d', $ts);
        }

        $staffRaw = trim((string)($post['staff_user_id'] ?? ''));
        $staffUserId = ($staffRaw === '' || (int)$staffRaw < 1) ? null : (int)$staffRaw;

        $nullStr = static function (string $key) use ($post): ?string {
            $v = trim((string)($post[$key] ?? ''));
            return $v === '' ? null : $v;
        };

        $data = [
            'name' => $name,
            'tel' => $tel,
            'mail' => $mail,
            'birthday' => $birthdayDate,
            'gender' => $gender,
            'enabled' => !empty($post['enabled']) ? 1 : 0,
            'status_id' => max(0, (int)($post['status_id'] ?? 0)),
            'staff_user_id' => $staffUserId,
            'surname' => $nullStr('surname'),
            'pname' => $nullStr('pname'),
            'patronymic' => $nullStr('patronymic'),
            'passport_serie' => $nullStr('passport_serie'),
            'passport_number' => $nullStr('passport_number'),
            'passport_issued_by' => $nullStr('passport_issued_by'),
            'passport_issued_at' => $nullStr('passport_issued_at'),
            'passport_birthday' => $nullStr('passport_birthday'),
            'address_passport' => $nullStr('address_passport'),
            'address_fact' => $nullStr('address_fact'),
            'subscribe' => !empty($post['subscribe']) ? 1 : 0,
            'notes' => $nullStr('notes'),
        ];
        // Only when explicitly posted. Agent/MCP partial edits must not reset unverified → verified
        // (elevation goes through ClientEmailVerification::setTrustTier / clients.verify_email).
        if (array_key_exists('trust_tier', $post)) {
            $data['trust_tier'] = self::normalizeTrustTier((string)$post['trust_tier']);
        }
        $data['name'] = self::preferFioDisplayName($data);

        // Never persist a plaintext portal password: base_clients.password stores hashes only.
        $pass = (string)($post['password'] ?? '');
        if ($pass !== '') {
            $data['password'] = self::hashClientPassword($pass);
        }

        return $data;
    }

    /**
     * Surname + first + patronymic for card title when name is still a phone placeholder.
     *
     * @param array<string,mixed> $data
     */
    public static function composeFio(array $data): string
    {
        return trim(implode(' ', array_filter([
            trim((string)($data['surname'] ?? '')),
            trim((string)($data['pname'] ?? '')),
            trim((string)($data['patronymic'] ?? '')),
        ], static fn (string $p): bool => $p !== '')));
    }

    public static function looksLikePhoneLabel(string $name): bool
    {
        $name = trim($name);
        if ($name === '') {
            return false;
        }
        $digits = preg_replace('/\D+/', '', $name);
        if ($digits === null || strlen($digits) < 10 || strlen($digits) > 15) {
            return false;
        }
        return (bool)preg_match('/^\+?[\d\s\-().]+$/u', $name);
    }

    /**
     * If FIO parts are set and name is empty / phone / equals tel — use FIO as display name.
     *
     * @param array<string,mixed> $data
     */
    public static function preferFioDisplayName(array $data): string
    {
        $fio = self::composeFio($data);
        if ($fio === '') {
            return trim((string)($data['name'] ?? ''));
        }
        $name = trim((string)($data['name'] ?? ''));
        $tel = trim((string)($data['tel'] ?? ''));
        if ($name === '' || self::looksLikePhoneLabel($name) || ($tel !== '' && $name === $tel)) {
            return $fio;
        }
        return $name;
    }

    /**
     * EventBus `clients.write.guard`: a listener may refuse a write (`blocked` + `message`), e.g. the import hub
     * while the instance runs in the pseudonymized data mode. The clients module knows nothing about why.
     *
     * @param array<string,mixed> $data
     */
    private static function guardWrite(string $op, int $id, array $data): void
    {
        $guard = EventBus::emit('clients.write.guard', ['op' => $op, 'id' => $id, 'data' => $data]);
        if (is_array($guard) && !empty($guard['blocked'])) {
            throw new RuntimeException((string)($guard['message'] ?? 'client write blocked'));
        }
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        self::guardWrite('create', 0, $data);
        $pdo = Database::pdo();
        $withTrust = self::hasTrustTierColumn();
        $trust = self::normalizeTrustTier((string)($data['trust_tier'] ?? self::TRUST_VERIFIED));
        if ($withTrust) {
            $st = $pdo->prepare(
                'INSERT INTO base_clients (
                    name, tel, mail, password, birthday, gender, enabled, trust_tier, registered_at, status_id,
                    staff_user_id, surname, pname, patronymic,
                    passport_serie, passport_number, passport_issued_by, passport_issued_at, passport_birthday,
                    address_passport, address_fact, subscribe, notes
                ) VALUES (
                    ?,?,?,?,?,?,?,?,?,?,
                    ?,?,?,?,
                    ?,?,?,?,?,
                    ?,?,?,?
                )'
            );
            $st->execute([
                $data['name'],
                $data['tel'],
                $data['mail'],
                (string)($data['password'] ?? ''),
                $data['birthday'],
                $data['gender'],
                $data['enabled'],
                $trust,
                time(),
                $data['status_id'],
                $data['staff_user_id'],
                $data['surname'],
                $data['pname'],
                $data['patronymic'],
                $data['passport_serie'],
                $data['passport_number'],
                $data['passport_issued_by'],
                $data['passport_issued_at'],
                $data['passport_birthday'],
                $data['address_passport'],
                $data['address_fact'],
                $data['subscribe'],
                $data['notes'],
            ]);
        } else {
            $st = $pdo->prepare(
                'INSERT INTO base_clients (
                    name, tel, mail, password, birthday, gender, enabled, registered_at, status_id,
                    staff_user_id, surname, pname, patronymic,
                    passport_serie, passport_number, passport_issued_by, passport_issued_at, passport_birthday,
                    address_passport, address_fact, subscribe, notes
                ) VALUES (
                    ?,?,?,?,?,?,?,?,?,
                    ?,?,?,?,
                    ?,?,?,?,?,
                    ?,?,?,?
                )'
            );
            $st->execute([
                $data['name'],
                $data['tel'],
                $data['mail'],
                (string)($data['password'] ?? ''),
                $data['birthday'],
                $data['gender'],
                $data['enabled'],
                time(),
                $data['status_id'],
                $data['staff_user_id'],
                $data['surname'],
                $data['pname'],
                $data['patronymic'],
                $data['passport_serie'],
                $data['passport_number'],
                $data['passport_issued_by'],
                $data['passport_issued_at'],
                $data['passport_birthday'],
                $data['address_passport'],
                $data['address_fact'],
                $data['subscribe'],
                $data['notes'],
            ]);
        }
        $id = (int)$pdo->lastInsertId();
        $data['trust_tier'] = $trust;
        $payload = ['id' => $id, 'data' => $data];
        if (class_exists('CrmSyncContext', false) && CrmSyncContext::isExternal()) {
            $payload = CrmSyncContext::withOrigin($payload);
        } elseif (class_exists('ClienticsSyncContext', false) && ClienticsSyncContext::isExternal()) {
            $payload = ClienticsSyncContext::withOrigin($payload);
        }
        EventBus::emit('clients.created', $payload);
        return $id;
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Invalid client id');
        }
        self::guardWrite('update', $id, $data);
        $data['name'] = self::preferFioDisplayName($data);
        $sets = [
            'name = ?', 'tel = ?', 'mail = ?', 'birthday = ?', 'gender = ?', 'enabled = ?',
            'status_id = ?', 'staff_user_id = ?',
            'surname = ?', 'pname = ?', 'patronymic = ?',
            'passport_serie = ?', 'passport_number = ?', 'passport_issued_by = ?',
            'passport_issued_at = ?', 'passport_birthday = ?',
            'address_passport = ?', 'address_fact = ?',
            'subscribe = ?', 'notes = ?',
        ];
        $params = [
            $data['name'],
            $data['tel'],
            $data['mail'],
            $data['birthday'],
            $data['gender'],
            $data['enabled'],
            $data['status_id'],
            $data['staff_user_id'],
            $data['surname'],
            $data['pname'],
            $data['patronymic'],
            $data['passport_serie'],
            $data['passport_number'],
            $data['passport_issued_by'],
            $data['passport_issued_at'],
            $data['passport_birthday'],
            $data['address_passport'],
            $data['address_fact'],
            $data['subscribe'],
            $data['notes'],
        ];
        if (self::hasTrustTierColumn() && array_key_exists('trust_tier', $data)) {
            $sets[] = 'trust_tier = ?';
            $params[] = self::normalizeTrustTier((string)$data['trust_tier']);
        }
        if (array_key_exists('password', $data)) {
            $sets[] = 'password = ?';
            $params[] = $data['password'];
        }
        $params[] = $id;
        $sql = 'UPDATE base_clients SET ' . implode(', ', $sets) . ' WHERE id = ?';
        Database::pdo()->prepare($sql)->execute($params);
        $payload = ['id' => $id, 'data' => $data];
        if (class_exists('CrmSyncContext', false) && CrmSyncContext::isExternal()) {
            $payload = CrmSyncContext::withOrigin($payload);
        } elseif (class_exists('ClienticsSyncContext', false) && ClienticsSyncContext::isExternal()) {
            $payload = ClienticsSyncContext::withOrigin($payload);
        }
        EventBus::emit('clients.updated', $payload);
    }

    /** @return list<array{id:int,name:string,login:string}> */
    public static function staffOptions(): array
    {
        if (!Database::tableExists('base_users')) {
            return [];
        }
        $st = Database::pdo()->query(
            "SELECT id, name, login, ID_STATUS FROM base_users WHERE enabled='1' ORDER BY name ASC LIMIT 500"
        );
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[] = [
                'id' => (int)$r['id'],
                'name' => (string)$r['name'],
                'login' => (string)$r['login'],
                'status_id' => (int)($r['ID_STATUS'] ?? 0),
            ];
        }
        $payload = EventBus::emit('core.staff.rows', ['items' => $out]);
        if (is_array($payload) && isset($payload['items']) && is_array($payload['items'])) {
            $out = $payload['items'];
        }
        return $out;
    }

    /**
     * @param list<int> $ids
     * @return int deleted count
     */
    public static function deleteByIds(array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === [] || !Database::tableExists('base_clients')) {
            return 0;
        }
        $pdo = Database::pdo();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        if (Database::tableExists('base_client_tag_links')) {
            $pdo->prepare("DELETE FROM base_client_tag_links WHERE client_id IN ($placeholders)")->execute($ids);
        }
        if (class_exists('ClientChannelsRepository')) {
            ClientChannelsRepository::deleteForClients($ids);
        }
        if (Database::tableExists('base_client_verifications')) {
            $pdo->prepare("DELETE FROM base_client_verifications WHERE client_id IN ($placeholders)")->execute($ids);
        }
        $st = $pdo->prepare("DELETE FROM base_clients WHERE id IN ($placeholders)");
        $st->execute($ids);
        $deleted = $st->rowCount();
        EventBus::emit('clients.deleted', ['ids' => $ids]);
        return $deleted;
    }

    /**
     * @param list<int> $ids
     * @return int updated count
     */
    public static function setEnabledByIds(array $ids, bool $enabled): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === [] || !Database::tableExists('base_clients')) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $params = array_merge([(int)$enabled], $ids);
        $st = Database::pdo()->prepare(
            "UPDATE base_clients SET enabled = ? WHERE id IN ($placeholders)"
        );
        $st->execute($params);
        return $st->rowCount();
    }

    /** @return list<int> */
    public static function tagIdsForClient(int $clientId): array
    {
        if ($clientId < 1 || !Database::tableExists('base_client_tag_links')) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT tag_id FROM base_client_tag_links WHERE client_id = ? ORDER BY tag_id ASC'
        );
        $st->execute([$clientId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $tid) {
            $out[] = (int)$tid;
        }
        return $out;
    }

    /**
     * @param list<int> $tagIds
     */
    public static function setTagIds(int $clientId, array $tagIds): void
    {
        if ($clientId < 1 || !Database::tableExists('base_client_tag_links')) {
            return;
        }
        $tagIds = array_values(array_unique(array_filter(array_map('intval', $tagIds), static function (int $id): bool {
            return $id > 0;
        })));
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM base_client_tag_links WHERE client_id = ?')->execute([$clientId]);
        if ($tagIds === []) {
            return;
        }
        $st = $pdo->prepare(
            'INSERT INTO base_client_tag_links (client_id, tag_id) VALUES (?, ?)'
        );
        foreach ($tagIds as $tid) {
            $st->execute([$clientId, $tid]);
        }
    }

    /**
     * @param list<int> $clientIds
     * @return int number of newly inserted links
     */
    public static function addTagToClients(array $clientIds, int $tagId): int
    {
        $clientIds = array_values(array_unique(array_filter(array_map('intval', $clientIds), static function (int $id): bool {
            return $id > 0;
        })));
        if ($clientIds === [] || $tagId < 1 || !Database::tableExists('base_client_tag_links')) {
            return 0;
        }
        $st = Database::pdo()->prepare(
            'INSERT IGNORE INTO base_client_tag_links (client_id, tag_id) VALUES (?, ?)'
        );
        $done = 0;
        foreach ($clientIds as $cid) {
            $st->execute([$cid, $tagId]);
            $done += $st->rowCount();
        }
        return $done;
    }

    /**
     * @param list<int> $clientIds
     * @return int deleted link count
     */
    public static function removeTagFromClients(array $clientIds, int $tagId): int
    {
        $clientIds = array_values(array_unique(array_filter(array_map('intval', $clientIds), static function (int $id): bool {
            return $id > 0;
        })));
        if ($clientIds === [] || $tagId < 1 || !Database::tableExists('base_client_tag_links')) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($clientIds), '?'));
        $params = array_merge([$tagId], $clientIds);
        $st = Database::pdo()->prepare(
            "DELETE FROM base_client_tag_links WHERE tag_id = ? AND client_id IN ($placeholders)"
        );
        $st->execute($params);
        return $st->rowCount();
    }

    /**
     * @param list<int> $clientIds
     * @return array<int,list<string>> client_id => tag names
     */
    public static function tagNamesByClientIds(array $clientIds): array
    {
        $clientIds = array_values(array_unique(array_filter(array_map('intval', $clientIds), static function (int $id): bool {
            return $id > 0;
        })));
        if (
            $clientIds === []
            || !Database::tableExists('base_client_tag_links')
            || !Database::tableExists('base_shopusers_tags')
        ) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($clientIds), '?'));
        $st = Database::pdo()->prepare(
            "SELECT l.client_id, t.NAME AS name
             FROM base_client_tag_links l
             INNER JOIN base_shopusers_tags t ON t.ID = l.tag_id
             WHERE l.client_id IN ($placeholders)
             ORDER BY t.NAME ASC"
        );
        $st->execute($clientIds);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $cid = (int)$r['client_id'];
            if (!isset($out[$cid])) {
                $out[$cid] = [];
            }
            $out[$cid][] = (string)$r['name'];
        }
        return $out;
    }
}
