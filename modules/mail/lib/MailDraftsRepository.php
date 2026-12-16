<?php
declare(strict_types=1);

/** Outbound email drafts (base_mail_drafts) — many drafts, send only after approval. */
final class MailDraftsRepository
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_PENDING = 'pending_approval';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_SENT = 'sent';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_DISCARDED = 'discarded';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_SENT,
        self::STATUS_REJECTED,
        self::STATUS_DISCARDED,
    ];

    public static function tableReady(): bool
    {
        return Database::tableExists('base_mail_drafts');
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_mail_drafts WHERE ID = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * @param array{employee_id?:int,employee_ids?:list<int>,user_id?:int,staff_or?:bool,status?:string,q?:string,client_id?:int,company_id?:int,deal_id?:int,limit?:int,offset?:int} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!self::tableReady()) {
            return ['items' => [], 'total' => 0];
        }
        $where = ['1=1'];
        $params = [];
        // staff_or: (USER_ID = me) OR (EMPLOYEE_ID IN own AI ids > 0) — personal + AI drafts, not other staff eid=0.
        if (!empty($opts['staff_or']) && (int)($opts['user_id'] ?? 0) > 0) {
            $uid = (int)$opts['user_id'];
            $aiIds = [];
            if (isset($opts['employee_ids']) && is_array($opts['employee_ids'])) {
                foreach ($opts['employee_ids'] as $v) {
                    $eid = (int)$v;
                    if ($eid > 0) {
                        $aiIds[] = $eid;
                    }
                }
            }
            $aiIds = array_values(array_unique($aiIds));
            if ($aiIds !== []) {
                $ph = implode(',', array_fill(0, count($aiIds), '?'));
                $where[] = '(USER_ID = ? OR EMPLOYEE_ID IN (' . $ph . '))';
                $params[] = $uid;
                foreach ($aiIds as $eid) {
                    $params[] = $eid;
                }
            } else {
                $where[] = 'USER_ID = ?';
                $params[] = $uid;
            }
        } else {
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
            } elseif (isset($opts['employee_id']) && (int)$opts['employee_id'] > 0) {
                $where[] = 'EMPLOYEE_ID = ?';
                $params[] = (int)$opts['employee_id'];
            }
            if (isset($opts['user_id']) && (int)$opts['user_id'] > 0) {
                $where[] = 'USER_ID = ?';
                $params[] = (int)$opts['user_id'];
            }
        }
        $status = trim((string)($opts['status'] ?? ''));
        if ($status !== '' && in_array($status, self::STATUSES, true)) {
            $where[] = 'STATUS = ?';
            $params[] = $status;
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
            $where[] = '(TO_ADDR LIKE ? OR SUBJECT LIKE ? OR CAST(ID AS CHAR) = ?)';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $q;
        }
        $sqlWhere = implode(' AND ', $where);
        $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_mail_drafts WHERE ' . $sqlWhere);
        $st->execute($params);
        $total = (int)$st->fetchColumn();
        $limit = max(1, min(200, (int)($opts['limit'] ?? 50)));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_mail_drafts WHERE ' . $sqlWhere
            . ' ORDER BY UPDATED_AT DESC, ID DESC LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $st->execute($params);
        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function create(array $data): int
    {
        if (!self::tableReady()) {
            throw new RuntimeException(t('mail.err.table_drafts'));
        }
        $toRaw = trim((string)($data['to'] ?? $data['to_addr'] ?? ''));
        $to = $toRaw !== '' ? SmtpClient::cleanAddr($toRaw) : '';
        $crmPreview = class_exists(MailCrmBridge::class, false)
            ? MailCrmBridge::crmContextFromInput($data)
            : [];
        $projectId = max(0, (int)($data['project_id'] ?? ((is_array($data['meta'] ?? null) ? ($data['meta']['project_id'] ?? 0) : 0))));
        $allowEmptyTo = $projectId > 0
            || (int)($crmPreview['company_id'] ?? 0) > 0
            || (int)($crmPreview['deal_id'] ?? 0) > 0
            || (int)($crmPreview['client_id'] ?? 0) > 0
            || !empty($data['allow_empty_to']);
        if ($to === '' && !$allowEmptyTo) {
            throw new InvalidArgumentException(t('mail.err.recipient'));
        }
        $subject = self::oneLine((string)($data['subject'] ?? ''), 500);
        $text = (string)($data['text'] ?? $data['body_text'] ?? '');
        $html = (string)($data['html'] ?? $data['body_html'] ?? '');
        if ($subject === '' || (trim($text) === '' && trim($html) === '')) {
            throw new InvalidArgumentException(t('mail.err.enqueue_args'));
        }
        $employeeId = max(0, (int)($data['employee_id'] ?? 0));
        $idem = substr(trim((string)($data['idempotency_key'] ?? '')), 0, 96);
        if ($idem !== '' && $employeeId > 0) {
            $st = Database::pdo()->prepare(
                'SELECT ID FROM base_mail_drafts WHERE EMPLOYEE_ID = ? AND IDEMPOTENCY_KEY = ? LIMIT 1'
            );
            $st->execute([$employeeId, $idem]);
            $existing = (int)$st->fetchColumn();
            if ($existing > 0) {
                return $existing;
            }
        }
        $now = time();
        $crm = class_exists(MailCrmBridge::class, false)
            ? MailCrmBridge::crmContextFromInput($data)
            : [
                'company_id' => max(0, (int)($data['company_id'] ?? 0)),
                'deal_id' => max(0, (int)($data['deal_id'] ?? 0)),
                'client_id' => max(0, (int)($data['client_id'] ?? 0)),
                'touch_kind' => 'initiative',
            ];
        $clientId = $crm['client_id'] > 0 ? $crm['client_id'] : max(0, (int)($data['client_id'] ?? 0));
        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
        if (class_exists(MailCrmBridge::class, false)) {
            $meta = MailCrmBridge::mergeIntoMeta($meta, $crm);
        } else {
            foreach (['company_id', 'deal_id', 'client_id', 'touch_kind'] as $k) {
                if (!empty($crm[$k])) {
                    $meta[$k] = $crm[$k];
                }
            }
        }
        $metaJson = $meta !== []
            ? (json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null)
            : null;
        Database::pdo()->prepare(
            'INSERT INTO base_mail_drafts
             (ACCOUNT_ID, EMPLOYEE_ID, USER_ID, TO_ADDR, TO_NAME, CC_ADDR, BCC_ADDR, SUBJECT, BODY_TEXT, BODY_HTML,
              STATUS, CLIENT_ID, IDEMPOTENCY_KEY, META_JSON, CREATED_AT, UPDATED_AT)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            max(0, (int)($data['account_id'] ?? 0)),
            $employeeId,
            max(0, (int)($data['user_id'] ?? 0)),
            $to,
            self::oneLine((string)($data['to_name'] ?? ''), 255),
            self::oneLine((string)($data['cc'] ?? $data['cc_addr'] ?? ''), 500),
            self::oneLine((string)($data['bcc'] ?? $data['bcc_addr'] ?? ''), 500),
            $subject,
            $text !== '' ? $text : null,
            $html !== '' ? $html : null,
            self::STATUS_DRAFT,
            $clientId,
            $idem !== '' ? $idem : null,
            $metaJson,
            $now,
            $now,
        ]);
        return (int)Database::pdo()->lastInsertId();
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function update(int $id, array $data): void
    {
        $row = self::find($id);
        if ($row === null) {
            throw new InvalidArgumentException(t('mail.err.draft_not_found'));
        }
        if ((string)$row['STATUS'] !== self::STATUS_DRAFT) {
            throw new RuntimeException(t('mail.err.draft_locked'));
        }
        $sets = [];
        $params = [];
        $map = [
            'account_id' => ['ACCOUNT_ID', 'int'],
            'to' => ['TO_ADDR', 'email'],
            'to_addr' => ['TO_ADDR', 'email'],
            'to_name' => ['TO_NAME', 'line255'],
            'cc' => ['CC_ADDR', 'line500'],
            'cc_addr' => ['CC_ADDR', 'line500'],
            'bcc' => ['BCC_ADDR', 'line500'],
            'bcc_addr' => ['BCC_ADDR', 'line500'],
            'subject' => ['SUBJECT', 'line500'],
            'text' => ['BODY_TEXT', 'text'],
            'body_text' => ['BODY_TEXT', 'text'],
            'html' => ['BODY_HTML', 'text'],
            'body_html' => ['BODY_HTML', 'text'],
            'client_id' => ['CLIENT_ID', 'int'],
        ];
        foreach ($map as $key => [$col, $kind]) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            if ($kind === 'email') {
                $v = SmtpClient::cleanAddr((string)$data[$key]);
                if ($v === '') {
                    throw new InvalidArgumentException(t('mail.err.recipient'));
                }
                $sets[] = "$col = ?";
                $params[] = $v;
            } elseif ($kind === 'int') {
                $sets[] = "$col = ?";
                $params[] = max(0, (int)$data[$key]);
            } elseif ($kind === 'line255') {
                $sets[] = "$col = ?";
                $params[] = self::oneLine((string)$data[$key], 255);
            } elseif ($kind === 'line500') {
                $sets[] = "$col = ?";
                $params[] = self::oneLine((string)$data[$key], 500);
            } else {
                $sets[] = "$col = ?";
                $params[] = (string)$data[$key];
            }
        }
        $crmPatch = [];
        foreach (['company_id', 'deal_id', 'touch_kind'] as $ck) {
            if (array_key_exists($ck, $data)) {
                $crmPatch[$ck] = $data[$ck];
            }
        }
        if (array_key_exists('client_id', $data)) {
            $crmPatch['client_id'] = $data['client_id'];
        }
        $wantMeta = isset($data['meta']) && is_array($data['meta']);
        if ($wantMeta || $crmPatch !== []) {
            $prev = [];
            if (trim((string)($row['META_JSON'] ?? '')) !== '') {
                $decoded = json_decode((string)$row['META_JSON'], true);
                $prev = is_array($decoded) ? $decoded : [];
            }
            $meta = $wantMeta ? array_merge($prev, $data['meta']) : $prev;
            if (class_exists(MailCrmBridge::class, false)) {
                $crm = MailCrmBridge::crmContextFromInput($crmPatch + $meta);
                $meta = MailCrmBridge::mergeIntoMeta($meta, $crm);
            }
            $sets[] = 'META_JSON = ?';
            $params[] = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null;
        }
        if ($sets === []) {
            return;
        }
        $sets[] = 'UPDATED_AT = ?';
        $params[] = time();
        $params[] = $id;
        Database::pdo()->prepare('UPDATE base_mail_drafts SET ' . implode(', ', $sets) . ' WHERE ID = ? AND STATUS = ?')
            ->execute(array_merge($params, [self::STATUS_DRAFT]));
    }

    public static function setStatus(int $id, string $status, array $extra = []): void
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException(t('mail.err.draft_status'));
        }
        $sets = ['STATUS = ?', 'UPDATED_AT = ?'];
        $params = [$status, time()];
        if (isset($extra['approval_id'])) {
            $sets[] = 'APPROVAL_ID = ?';
            $params[] = max(0, (int)$extra['approval_id']);
        }
        if (isset($extra['send_id'])) {
            $sets[] = 'SEND_ID = ?';
            $params[] = max(0, (int)$extra['send_id']);
        }
        if (isset($extra['meta']) && is_array($extra['meta'])) {
            $row = self::find($id);
            $prev = [];
            if ($row !== null && trim((string)($row['META_JSON'] ?? '')) !== '') {
                $decoded = json_decode((string)$row['META_JSON'], true);
                $prev = is_array($decoded) ? $decoded : [];
            }
            $sets[] = 'META_JSON = ?';
            $params[] = json_encode(array_merge($prev, $extra['meta']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null;
        }
        $params[] = $id;
        Database::pdo()->prepare('UPDATE base_mail_drafts SET ' . implode(', ', $sets) . ' WHERE ID = ?')->execute($params);
    }

    /**
     * @param list<int> $ids
     * @return int rows deleted
     */
    public static function deleteByIds(array $ids): int
    {
        $out = [];
        foreach ($ids as $id) {
            $n = (int)$id;
            if ($n > 0) {
                $out[$n] = $n;
            }
        }
        $ids = array_values($out);
        if ($ids === [] || !self::tableReady()) {
            return 0;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare('DELETE FROM base_mail_drafts WHERE ID IN (' . $ph . ')');
        $st->execute($ids);
        return $st->rowCount();
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    public static function publicRow(array $row): array
    {
        $out = [
            'id' => (int)$row['ID'],
            'account_id' => (int)$row['ACCOUNT_ID'],
            'employee_id' => (int)$row['EMPLOYEE_ID'],
            'user_id' => (int)$row['USER_ID'],
            'to' => (string)$row['TO_ADDR'],
            'to_name' => (string)$row['TO_NAME'],
            'cc' => (string)$row['CC_ADDR'],
            'bcc' => (string)$row['BCC_ADDR'],
            'subject' => (string)$row['SUBJECT'],
            'text' => (string)($row['BODY_TEXT'] ?? ''),
            'html' => (string)($row['BODY_HTML'] ?? ''),
            'status' => (string)$row['STATUS'],
            'approval_id' => (int)$row['APPROVAL_ID'],
            'send_id' => (int)$row['SEND_ID'],
            'client_id' => (int)$row['CLIENT_ID'],
            'idempotency_key' => (string)$row['IDEMPOTENCY_KEY'],
            'created_at' => (int)$row['CREATED_AT'],
            'updated_at' => (int)$row['UPDATED_AT'],
        ];
        if (class_exists(MailCrmBridge::class, false)) {
            $crm = MailCrmBridge::crmContextFromDraftRow($row);
            $out['company_id'] = $crm['company_id'];
            $out['deal_id'] = $crm['deal_id'];
            $out['touch_kind'] = $crm['touch_kind'];
            if ($crm['client_id'] > 0) {
                $out['client_id'] = $crm['client_id'];
            }
        }
        return $out + EntityLinks::openFields('mail', 'draft', (int)$row['ID']);
    }

    private static function oneLine(string $s, int $max): string
    {
        $s = trim(preg_replace('/\s*[\r\n]+\s*/', ' ', $s) ?? '');
        return mb_substr($s, 0, $max);
    }
}
