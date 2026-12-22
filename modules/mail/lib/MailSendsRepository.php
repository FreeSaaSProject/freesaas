<?php
declare(strict_types=1);

/** Outbound email queue (base_mail_sends). */
final class MailSendsRepository
{
    public const STATUS_PENDING = 1;
    public const STATUS_SENT = 2;
    public const STATUS_ERROR = 3;
    /** SMTP accepted, then DSN/bounce reported permanent or soft failure. */
    public const STATUS_BOUNCED = 4;
    public const STATUS_SKIPPED = 100;

    /** Seconds a claimed row is hidden from other workers (crash → retried afterwards). */
    public const CLAIM_LEASE = 600;

    public static function tableReady(): bool
    {
        return Database::tableExists('base_mail_sends');
    }

    /**
     * @param array{
     *   to:string,to_name?:string,subject:string,text?:string,html?:string,
     *   from?:string,reply_to?:string,dedupe_key?:string,client_id?:int,account_id?:int,
     *   id_operator?:int,dtsend?:int,meta?:array<string,mixed>|null
     * } $opts
     */
    public static function enqueue(array $opts): int
    {
        if (!self::tableReady()) {
            throw new RuntimeException(t('mail.err.table'));
        }
        $to = SmtpClient::cleanAddr((string)($opts['to'] ?? ''));
        if ($to === '') {
            throw new InvalidArgumentException(t('mail.err.recipient'));
        }
        $force = !empty($opts['force_invalid']);
        if (!$force && class_exists(MailInvalid::class, false) && MailInvalid::isBlocked($to)) {
            throw new RuntimeException(t('mail.err.addr_invalid'));
        }
        $subject = trim(preg_replace('/\s*[\r\n]+\s*/', ' ', (string)($opts['subject'] ?? '')) ?? '');
        $text = (string)($opts['text'] ?? '');
        $html = (string)($opts['html'] ?? '');
        if ($subject === '' || (trim($text) === '' && trim($html) === '')) {
            throw new InvalidArgumentException(t('mail.err.enqueue_args'));
        }
        $from = trim((string)($opts['from'] ?? ''));
        if ($from !== '' && SmtpClient::cleanAddr($from) === '') {
            throw new InvalidArgumentException(t('mail.err.email', ['field' => 'from']));
        }
        $replyTo = trim((string)($opts['reply_to'] ?? ''));
        if ($replyTo !== '' && SmtpClient::cleanAddr($replyTo) === '') {
            throw new InvalidArgumentException(t('mail.err.email', ['field' => 'reply_to']));
        }

        $dedupe = substr(trim((string)($opts['dedupe_key'] ?? '')), 0, 64);
        if ($dedupe !== '') {
            $st = Database::pdo()->prepare(
                'SELECT ID FROM base_mail_sends WHERE DEDUPE_KEY = ? AND TO_ADDR = ? AND STATUS = ? LIMIT 1'
            );
            $st->execute([$dedupe, $to, self::STATUS_PENDING]);
            $existing = (int)$st->fetchColumn();
            if ($existing > 0) {
                return $existing;
            }
        }

        $meta = $opts['meta'] ?? null;
        if (!is_array($meta)) {
            $meta = [];
        }
        $accountId = max(0, (int)($opts['account_id'] ?? ($meta['account_id'] ?? 0)));
        if ($accountId < 1) {
            $def = MailAccountsRepository::findDefaultOutbound();
            if ($def !== null) {
                $accountId = (int)$def['ID'];
            }
        }
        if ($accountId > 0) {
            $meta['account_id'] = $accountId;
        }
        if ($from === '' && $accountId > 0) {
            $accRow = MailAccountsRepository::find($accountId);
            if ($accRow !== null) {
                $transport = MailAccountsRepository::resolveSmtp($accRow);
                $from = (string)$transport['from_default'];
                if ($replyTo === '') {
                    $replyTo = (string)$transport['reply_to_default'];
                }
            }
        }
        $metaJson = null;
        if ($meta !== []) {
            $enc = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $metaJson = $enc === false ? null : $enc;
        }

        $now = time();
        $dtsend = (int)($opts['dtsend'] ?? $now);
        if ($dtsend <= 0) {
            $dtsend = $now;
        }
        $toName = trim(preg_replace('/\s*[\r\n]+\s*/', ' ', (string)($opts['to_name'] ?? '')) ?? '');

        $hasAccountCol = Database::columnExists('base_mail_sends', 'ACCOUNT_ID');
        if ($hasAccountCol) {
            $st = Database::pdo()->prepare(
                'INSERT INTO base_mail_sends
                    (DTCREATE, DTSEND, STATUS, TO_ADDR, TO_NAME, SUBJECT, BODY_TEXT, BODY_HTML, FROM_ADDR, REPLY_TO,
                     DEDUPE_KEY, ID_OPERATOR, CLIENT_ID, ACCOUNT_ID, META_JSON)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $now,
                $dtsend,
                self::STATUS_PENDING,
                $to,
                $toName !== '' ? substr($toName, 0, 255) : null,
                substr($subject, 0, 500),
                $text !== '' ? $text : null,
                $html !== '' ? $html : null,
                $from !== '' ? $from : null,
                $replyTo !== '' ? $replyTo : null,
                $dedupe !== '' ? $dedupe : null,
                (int)($opts['id_operator'] ?? 0),
                (int)($opts['client_id'] ?? 0),
                $accountId,
                $metaJson,
            ]);
        } else {
            $st = Database::pdo()->prepare(
                'INSERT INTO base_mail_sends
                    (DTCREATE, DTSEND, STATUS, TO_ADDR, TO_NAME, SUBJECT, BODY_TEXT, BODY_HTML, FROM_ADDR, REPLY_TO,
                     DEDUPE_KEY, ID_OPERATOR, CLIENT_ID, META_JSON)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $now,
                $dtsend,
                self::STATUS_PENDING,
                $to,
                $toName !== '' ? substr($toName, 0, 255) : null,
                substr($subject, 0, 500),
                $text !== '' ? $text : null,
                $html !== '' ? $html : null,
                $from !== '' ? $from : null,
                $replyTo !== '' ? $replyTo : null,
                $dedupe !== '' ? $dedupe : null,
                (int)($opts['id_operator'] ?? 0),
                (int)($opts['client_id'] ?? 0),
                $metaJson,
            ]);
        }
        return (int)Database::pdo()->lastInsertId();
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_mail_sends WHERE ID = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * @param array{status?:int,q?:string,limit?:int,offset?:int,order?:string} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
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
        if ((int)($opts['operator_id'] ?? 0) > 0) {
            $where[] = 'ID_OPERATOR = ?';
            $params[] = (int)$opts['operator_id'];
        }
        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(TO_ADDR LIKE ? OR SUBJECT LIKE ? OR CAST(ID AS CHAR) = ? OR CAST(CLIENT_ID AS CHAR) = ?)';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $q;
            $params[] = $q;
        }
        $sqlWhere = implode(' AND ', $where);
        $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_mail_sends WHERE ' . $sqlWhere);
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
        // Bodies are not needed for the list (can be large).
        $sql = 'SELECT ID, DTCREATE, DTSEND, STATUS, TO_ADDR, TO_NAME, SUBJECT, FROM_ADDR, REPLY_TO, ERROR,
                       STATUS_DESCR, DEDUPE_KEY, ID_OPERATOR, CLIENT_ID
                FROM base_mail_sends WHERE ' . $sqlWhere . ' ORDER BY ' . $order;
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }

    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        return [
            'id' => 'ID',
            'status' => 'STATUS',
            'dtsend' => 'DTSEND',
            'to' => 'TO_ADDR',
        ];
    }

    public static function countPending(): int
    {
        if (!self::tableReady()) {
            return 0;
        }
        $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_mail_sends WHERE STATUS = ? AND DTSEND <= ?');
        $st->execute([self::STATUS_PENDING, time()]);
        return (int)$st->fetchColumn();
    }

    /**
     * Claim due pending rows (lease via DTSEND bump so parallel drains never double-send).
     *
     * @return list<array<string,mixed>>
     */
    public static function claimPending(int $limit): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $limit = min(100, max(1, $limit));
        $st = Database::pdo()->prepare(
            'SELECT ID, DTSEND FROM base_mail_sends WHERE STATUS = ? AND DTSEND <= ? ORDER BY DTSEND ASC, ID ASC LIMIT ' . $limit
        );
        $st->execute([self::STATUS_PENDING, time()]);
        $cand = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach ($cand as $c) {
            $row = self::claimRow((int)$c['ID'], (int)$c['DTSEND']);
            if ($row !== null) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** Claim one pending row by id (immediate send), or null when not pending / already claimed. */
    public static function claimById(int $id): ?array
    {
        $row = self::find($id);
        if ($row === null || (int)$row['STATUS'] !== self::STATUS_PENDING) {
            return null;
        }
        return self::claimRow($id, (int)$row['DTSEND']);
    }

    /** @return array<string,mixed>|null */
    private static function claimRow(int $id, int $dtsend): ?array
    {
        $up = Database::pdo()->prepare(
            'UPDATE base_mail_sends SET DTSEND = ? WHERE ID = ? AND STATUS = ? AND DTSEND = ?'
        );
        $up->execute([time() + self::CLAIM_LEASE, $id, self::STATUS_PENDING, $dtsend]);
        if ($up->rowCount() < 1) {
            return null;
        }
        return self::find($id);
    }

    public static function mark(int $id, int $status, string $descr = '', string $error = '', string $messageId = ''): void
    {
        if ($id < 1 || !self::tableReady()) {
            return;
        }
        $hasMid = Database::columnExists('base_mail_sends', 'MESSAGE_ID');
        if ($hasMid && $messageId !== '') {
            $st = Database::pdo()->prepare(
                'UPDATE base_mail_sends SET STATUS = ?, DTSEND = ?, STATUS_DESCR = ?, ERROR = ?, MESSAGE_ID = ? WHERE ID = ?'
            );
            $st->execute([
                $status,
                time(),
                $descr !== '' ? substr($descr, 0, 255) : null,
                $error !== '' ? substr($error, 0, 512) : null,
                substr(trim($messageId, " \t<>"), 0, 255),
                $id,
            ]);
            return;
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_mail_sends SET STATUS = ?, DTSEND = ?, STATUS_DESCR = ?, ERROR = ? WHERE ID = ?'
        );
        $st->execute([
            $status,
            time(),
            $descr !== '' ? substr($descr, 0, 255) : null,
            $error !== '' ? substr($error, 0, 512) : null,
            $id,
        ]);
    }

    /** Mark a previously sent row as bounced (DSN). Idempotent for already-bounced. */
    public static function markBounced(int $id, string $reason, string $originalMessageId = '', bool $permanent = true): void
    {
        if ($id < 1 || !self::tableReady()) {
            return;
        }
        $row = self::find($id);
        if ($row === null) {
            return;
        }
        $status = (int)($row['STATUS'] ?? 0);
        if ($status === self::STATUS_BOUNCED) {
            return;
        }
        $descr = ($permanent ? 'bounce_permanent' : 'bounce_transient') . ': ' . mb_substr($reason, 0, 200);
        $sets = ['STATUS = ?', 'STATUS_DESCR = ?', 'ERROR = ?'];
        $params = [self::STATUS_BOUNCED, substr($descr, 0, 255), substr($reason, 0, 512)];
        if ($originalMessageId !== '' && Database::columnExists('base_mail_sends', 'MESSAGE_ID')
            && trim((string)($row['MESSAGE_ID'] ?? '')) === ''
        ) {
            $sets[] = 'MESSAGE_ID = ?';
            $params[] = substr(trim($originalMessageId, " \t<>"), 0, 255);
        }
        // Merge bounce flag into META_JSON.
        $meta = [];
        $raw = trim((string)($row['META_JSON'] ?? ''));
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            $meta = is_array($decoded) ? $decoded : [];
        }
        $meta['bounce'] = [
            'at' => time(),
            'permanent' => $permanent,
            'reason' => mb_substr($reason, 0, 255),
        ];
        $sets[] = 'META_JSON = ?';
        $params[] = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null;
        $params[] = $id;
        Database::pdo()->prepare(
            'UPDATE base_mail_sends SET ' . implode(', ', $sets) . ' WHERE ID = ? AND STATUS <> ?'
        )->execute(array_merge($params, [self::STATUS_BOUNCED]));
    }

    /** Find by stored Message-ID (without angle brackets). */
    public static function findByMessageId(string $messageId): ?array
    {
        $mid = trim($messageId, " \t<>");
        if ($mid === '' || !self::tableReady() || !Database::columnExists('base_mail_sends', 'MESSAGE_ID')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_mail_sends WHERE MESSAGE_ID = ? OR MESSAGE_ID = ? ORDER BY ID DESC LIMIT 1'
        );
        $st->execute([$mid, '<' . $mid . '>']);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * @param list<int> $ids
     * @return int rows deleted
     */
    public static function deleteByIds(array $ids): int
    {
        $ids = self::normalizeIds($ids);
        if ($ids === [] || !self::tableReady()) {
            return 0;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare('DELETE FROM base_mail_sends WHERE ID IN (' . $ph . ')');
        $st->execute($ids);
        return $st->rowCount();
    }

    /**
     * Re-queue failed sends (STATUS_ERROR → STATUS_PENDING).
     *
     * @param list<int> $ids
     * @return int rows updated
     */
    public static function requeueErrorsByIds(array $ids): int
    {
        $ids = self::normalizeIds($ids);
        if ($ids === [] || !self::tableReady()) {
            return 0;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $params = array_merge([self::STATUS_PENDING, time()], $ids, [self::STATUS_ERROR]);
        $st = Database::pdo()->prepare(
            'UPDATE base_mail_sends SET STATUS = ?, DTSEND = ?, STATUS_DESCR = NULL, ERROR = NULL
             WHERE ID IN (' . $ph . ') AND STATUS = ?'
        );
        $st->execute($params);
        return $st->rowCount();
    }

    /** @param list<mixed> $ids @return list<int> */
    private static function normalizeIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $n = (int)$id;
            if ($n > 0) {
                $out[$n] = $n;
            }
        }
        return array_values($out);
    }
}
