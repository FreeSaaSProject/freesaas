<?php
declare(strict_types=1);

/**
 * Communication log (base_crm_communications) with stop-list and contact-frequency checks.
 *
 * Frequency limit (CONTACT_LIMIT / 7 days) applies only to **initiative** outbound touches.
 * Replies to inbound mail/calls and journal of already-happened traffic must always be
 * recordable — otherwise CRM stops reflecting reality.
 *
 * Agents call checkContact before a proactive outreach. Logging itself never refuses
 * with contact_limit; opt_out still blocks new initiative outbound (not replies).
 */
final class CrmCommunicationsRepository
{
    public const CHANNELS = ['mail', 'tel', 'max', 'telegram', 'whatsapp', 'meeting', 'web', 'other'];
    public const DIRECTIONS = ['in', 'out'];
    /** Proactive outreach vs answer to an inbound touch. */
    public const TOUCH_KINDS = ['initiative', 'reply'];
    /** Initiative outbound touches allowed per client inside CONTACT_WINDOW_SEC. */
    public const CONTACT_LIMIT = 3;
    public const CONTACT_WINDOW_SEC = 604800; // 7 days

    public static function tableReady(): bool
    {
        return Database::tableExists('base_crm_communications');
    }

    /**
     * @param array{deal_id?:int,company_id?:int,client_id?:int,limit?:int,offset?:int} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!self::tableReady()) {
            return ['items' => [], 'total' => 0];
        }
        $where = ['1=1'];
        $params = [];
        foreach (['deal_id' => 'deal_id', 'company_id' => 'company_id', 'client_id' => 'client_id'] as $k => $col) {
            $v = (int)($opts[$k] ?? 0);
            if ($v > 0) {
                $where[] = "$col = ?";
                $params[] = $v;
            }
        }
        $sqlWhere = implode(' AND ', $where);
        $limit = min(200, max(1, (int)($opts['limit'] ?? 50)));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT COUNT(*) FROM base_crm_communications WHERE $sqlWhere");
        $st->execute($params);
        $total = (int)$st->fetchColumn();
        $st = $pdo->prepare(
            "SELECT * FROM base_crm_communications WHERE $sqlWhere
             ORDER BY created_at DESC, id DESC LIMIT $limit OFFSET $offset"
        );
        $st->execute($params);
        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }

    /**
     * Normalize touch_kind. Accepts touch_kind=initiative|reply or is_reply=1.
     *
     * @param array<string,mixed> $data
     */
    public static function resolveTouchKind(array $data, string $direction = 'out'): string
    {
        if ($direction === 'in') {
            // Inbound is never initiative outreach for the frequency budget.
            return 'reply';
        }
        $raw = strtolower(trim((string)($data['touch_kind'] ?? '')));
        if ($raw === '' && !empty($data['is_reply'])) {
            $raw = 'reply';
        }
        if (in_array($raw, self::TOUCH_KINDS, true)) {
            return $raw;
        }
        return 'initiative';
    }

    /**
     * Stop-list and frequency status of a client before a proactive outbound touch.
     * Pass touch_kind=reply (or is_reply=1) when planning an answer to inbound traffic:
     * contact_limit does not apply; opt_out is still reported.
     *
     * @param array{touch_kind?:string,is_reply?:mixed} $opts
     * @return array{client_id:int,opt_out:bool,outbound_in_window:int,limit:int,can_contact:bool,reason:string,last_contact_at:int,touch_kind:string}
     */
    public static function checkContact(int $clientId, array $opts = []): array
    {
        $touchKind = self::resolveTouchKind($opts, 'out');
        $out = [
            'client_id' => $clientId,
            'opt_out' => false,
            'outbound_in_window' => 0,
            'limit' => self::CONTACT_LIMIT,
            'can_contact' => true,
            'reason' => '',
            'last_contact_at' => 0,
            'touch_kind' => $touchKind,
        ];
        if ($clientId < 1 || !self::tableReady()) {
            return $out;
        }
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT COUNT(*) FROM base_crm_communications WHERE client_id = ? AND opt_out = 1');
        $st->execute([$clientId]);
        if ((int)$st->fetchColumn() > 0) {
            $out['opt_out'] = true;
            // Stop-list blocks new initiative outreach; replies to their inbound still OK.
            if ($touchKind === 'initiative') {
                $out['can_contact'] = false;
                $out['reason'] = 'opt_out';
            }
        }
        $since = time() - self::CONTACT_WINDOW_SEC;
        // Only initiative outbound consumes the frequency budget.
        $st = $pdo->prepare(
            "SELECT COUNT(*), MAX(created_at) FROM base_crm_communications
             WHERE client_id = ? AND direction = 'out' AND touch_kind = 'initiative' AND created_at >= ?"
        );
        $st->execute([$clientId, $since]);
        [$cnt, $last] = $st->fetch(PDO::FETCH_NUM) ?: [0, 0];
        $out['outbound_in_window'] = (int)$cnt;
        $out['last_contact_at'] = (int)$last;
        if ($touchKind === 'initiative'
            && $out['can_contact']
            && (int)$cnt >= self::CONTACT_LIMIT
        ) {
            $out['can_contact'] = false;
            $out['reason'] = 'contact_limit';
        }
        return $out;
    }

    /**
     * Log a communication. Returns ['id'=>int,'duplicate'=>bool] or throws InvalidArgumentException /
     * RuntimeException with a machine-readable message (opt_out only for new initiative outbound).
     *
     * Never refuses with contact_limit: the journal must reflect traffic that already happened.
     * Frequency gating belongs to checkContact (before initiating outreach).
     *
     * @param array<string,mixed> $data
     * @return array{id:int,duplicate:bool}
     */
    public static function log(array $data, int $authorId): array
    {
        if (!self::tableReady()) {
            throw new RuntimeException('crm_communications_missing');
        }
        $channel = strtolower(trim((string)($data['channel'] ?? 'other')));
        if (!in_array($channel, self::CHANNELS, true)) {
            throw new InvalidArgumentException('channel_invalid');
        }
        $direction = strtolower(trim((string)($data['direction'] ?? 'out')));
        if (!in_array($direction, self::DIRECTIONS, true)) {
            throw new InvalidArgumentException('direction_invalid');
        }
        $touchKind = self::resolveTouchKind($data, $direction);
        $clientId = max(0, (int)($data['client_id'] ?? 0));
        $nextActionAt = max(0, (int)($data['next_action_at'] ?? 0));
        if (class_exists(CrmQa::class, false) && CrmQa::active()) {
            CrmQa::refuseWrite('crm_communications_log', [
                'id' => 0,
                'saved' => true,
                'duplicate' => false,
                'channel' => $channel,
                'direction' => $direction,
                'touch_kind' => $touchKind,
                'client_id' => $clientId,
                'company_id' => max(0, (int)($data['company_id'] ?? 0)),
                'deal_id' => max(0, (int)($data['deal_id'] ?? 0)),
                'next_action_at' => $nextActionAt,
                'summary' => mb_substr(trim((string)($data['summary'] ?? $data['subject'] ?? '')), 0, 255),
                'subject' => mb_substr(trim((string)($data['subject'] ?? '')), 0, 255),
            ]);
        }
        // Hard isolation: synthetic QA clients must never pollute the production journal
        // even when the agent forgot AiEmpQaContext (or logged after the session ended).
        if ($clientId > 0 && self::isSyntheticQaClient($clientId)) {
            throw new RuntimeException('qa_synthetic_client');
        }
        $dedupe = trim((string)($data['dedupe_key'] ?? ''));
        $pdo = Database::pdo();
        if ($dedupe !== '') {
            $st = $pdo->prepare('SELECT id FROM base_crm_communications WHERE dedupe_key = ? LIMIT 1');
            $st->execute([$dedupe]);
            $existing = (int)$st->fetchColumn();
            if ($existing > 0) {
                return ['id' => $existing, 'duplicate' => true];
            }
        }
        $optOut = !empty($data['opt_out']) ? 1 : 0;
        // Stop-list: block new initiative outbound only. Replies and inbound always log;
        // contact_limit never blocks the journal.
        if ($direction === 'out' && $touchKind === 'initiative' && $optOut === 0 && $clientId > 0) {
            $pdoOpt = Database::pdo();
            $st = $pdoOpt->prepare('SELECT COUNT(*) FROM base_crm_communications WHERE client_id = ? AND opt_out = 1');
            $st->execute([$clientId]);
            if ((int)$st->fetchColumn() > 0) {
                throw new RuntimeException('opt_out');
            }
        }
        $st = $pdo->prepare(
            'INSERT INTO base_crm_communications
             (company_id, deal_id, client_id, channel, direction, touch_kind, external_id, subject, summary, body,
              agreements, objections, refusal_reason, next_action_at, opt_out, dedupe_key, author_user_id, created_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $st->execute([
            max(0, (int)($data['company_id'] ?? 0)),
            max(0, (int)($data['deal_id'] ?? 0)),
            $clientId,
            $channel,
            $direction,
            $touchKind,
            mb_substr(trim((string)($data['external_id'] ?? '')), 0, 191),
            mb_substr(trim((string)($data['subject'] ?? '')), 0, 255),
            self::nullable($data['summary'] ?? null),
            self::nullable($data['body'] ?? null),
            self::nullable($data['agreements'] ?? null),
            self::nullable($data['objections'] ?? null),
            mb_substr(trim((string)($data['refusal_reason'] ?? '')), 0, 255),
            max(0, (int)($data['next_action_at'] ?? 0)),
            $optOut,
            $dedupe !== '' ? $dedupe : null,
            $authorId,
            time(),
        ]);
        return ['id' => (int)$pdo->lastInsertId(), 'duplicate' => false];
    }

    /** @param mixed $v */
    private static function nullable($v): ?string
    {
        $s = trim((string)($v ?? ''));
        return $s === '' ? null : $s;
    }

    /**
     * Update company/deal/client/external_id on an existing row (repair without duplicates).
     *
     * @param array{company_id?:int,deal_id?:int,client_id?:int,external_id?:string,dedupe_key?:string} $bind
     */
    public static function rebind(int $id, array $bind): bool
    {
        if ($id < 1 || !self::tableReady()) {
            return false;
        }
        $sets = [];
        $params = [];
        foreach (['company_id', 'deal_id', 'client_id'] as $col) {
            if (array_key_exists($col, $bind)) {
                $sets[] = "$col = ?";
                $params[] = max(0, (int)$bind[$col]);
            }
        }
        if (array_key_exists('external_id', $bind)) {
            $sets[] = 'external_id = ?';
            $params[] = mb_substr(trim((string)$bind['external_id']), 0, 191);
        }
        if (array_key_exists('dedupe_key', $bind)) {
            $sets[] = 'dedupe_key = ?';
            $dk = trim((string)$bind['dedupe_key']);
            $params[] = $dk !== '' ? mb_substr($dk, 0, 191) : null;
        }
        if ($sets === []) {
            return false;
        }
        $params[] = $id;
        try {
            $st = Database::pdo()->prepare(
                'UPDATE base_crm_communications SET ' . implode(', ', $sets) . ' WHERE id = ?'
            );
            $st->execute($params);
            return $st->rowCount() >= 0;
        } catch (Throwable $e) {
            error_log('[crm] rebind #' . $id . ': ' . $e->getMessage());
            return false;
        }
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_crm_communications WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Delete communication rows by id (ops cleanup of QA pollution).
     *
     * @param list<int> $ids
     */
    public static function deleteByIds(array $ids): int
    {
        $clean = [];
        foreach ($ids as $id) {
            $n = (int)$id;
            if ($n > 0) {
                $clean[$n] = $n;
            }
        }
        $ids = array_values($clean);
        if ($ids === [] || !self::tableReady()) {
            return 0;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare('DELETE FROM base_crm_communications WHERE id IN (' . $ph . ')');
        $st->execute($ids);
        return $st->rowCount();
    }

    /** Clients created by ai_employees QA (phone 7000… or notes marker). */
    public static function isSyntheticQaClient(int $clientId): bool
    {
        if ($clientId < 1 || !Database::tableExists('base_clients')) {
            return false;
        }
        $st = Database::pdo()->prepare('SELECT tel, notes FROM base_clients WHERE id = ? LIMIT 1');
        $st->execute([$clientId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return false;
        }
        $notes = (string)($row['notes'] ?? '');
        if (str_contains($notes, 'ai_employees_qa_session')) {
            return true;
        }
        $tel = preg_replace('/\D+/', '', (string)($row['tel'] ?? '')) ?? '';
        return strlen($tel) >= 4 && str_starts_with($tel, '7000');
    }

    /**
     * Timeline rows for CRM deal timeline (crm.deal.timeline listener).
     *
     * @return list<array<string,mixed>>
     */
    public static function timelineForDeal(int $dealId, int $limit = 30): array
    {
        if ($dealId < 1 || !self::tableReady()) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT id, channel, direction, subject, summary, author_user_id, created_at
             FROM base_crm_communications WHERE deal_id = ? ORDER BY created_at DESC, id DESC LIMIT ' . max(1, $limit)
        );
        $st->execute([$dealId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}
