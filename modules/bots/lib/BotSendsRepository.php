<?php
declare(strict_types=1);

final class BotSendsRepository
{
    public const STATUS_PENDING = 1;
    public const STATUS_SENT = 2;
    public const STATUS_ERROR = 3;
    public const STATUS_SKIPPED = 100;

    public const SOURCE_CLIENT = 1;
    public const SOURCE_STAFF = 2;

    public static function tableReady(): bool
    {
        return Database::tableExists('base_telegram_sends');
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_telegram_sends WHERE ID = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Staff acronym badge or client profile link.
     *
     * @return array{kind:string,id:int,label:string,href:string,html:string}
     */
    public static function recipientMeta(int $source, int $entityId): array
    {
        $entityId = max(0, $entityId);
        if ($source === self::SOURCE_STAFF) {
            $label = class_exists('UsersRepository', false)
                ? trim(UsersRepository::acronymsList([$entityId]))
                : '';
            if ($label === '') {
                $label = $entityId > 0 ? '#' . $entityId : '—';
            }
            $href = $entityId > 0 ? '/users/' . $entityId : '';
            $html = class_exists('UsersRepository', false)
                ? UsersRepository::badgeHtml($entityId)
                : e($label);

            return ['kind' => 'staff', 'id' => $entityId, 'label' => $label, 'href' => $href, 'html' => $html];
        }

        $label = $entityId > 0 ? '#' . $entityId : '—';
        $href = '';
        $canClient = class_exists('ModuleManager', false)
            && ModuleManager::isEnabled('clients')
            && class_exists('ClientsRepository', false)
            && class_exists('Auth', false)
            && Auth::can('clients.view');
        if ($entityId > 0 && $canClient) {
            $href = '/clients/' . $entityId;
            $row = ClientsRepository::find($entityId);
            if (is_array($row)) {
                $name = ClientsRepository::preferFioDisplayName($row);
                if ($name === '') {
                    $name = trim((string)($row['name'] ?? ''));
                }
                if ($name === '') {
                    $name = trim((string)($row['tel'] ?? ''));
                }
                if ($name !== '') {
                    $label = $name;
                }
            }
        }
        $html = $href !== ''
            ? '<a href="' . e($href) . '">' . e($label) . '</a>'
            : e($label);

        return ['kind' => 'client', 'id' => $entityId, 'label' => $label, 'href' => $href, 'html' => $html];
    }

    public static function previewText(string $text, int $max = 120): string
    {
        [$clean] = self::extractButtons($text);
        $clean = trim($clean);
        if ($clean === '') {
            return '';
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($clean, 'UTF-8') <= $max) {
                return $clean;
            }

            return mb_substr($clean, 0, $max, 'UTF-8') . '…';
        }
        if (strlen($clean) <= $max) {
            return $clean;
        }

        return substr($clean, 0, $max) . '…';
    }

    public static function audienceToSource(string $audience): int
    {
        return strtolower($audience) === 'client' ? self::SOURCE_CLIENT : self::SOURCE_STAFF;
    }

    public static function sourceToAudience(int $source): string
    {
        return $source === self::SOURCE_CLIENT ? 'client' : 'staff';
    }

    /**
     * Normalize platform for direct/chat_id sends.
     * Empty = resolve from bot_links (legacy user-targeted rows).
     */
    public static function normalizePlatform(string $platform): string
    {
        $p = strtolower(trim($platform));
        if ($p === 'tg') {
            $p = 'telegram';
        }
        if (in_array($p, ['max', 'telegram', 'both'], true)) {
            return $p;
        }
        return '';
    }

    /**
     * Registry bot code for a row: explicit `bot`, else dedicated bot of `purpose`
     * (platform → max → telegram). Empty = legacy channel by audience.
     */
    private static function resolveBotCode(string $bot, string $purpose, string $platform): string
    {
        $bot = strtolower(trim($bot));
        if ($bot !== '') {
            if (!BotRegistry::validCode($bot) && !BotRegistry::isLegacyCode($bot)) {
                throw new InvalidArgumentException('invalid bot code');
            }
            return $bot;
        }
        $purpose = trim($purpose);
        if ($purpose === '') {
            return '';
        }
        $platforms = in_array($platform, ['max', 'telegram'], true) ? [$platform] : ['max', 'telegram'];
        foreach ($platforms as $p) {
            $found = BotRegistry::forPurpose($purpose, $p);
            if ($found !== null) {
                return $found['code'];
            }
        }
        return '';
    }

    /**
     * @param array{
     *   bot?:string,purpose?:string,
     *   audience?:string,user_id?:int,client_id?:int,text:string,name?:string,
     *   dtsend?:int,deadline?:int,id_event?:int,id_data?:int,type?:int,
     *   chat_id?:string,platform?:string,dedupe_key?:string,buttons?:array|null,
     *   id_operator?:int
     * } $opts
     */
    public static function enqueue(array $opts): int
    {
        if (!self::tableReady()) {
            throw new RuntimeException(t('bots.err.table'));
        }
        $audience = strtolower((string)($opts['audience'] ?? 'staff'));
        $source = self::audienceToSource($audience);
        $userId = (int)($opts['user_id'] ?? 0);
        if ($userId < 1 && isset($opts['client_id'])) {
            $userId = (int)$opts['client_id'];
        }
        $chatId = trim((string)($opts['chat_id'] ?? ''));
        $platform = self::normalizePlatform((string)($opts['platform'] ?? ''));
        $text = (string)($opts['text'] ?? '');
        if (trim($text) === '') {
            throw new InvalidArgumentException(t('bots.err.enqueue_args'));
        }
        // Direct bus: fixed chat_id (+ platform). Otherwise need user/client entity.
        if ($chatId !== '') {
            if ($platform === '') {
                throw new InvalidArgumentException(t('bots.err.enqueue_platform'));
            }
        } elseif ($userId < 1) {
            throw new InvalidArgumentException(t('bots.err.enqueue_args'));
        }

        $dedupe = trim((string)($opts['dedupe_key'] ?? ''));
        if ($dedupe !== '' && Database::columnExists('base_telegram_sends', 'DEDUPE_KEY')) {
            $st = Database::pdo()->prepare(
                'SELECT ID FROM base_telegram_sends WHERE DEDUPE_KEY = ? AND BOT_SOURCE = ? AND STATUS = ? LIMIT 1'
            );
            $st->execute([$dedupe, $source, self::STATUS_PENDING]);
            $existing = (int)$st->fetchColumn();
            if ($existing > 0) {
                return $existing;
            }
        }

        $buttons = $opts['buttons'] ?? null;
        if (is_array($buttons) && $buttons !== []) {
            $marker = '[[INLINE_JSON]]' . json_encode($buttons, JSON_UNESCAPED_UNICODE) . '[[/INLINE_JSON]]';
            $text = rtrim($text) . "\n" . $marker;
        }

        $images = self::sanitizeImagePaths($opts['images'] ?? null);
        if ($images !== []) {
            $text = rtrim($text) . "\n[[IMAGES_JSON]]" . json_encode($images, JSON_UNESCAPED_UNICODE) . '[[/IMAGES_JSON]]';
        }

        $now = time();
        $dtsend = (int)($opts['dtsend'] ?? $now);
        if ($dtsend <= 0) {
            $dtsend = $now;
        }
        $cols = [
            'ID_USER', 'BOT_SOURCE', 'TYPE', 'NAME', 'TEXT', 'DTSEND', 'DTCREATE', 'STATUS',
            'CHAT_ID', 'ID_EVENT', 'ID_DATA', 'ID_OPERATOR',
        ];
        $vals = [
            $userId,
            $source,
            (int)($opts['type'] ?? 11),
            (string)($opts['name'] ?? ''),
            $text,
            $dtsend,
            $now,
            self::STATUS_PENDING,
            $chatId !== '' ? $chatId : null,
            (int)($opts['id_event'] ?? 0) ?: null,
            (int)($opts['id_data'] ?? 0) ?: null,
            (int)($opts['id_operator'] ?? 0),
        ];
        if (Database::columnExists('base_telegram_sends', 'PLATFORM')) {
            $cols[] = 'PLATFORM';
            $vals[] = $platform !== '' ? $platform : null;
        }
        if (Database::columnExists('base_telegram_sends', 'BOT_CODE')) {
            $botCode = self::resolveBotCode(
                (string)($opts['bot'] ?? ''),
                (string)($opts['purpose'] ?? ''),
                $platform
            );
            $cols[] = 'BOT_CODE';
            $vals[] = $botCode !== '' ? $botCode : null;
        }
        if (Database::columnExists('base_telegram_sends', 'DT_SEND_DEADLINE')) {
            $cols[] = 'DT_SEND_DEADLINE';
            $deadline = (int)($opts['deadline'] ?? 0);
            $vals[] = $deadline > 0 ? $deadline : null;
        }
        if (Database::columnExists('base_telegram_sends', 'DEDUPE_KEY')) {
            $cols[] = 'DEDUPE_KEY';
            $vals[] = $dedupe !== '' ? $dedupe : null;
        }
        $placeholders = implode(',', array_fill(0, count($cols), '?'));
        $sql = 'INSERT INTO base_telegram_sends (' . implode(',', $cols) . ') VALUES (' . $placeholders . ')';
        Database::pdo()->prepare($sql)->execute($vals);
        return (int)Database::pdo()->lastInsertId();
    }

    /**
     * @return array{items:list<array>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!self::tableReady()) {
            return ['items' => [], 'total' => 0];
        }
        $where = ['1=1'];
        $params = [];
        if (isset($opts['status']) && (int)$opts['status'] >= 0) {
            $where[] = 'STATUS = ?';
            $params[] = (int)$opts['status'];
        }
        if (!empty($opts['audience'])) {
            $where[] = 'BOT_SOURCE = ?';
            $params[] = self::audienceToSource((string)$opts['audience']);
        }
        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(NAME LIKE ? OR TEXT LIKE ? OR CAST(ID AS CHAR) = ? OR CAST(ID_USER AS CHAR) = ?)';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $q;
            $params[] = $q;
        }
        $sqlWhere = implode(' AND ', $where);
        $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_telegram_sends WHERE ' . $sqlWhere);
        $st->execute($params);
        $total = (int)$st->fetchColumn();
        $limit = (int)($opts['limit'] ?? 50);
        if ($limit < 0) {
            $limit = 0;
        } elseif ($limit > 0) {
            $limit = min(3000, max(1, $limit));
        }
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $order = trim((string)($opts['order'] ?? '')) ?: 'ID DESC';
        $sql = 'SELECT * FROM base_telegram_sends WHERE ' . $sqlWhere . ' ORDER BY ' . $order;
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $items = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return ['items' => $items, 'total' => $total];
    }

    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        return [
            'id' => 'ID',
            'status' => 'STATUS',
            'dtsend' => 'DTSEND',
            'user' => 'ID_USER',
        ];
    }

    public static function countPending(?string $audience = null): int
    {
        if (!self::tableReady()) {
            return 0;
        }
        $sql = 'SELECT COUNT(*) FROM base_telegram_sends WHERE STATUS = ? AND DTSEND <= ?';
        $params = [self::STATUS_PENDING, time()];
        if ($audience !== null && $audience !== '') {
            $sql .= ' AND BOT_SOURCE = ?';
            $params[] = self::audienceToSource($audience);
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        return (int)$st->fetchColumn();
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function claimPending(int $limit, ?string $audience = null): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $limit = min(100, max(1, $limit));
        $sql = 'SELECT * FROM base_telegram_sends WHERE STATUS = ? AND DTSEND <= ?';
        $params = [self::STATUS_PENDING, time()];
        if ($audience !== null && $audience !== '') {
            $sql .= ' AND BOT_SOURCE = ?';
            $params[] = self::audienceToSource($audience);
        }
        $sql .= ' ORDER BY DTSEND ASC, ID ASC LIMIT ' . $limit;
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function mark(int $id, int $status, string $descr = '', string $error = '', string $platformMsgId = ''): void
    {
        if ($id < 1 || !self::tableReady()) {
            return;
        }
        if ($platformMsgId !== '' && Database::columnExists('base_telegram_sends', 'PLATFORM_MSG_ID')) {
            $st = Database::pdo()->prepare(
                'UPDATE base_telegram_sends SET STATUS = ?, STATUS_DESCR = ?, ERROR = ?, PLATFORM_MSG_ID = ? WHERE ID = ?'
            );
            $st->execute([
                $status,
                $descr !== '' ? substr($descr, 0, 255) : null,
                $error !== '' ? substr($error, 0, 512) : null,
                substr($platformMsgId, 0, 128),
                $id,
            ]);
            return;
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_telegram_sends SET STATUS = ?, STATUS_DESCR = ?, ERROR = ? WHERE ID = ?'
        );
        $st->execute([
            $status,
            $descr !== '' ? substr($descr, 0, 255) : null,
            $error !== '' ? substr($error, 0, 512) : null,
            $id,
        ]);
    }

    public static function setPlatformMsgId(int $id, string $platformMsgId): void
    {
        if ($id < 1 || $platformMsgId === '' || !self::tableReady()) {
            return;
        }
        if (!Database::columnExists('base_telegram_sends', 'PLATFORM_MSG_ID')) {
            return;
        }
        $st = Database::pdo()->prepare('UPDATE base_telegram_sends SET PLATFORM_MSG_ID = ? WHERE ID = ?');
        $st->execute([substr($platformMsgId, 0, 128), $id]);
    }

    public static function withoutButtons(string $text): string
    {
        return (string)preg_replace('/\s*\[\[INLINE_JSON\]\].*\[\[\/INLINE_JSON\]\]/s', '', $text);
    }

    public static function forgetButtons(int $id): void
    {
        $text = (string)(self::find($id)['TEXT'] ?? '');
        $clean = self::withoutButtons($text);
        if ($clean !== '' && $clean !== $text) {
            Database::pdo()->prepare('UPDATE base_telegram_sends SET TEXT = ? WHERE ID = ?')->execute([$clean, $id]);
        }
    }

    public static function setChatId(int $id, string $chatId): void
    {
        if ($id < 1) {
            return;
        }
        $st = Database::pdo()->prepare('UPDATE base_telegram_sends SET CHAT_ID = ? WHERE ID = ?');
        $st->execute([$chatId, $id]);
    }

    /**
     * Strip [[INLINE_JSON]]…[[/INLINE_JSON]] marker; return [text, markup|null].
     *
     * @return array{0:string,1:?array}
     */
    public static function extractButtons(string $text): array
    {
        [$text] = self::extractImages($text);
        if (strpos($text, '[[INLINE_JSON]]') === false) {
            return [$text, null];
        }
        if (!preg_match('/\[\[INLINE_JSON\]\](.*)\[\[\/INLINE_JSON\]\]/s', $text, $m)) {
            return [$text, null];
        }
        $markup = json_decode($m[1], true);
        $clean = trim(str_replace($m[0], '', $text));
        $clean = trim(preg_replace("/\n{3,}/", "\n\n", $clean) ?? $clean);
        return [$clean, is_array($markup) ? $markup : null];
    }

    public const MAX_IMAGES = 10;

    /**
     * Image attachments live in TEXT as [[IMAGES_JSON]]["abs/path.jpg",…][[/IMAGES_JSON]] (like inline buttons).
     * Only files under var/ are accepted.
     *
     * @return list<string>
     */
    public static function sanitizeImagePaths($paths): array
    {
        if (!is_array($paths)) {
            return [];
        }
        $root = realpath(base_path('var'));
        if ($root === false) {
            return [];
        }
        $out = [];
        foreach ($paths as $p) {
            $p = trim((string)$p);
            if ($p === '') {
                continue;
            }
            $real = realpath($p);
            if ($real === false || !is_file($real) || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0) {
                continue;
            }
            $out[$real] = $real;
            if (count($out) >= self::MAX_IMAGES) {
                break;
            }
        }
        return array_values($out);
    }

    /**
     * @return array{0:string,1:list<string>} [text without marker, image paths]
     */
    public static function extractImages(string $text): array
    {
        if (strpos($text, '[[IMAGES_JSON]]') === false
            || !preg_match('/\[\[IMAGES_JSON\]\](.*?)\[\[\/IMAGES_JSON\]\]/s', $text, $m)
        ) {
            return [$text, []];
        }
        $paths = json_decode($m[1], true);
        $clean = trim(str_replace($m[0], '', $text));

        return [$clean, self::sanitizeImagePaths($paths)];
    }
}
