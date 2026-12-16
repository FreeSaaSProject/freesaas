<?php
declare(strict_types=1);

/** Inbound IMAP messages (base_mail_messages). */
final class MailMessagesRepository
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_mail_messages');
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_mail_messages WHERE ID = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * @param array{account_id?:int,employee_id?:int,employee_ids?:list<int>,seen?:int|null,q?:string,client_id?:int,company_id?:int,deal_id?:int,limit?:int,offset?:int} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!self::tableReady()) {
            return ['items' => [], 'total' => 0];
        }
        $where = ['1=1'];
        $params = [];
        if (isset($opts['account_id']) && (int)$opts['account_id'] > 0) {
            $where[] = 'ACCOUNT_ID = ?';
            $params[] = (int)$opts['account_id'];
        }
        if (isset($opts['employee_ids']) && is_array($opts['employee_ids'])) {
            $eids = [];
            foreach ($opts['employee_ids'] as $v) {
                $eids[] = max(0, (int)$v);
            }
            $eids = array_values(array_unique($eids));
            if ($eids !== []) {
                $ph = implode(',', array_fill(0, count($eids), '?'));
                $where[] = 'EMPLOYEE_ID IN (' . $ph . ')';
                foreach ($eids as $eid) {
                    $params[] = $eid;
                }
            }
        } elseif (isset($opts['employee_id']) && (int)$opts['employee_id'] >= 0) {
            $where[] = 'EMPLOYEE_ID = ?';
            $params[] = (int)$opts['employee_id'];
        }
        if (array_key_exists('seen', $opts) && $opts['seen'] !== null && $opts['seen'] !== '') {
            $where[] = 'SEEN = ?';
            $params[] = (int)$opts['seen'] ? 1 : 0;
        }
        $clientId = (int)($opts['client_id'] ?? 0);
        if ($clientId > 0) {
            $where[] = '(CLIENT_ID = ? OR CAST(JSON_UNQUOTE(JSON_EXTRACT(COALESCE(META_JSON, \'{}\'), \'$.client_id\')) AS UNSIGNED) = ?)';
            $params[] = $clientId;
            $params[] = $clientId;
        }
        $companyId = (int)($opts['company_id'] ?? 0);
        if ($companyId > 0) {
            $where[] = 'CAST(JSON_UNQUOTE(JSON_EXTRACT(COALESCE(META_JSON, \'{}\'), \'$.company_id\')) AS UNSIGNED) = ?';
            $params[] = $companyId;
        }
        $dealId = (int)($opts['deal_id'] ?? 0);
        if ($dealId > 0) {
            $where[] = 'CAST(JSON_UNQUOTE(JSON_EXTRACT(COALESCE(META_JSON, \'{}\'), \'$.deal_id\')) AS UNSIGNED) = ?';
            $params[] = $dealId;
        }
        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(FROM_ADDR LIKE ? OR SUBJECT LIKE ? OR CAST(ID AS CHAR) = ?)';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $q;
        }
        $sqlWhere = implode(' AND ', $where);
        $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_mail_messages WHERE ' . $sqlWhere);
        $st->execute($params);
        $total = (int)$st->fetchColumn();
        $limit = max(1, min(200, (int)($opts['limit'] ?? 50)));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_mail_messages WHERE ' . $sqlWhere
            . ' ORDER BY RECEIVED_AT DESC, ID DESC LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $st->execute($params);
        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }

    /**
     * Insert if (account_id, imap_uid) is new; otherwise refresh headers/body.
     *
     * @param array<string,mixed> $data
     * @return array{id:int,created:bool,repaired:bool}
     */
    public static function upsertFromImap(array $data): array
    {
        if (!self::tableReady()) {
            return ['id' => 0, 'created' => false, 'repaired' => false];
        }
        $accountId = (int)($data['account_id'] ?? 0);
        $uid = (int)($data['imap_uid'] ?? 0);
        if ($accountId < 1 || $uid < 1) {
            return ['id' => 0, 'created' => false, 'repaired' => false];
        }
        $st = Database::pdo()->prepare(
            'SELECT ID, SUBJECT, FROM_ADDR, BODY_TEXT FROM base_mail_messages WHERE ACCOUNT_ID = ? AND IMAP_UID = ? LIMIT 1'
        );
        $st->execute([$accountId, $uid]);
        $existing = $st->fetch(PDO::FETCH_ASSOC);
        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : null;
        $metaJson = $meta ? (json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null) : null;
        $fromAddr = mb_substr(trim((string)($data['from_addr'] ?? '')), 0, 255);
        $clientId = max(0, (int)($data['client_id'] ?? 0));
        if ($clientId < 1 && $fromAddr !== '' && class_exists('ClientIdentity', false)) {
            $clientId = ClientIdentity::resolveEmail($fromAddr, true);
        }
        $hasClientCol = Database::columnExists('base_mail_messages', 'CLIENT_ID');
        $fields = [
            max(0, (int)($data['employee_id'] ?? 0)),
            mb_substr(trim((string)($data['message_id'] ?? '')), 0, 255),
            $fromAddr,
            mb_substr(trim((string)($data['from_name'] ?? '')), 0, 255),
            mb_substr(trim((string)($data['to_addrs'] ?? '')), 0, 500),
            mb_substr(trim((string)($data['cc_addrs'] ?? '')), 0, 500),
            mb_substr(trim((string)($data['subject'] ?? '')), 0, 500),
            self::clipBody((string)($data['body_text'] ?? '')),
            self::clipBody((string)($data['body_html'] ?? '')),
            max(0, (int)($data['received_at'] ?? time())),
            !empty($data['seen']) ? 1 : 0,
            $metaJson,
        ];
        if (is_array($existing)) {
            $id = (int)$existing['ID'];
            $wasBroken = trim((string)($existing['SUBJECT'] ?? '')) === ''
                || trim((string)($existing['FROM_ADDR'] ?? '')) === '';
            $nowGood = $fields[6] !== '' || $fields[2] !== '';
            if ($hasClientCol) {
                Database::pdo()->prepare(
                    'UPDATE base_mail_messages SET EMPLOYEE_ID=?, MESSAGE_ID=?, FROM_ADDR=?, FROM_NAME=?, TO_ADDRS=?, CC_ADDRS=?,
                     SUBJECT=?, BODY_TEXT=?, BODY_HTML=?, RECEIVED_AT=?, SEEN=?, META_JSON=?,
                     CLIENT_ID = CASE WHEN CLIENT_ID > 0 THEN CLIENT_ID ELSE ? END WHERE ID=?'
                )->execute([...$fields, $clientId, $id]);
            } else {
                Database::pdo()->prepare(
                    'UPDATE base_mail_messages SET EMPLOYEE_ID=?, MESSAGE_ID=?, FROM_ADDR=?, FROM_NAME=?, TO_ADDRS=?, CC_ADDRS=?,
                     SUBJECT=?, BODY_TEXT=?, BODY_HTML=?, RECEIVED_AT=?, SEEN=?, META_JSON=? WHERE ID=?'
                )->execute([...$fields, $id]);
            }
            return ['id' => $id, 'created' => false, 'repaired' => $wasBroken && $nowGood];
        }

        try {
            if ($hasClientCol) {
                Database::pdo()->prepare(
                    'INSERT INTO base_mail_messages
                     (ACCOUNT_ID, EMPLOYEE_ID, CLIENT_ID, IMAP_UID, MESSAGE_ID, FROM_ADDR, FROM_NAME, TO_ADDRS, CC_ADDRS,
                      SUBJECT, BODY_TEXT, BODY_HTML, RECEIVED_AT, SEEN, META_JSON, CREATED_AT)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
                )->execute([
                    $accountId,
                    $fields[0],
                    $clientId,
                    $uid,
                    $fields[1],
                    $fields[2],
                    $fields[3],
                    $fields[4],
                    $fields[5],
                    $fields[6],
                    $fields[7],
                    $fields[8],
                    $fields[9],
                    $fields[10],
                    $fields[11],
                    time(),
                ]);
            } else {
                Database::pdo()->prepare(
                    'INSERT INTO base_mail_messages
                     (ACCOUNT_ID, EMPLOYEE_ID, IMAP_UID, MESSAGE_ID, FROM_ADDR, FROM_NAME, TO_ADDRS, CC_ADDRS,
                      SUBJECT, BODY_TEXT, BODY_HTML, RECEIVED_AT, SEEN, META_JSON, CREATED_AT)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
                )->execute([
                    $accountId,
                    $fields[0],
                    $uid,
                    $fields[1],
                    $fields[2],
                    $fields[3],
                    $fields[4],
                    $fields[5],
                    $fields[6],
                    $fields[7],
                    $fields[8],
                    $fields[9],
                    $fields[10],
                    $fields[11],
                    time(),
                ]);
            }
            return ['id' => (int)Database::pdo()->lastInsertId(), 'created' => true, 'repaired' => false];
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'Duplicate') || str_contains($e->getMessage(), 'uq_mail_msg')) {
                return ['id' => 0, 'created' => false, 'repaired' => false];
            }
            throw $e;
        }
    }

    /**
     * Backfill CLIENT_ID from FROM_ADDR via ClientIdentity (exact only).
     *
     * @return array{scanned:int,linked:int,ambiguous:int,none:int}
     */
    public static function backfillClientIds(int $limit = 500): array
    {
        $out = ['scanned' => 0, 'linked' => 0, 'ambiguous' => 0, 'none' => 0];
        if (!self::tableReady() || !Database::columnExists('base_mail_messages', 'CLIENT_ID')
            || !class_exists('ClientIdentity', false)) {
            return $out;
        }
        $limit = max(1, min(5000, $limit));
        $st = Database::pdo()->query(
            'SELECT ID, FROM_ADDR FROM base_mail_messages
             WHERE CLIENT_ID = 0 AND FROM_ADDR <> \'\'
             ORDER BY ID DESC LIMIT ' . $limit
        );
        $upd = Database::pdo()->prepare('UPDATE base_mail_messages SET CLIENT_ID = ? WHERE ID = ? AND CLIENT_ID = 0');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out['scanned']++;
            $r = ClientIdentity::resolve(['email' => (string)$row['FROM_ADDR'], 'write_channel' => true]);
            if ($r['status'] === 'exact' && (int)$r['client_id'] > 0) {
                $upd->execute([(int)$r['client_id'], (int)$row['ID']]);
                $out['linked']++;
            } elseif ($r['status'] === 'ambiguous') {
                $out['ambiguous']++;
            } else {
                $out['none']++;
            }
        }
        return $out;
    }

    /**
     * Insert if (account_id, imap_uid) is new. @param array<string,mixed> $data @return int id (0 if duplicate)
     */
    public static function insertNew(array $data): int
    {
        $r = self::upsertFromImap($data);
        return !empty($r['created']) ? (int)$r['id'] : 0;
    }

    public static function markSeen(int $id, bool $seen = true): bool
    {
        if ($id < 1 || !self::tableReady()) {
            return false;
        }
        $st = Database::pdo()->prepare('UPDATE base_mail_messages SET SEEN = ? WHERE ID = ?');
        $st->execute([$seen ? 1 : 0, $id]);
        return $st->rowCount() > 0;
    }

    /**
     * @param list<int> $ids
     * @param list<int>|null $employeeIds null = no owner filter (manager)
     * @return int rows updated
     */
    public static function markSeenByIds(array $ids, bool $seen = true, ?array $employeeIds = null): int
    {
        $ids = self::normalizeIds($ids);
        if ($ids === [] || !self::tableReady()) {
            return 0;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $params = array_merge([$seen ? 1 : 0], $ids);
        $sql = 'UPDATE base_mail_messages SET SEEN = ? WHERE ID IN (' . $ph . ')';
        if ($employeeIds !== null) {
            $eids = array_values(array_unique(array_map('intval', $employeeIds)));
            if ($eids === []) {
                return 0;
            }
            $sql .= ' AND EMPLOYEE_ID IN (' . implode(',', array_fill(0, count($eids), '?')) . ')';
            foreach ($eids as $eid) {
                $params[] = max(0, $eid);
            }
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        return $st->rowCount();
    }

    /**
     * Hard-delete local IMAP copies (does not touch the remote mailbox).
     *
     * @param list<int> $ids
     * @param list<int>|null $employeeIds null = no owner filter (manager)
     * @return int rows deleted
     */
    public static function deleteByIds(array $ids, ?array $employeeIds = null): int
    {
        $ids = self::normalizeIds($ids);
        if ($ids === [] || !self::tableReady()) {
            return 0;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $params = $ids;
        $sql = 'DELETE FROM base_mail_messages WHERE ID IN (' . $ph . ')';
        if ($employeeIds !== null) {
            $eids = array_values(array_unique(array_map('intval', $employeeIds)));
            if ($eids === []) {
                return 0;
            }
            $sql .= ' AND EMPLOYEE_ID IN (' . implode(',', array_fill(0, count($eids), '?')) . ')';
            foreach ($eids as $eid) {
                $params[] = max(0, $eid);
            }
        }
        $st = Database::pdo()->prepare($sql);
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

    /**
     * Previous / next message in the same mailbox (by received time).
     *
     * @return array{prev:?array<string,mixed>,next:?array<string,mixed>}
     */
    public static function neighbors(int $accountId, int $id, int $receivedAt): array
    {
        $empty = ['prev' => null, 'next' => null];
        if ($accountId < 1 || $id < 1 || !self::tableReady()) {
            return $empty;
        }
        $pdo = Database::pdo();
        // prev = older; next = newer (same mailbox).
        $prev = $pdo->prepare(
            'SELECT ID, SUBJECT, FROM_ADDR, FROM_NAME, RECEIVED_AT, SEEN
             FROM base_mail_messages
             WHERE ACCOUNT_ID = ?
               AND (RECEIVED_AT < ? OR (RECEIVED_AT = ? AND ID < ?))
             ORDER BY RECEIVED_AT DESC, ID DESC LIMIT 1'
        );
        $prev->execute([$accountId, $receivedAt, $receivedAt, $id]);
        $prevRow = $prev->fetch(PDO::FETCH_ASSOC);
        $next = $pdo->prepare(
            'SELECT ID, SUBJECT, FROM_ADDR, FROM_NAME, RECEIVED_AT, SEEN
             FROM base_mail_messages
             WHERE ACCOUNT_ID = ?
               AND (RECEIVED_AT > ? OR (RECEIVED_AT = ? AND ID > ?))
             ORDER BY RECEIVED_AT ASC, ID ASC LIMIT 1'
        );
        $next->execute([$accountId, $receivedAt, $receivedAt, $id]);
        $nextRow = $next->fetch(PDO::FETCH_ASSOC);
        return [
            'prev' => is_array($prevRow) ? $prevRow : null,
            'next' => is_array($nextRow) ? $nextRow : null,
        ];
    }

    /**
     * Same-mailbox conversation by normalized subject (Re:/Fwd: stripped).
     *
     * @return list<array<string,mixed>>
     */
    public static function threadBySubject(int $accountId, string $subject, int $limit = 40): array
    {
        if ($accountId < 1 || !self::tableReady()) {
            return [];
        }
        $norm = MailUi::normalizeSubject($subject);
        if ($norm === '') {
            return [];
        }
        $limit = max(1, min(80, $limit));
        $st = Database::pdo()->prepare(
            'SELECT ID, SUBJECT, FROM_ADDR, FROM_NAME, RECEIVED_AT, SEEN
             FROM base_mail_messages
             WHERE ACCOUNT_ID = ?
             ORDER BY RECEIVED_AT ASC, ID ASC
             LIMIT 400'
        );
        $st->execute([$accountId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            if (MailUi::normalizeSubject((string)($row['SUBJECT'] ?? '')) !== $norm) {
                continue;
            }
            $out[] = $row;
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    public static function publicRow(array $row, bool $withBody = true): array
    {
        $out = [
            'id' => (int)$row['ID'],
            'account_id' => (int)$row['ACCOUNT_ID'],
            'employee_id' => (int)$row['EMPLOYEE_ID'],
            'client_id' => (int)($row['CLIENT_ID'] ?? 0),
            'imap_uid' => (int)$row['IMAP_UID'],
            'message_id' => (string)$row['MESSAGE_ID'],
            'from' => (string)$row['FROM_ADDR'],
            'from_name' => (string)$row['FROM_NAME'],
            'to' => (string)$row['TO_ADDRS'],
            'cc' => (string)$row['CC_ADDRS'],
            'subject' => (string)$row['SUBJECT'],
            'received_at' => (int)$row['RECEIVED_AT'],
            'seen' => (int)$row['SEEN'] === 1,
        ];
        if ($withBody) {
            $text = (string)($row['BODY_TEXT'] ?? '');
            $html = (string)($row['BODY_HTML'] ?? '');
            $meta = [];
            if (!empty($row['META_JSON'])) {
                $decoded = json_decode((string)$row['META_JSON'], true);
                $meta = is_array($decoded) ? $decoded : [];
            }
            if (class_exists('ImapClient', false)) {
                $ctype = (string)($meta['content_type'] ?? '');
                $fixed = ImapClient::repairStoredBodies($text, $html, $ctype);
                if (!empty($fixed['changed'])) {
                    $text = $fixed['text'];
                    $html = $fixed['html'];
                    // Persist once so dialogs/list/search see plain text too.
                    try {
                        Database::pdo()->prepare(
                            'UPDATE base_mail_messages SET BODY_TEXT = ?, BODY_HTML = ? WHERE ID = ?'
                        )->execute([self::clipBody($text), self::clipBody($html), (int)$row['ID']]);
                    } catch (Throwable $e) {
                        // read path must not fail if persist is denied
                    }
                }
            }
            $out['text'] = $text;
            $out['html'] = $html;
        }
        return $out + EntityLinks::openFields('mail', 'message', (int)$row['ID']);
    }

    private static function clipBody(string $s): ?string
    {
        $s = trim($s);
        if ($s === '') {
            return null;
        }
        // Cap stored body to keep the journal/wake payload sane (~200 KB).
        if (strlen($s) > 200000) {
            $s = substr($s, 0, 200000) . "\n…";
        }
        return $s;
    }
}
