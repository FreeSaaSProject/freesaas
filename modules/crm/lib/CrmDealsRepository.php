<?php
declare(strict_types=1);

final class CrmDealsRepository
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_crm_deals');
    }

    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        return [
            'id' => 'd.id',
            'title' => 'd.title',
            'amount' => 'd.amount',
            'updated_at' => 'd.updated_at',
            'pipeline_id' => 'd.pipeline_id',
            'stage_id' => 'd.stage_id',
        ];
    }

    /**
     * @param array{q?:string,pipeline_id?:int,stage_id?:int,company_id?:int,client_id?:int,responsible_user_id?:int,source?:string,utm_source?:string,utm_medium?:string,utm_campaign?:string,amount_min?:float|string,amount_max?:float|string,created_from?:int|string,created_to?:int|string,desk_preset?:string,order?:string,limit?:int,offset?:int} $opts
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
        $join = '';
        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(d.title LIKE ? OR CAST(d.id AS CHAR) = ? OR d.source LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $q, $like);
        }
        $pipelineId = (int)($opts['pipeline_id'] ?? 0);
        if ($pipelineId > 0) {
            $where[] = 'd.pipeline_id = ?';
            $params[] = $pipelineId;
        }
        $stageId = (int)($opts['stage_id'] ?? 0);
        if ($stageId > 0) {
            $where[] = 'd.stage_id = ?';
            $params[] = $stageId;
        }
        $companyId = (int)($opts['company_id'] ?? 0);
        if ($companyId > 0) {
            $where[] = 'd.company_id = ?';
            $params[] = $companyId;
        }
        $respId = (int)($opts['responsible_user_id'] ?? 0);
        if ($respId > 0) {
            $where[] = 'd.responsible_user_id = ?';
            $params[] = $respId;
        }
        $source = trim((string)($opts['source'] ?? ''));
        if ($source !== '') {
            $where[] = 'd.source = ?';
            $params[] = $source;
        }
        if (Database::columnExists('base_crm_deals', 'utm_source')) {
            foreach (['utm_source', 'utm_medium', 'utm_campaign'] as $utmCol) {
                $utmVal = trim((string)($opts[$utmCol] ?? ''));
                if ($utmVal !== '') {
                    $where[] = "d.{$utmCol} = ?";
                    $params[] = $utmVal;
                }
            }
        }
        if (isset($opts['amount_min']) && (string)$opts['amount_min'] !== '') {
            $where[] = 'd.amount >= ?';
            $params[] = (float)$opts['amount_min'];
        }
        if (isset($opts['amount_max']) && (string)$opts['amount_max'] !== '') {
            $where[] = 'd.amount <= ?';
            $params[] = (float)$opts['amount_max'];
        }
        $createdFrom = self::parseDayBound($opts['created_from'] ?? null, false);
        if ($createdFrom > 0) {
            $where[] = 'd.created_at >= ?';
            $params[] = $createdFrom;
        }
        $createdTo = self::parseDayBound($opts['created_to'] ?? null, true);
        if ($createdTo > 0) {
            $where[] = 'd.created_at <= ?';
            $params[] = $createdTo;
        }
        $preset = trim((string)($opts['desk_preset'] ?? ''));
        if ($preset !== '' && Database::tableExists('base_crm_activities')) {
            $start = (int)mktime(0, 0, 0);
            $end = $start + 86400;
            if ($preset === 'overdue') {
                $where[] = 'EXISTS (SELECT 1 FROM base_crm_activities a WHERE a.deal_id = d.id AND a.done_at = 0 AND a.due_at > 0 AND a.due_at < ?)';
                $params[] = $start;
            } elseif ($preset === 'today') {
                $where[] = 'EXISTS (SELECT 1 FROM base_crm_activities a WHERE a.deal_id = d.id AND a.done_at = 0 AND a.due_at >= ? AND a.due_at < ?)';
                $params[] = $start;
                $params[] = $end;
            } elseif ($preset === 'no_act') {
                $where[] = 'NOT EXISTS (SELECT 1 FROM base_crm_activities a WHERE a.deal_id = d.id AND a.done_at = 0)';
                $skipStages = CrmDesk::noActSkipStageIds();
                if ($skipStages !== []) {
                    $where[] = 'd.stage_id NOT IN (' . implode(',', array_map('intval', $skipStages)) . ')';
                }
            }
        }
        // Branch scope (ID_BRANCH, 0 = shared). No-op until the branches module is enabled.
        if (class_exists('BranchContext', false) && class_exists('BranchesSchema', false)
            && BranchesSchema::hasBranchColumn('base_crm_deals')) {
            $bf = BranchContext::sqlFilter(
                'd.ID_BRANCH',
                isset($opts['branch_id']) ? (int)$opts['branch_id'] : null,
                true
            );
            if ($bf['sql'] !== '') {
                $where[] = $bf['sql'];
                foreach ($bf['params'] as $bp) {
                    $params[] = $bp;
                }
            }
        }
        $clientId = (int)($opts['client_id'] ?? 0);
        if ($clientId > 0 && Database::tableExists('base_crm_deal_contacts')) {
            $join .= ' INNER JOIN base_crm_deal_contacts dct ON dct.deal_id = d.id AND dct.client_id = ?';
            array_unshift($params, $clientId);
        }
        $sqlWhere = implode(' AND ', $where);
        $from = "base_crm_deals d $join";
        $stc = $pdo->prepare("SELECT COUNT(DISTINCT d.id) FROM $from WHERE $sqlWhere");
        $stc->execute($params);
        $total = (int)$stc->fetchColumn();

        $order = trim((string)($opts['order'] ?? ''));
        if ($order === '') {
            $order = 'd.updated_at DESC';
        }
        $limit = max(0, (int)($opts['limit'] ?? 50));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $utmSelect = Database::columnExists('base_crm_deals', 'utm_source')
            ? ', d.utm_source, d.utm_medium, d.utm_campaign'
            : ', \'\' AS utm_source, \'\' AS utm_medium, \'\' AS utm_campaign';
        $sql = "SELECT DISTINCT d.id, d.title, d.pipeline_id, d.stage_id, d.company_id, d.amount, d.currency,
                       d.responsible_user_id, d.source{$utmSelect}, d.closed_at, d.created_at, d.updated_at,
                       p.name AS pipeline_name, p.kind AS pipeline_kind,
                       s.name AS stage_name, s.semantic AS stage_semantic,
                       co.name AS company_name
                FROM $from
                LEFT JOIN base_crm_pipelines p ON p.id = d.pipeline_id
                LEFT JOIN base_crm_stages s ON s.id = d.stage_id
                LEFT JOIN base_crm_companies co ON co.id = d.company_id
                WHERE $sqlWhere ORDER BY $order";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $utmSelect = Database::columnExists('base_crm_deals', 'utm_source')
            ? ', d.utm_source, d.utm_medium, d.utm_campaign'
            : ', \'\' AS utm_source, \'\' AS utm_medium, \'\' AS utm_campaign';
        $st = Database::pdo()->prepare(
            "SELECT d.id, d.title, d.pipeline_id, d.stage_id, d.company_id, d.amount, d.currency,
                    d.responsible_user_id, d.source{$utmSelect}, d.notes, d.closed_at, d.created_at, d.updated_at,
                    p.name AS pipeline_name, p.kind AS pipeline_kind,
                    s.name AS stage_name, s.code AS stage_code, s.semantic AS stage_semantic,
                    co.name AS company_name
             FROM base_crm_deals d
             LEFT JOIN base_crm_pipelines p ON p.id = d.pipeline_id
             LEFT JOIN base_crm_stages s ON s.id = d.stage_id
             LEFT JOIN base_crm_companies co ON co.id = d.company_id
             WHERE d.id = ? LIMIT 1"
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @return list<array{client_id:int,is_primary:int,name?:string,tel?:string}> */
    public static function contactLinks(int $dealId): array
    {
        if ($dealId < 1 || !Database::tableExists('base_crm_deal_contacts')) {
            return [];
        }
        if (Database::tableExists('base_clients')) {
            $st = Database::pdo()->prepare(
                'SELECT dc.client_id, dc.is_primary, cl.name, cl.tel, cl.mail
                 FROM base_crm_deal_contacts dc
                 LEFT JOIN base_clients cl ON cl.id = dc.client_id
                 WHERE dc.deal_id = ?
                 ORDER BY dc.is_primary DESC, dc.client_id ASC'
            );
        } else {
            $st = Database::pdo()->prepare(
                'SELECT client_id, is_primary FROM base_crm_deal_contacts WHERE deal_id = ?'
            );
        }
        $st->execute([$dealId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param array<string,mixed> $data
     * @param list<int> $clientIds
     */
    public static function create(array $data, array $clientIds = [], int $primaryClientId = 0): int
    {
        $title = trim((string)($data['title'] ?? ''));
        if ($title === '') {
            throw new InvalidArgumentException(t('crm.err.deal_title'));
        }
        $pipelineId = (int)($data['pipeline_id'] ?? 0);
        $stageId = (int)($data['stage_id'] ?? 0);
        if ($pipelineId < 1) {
            throw new InvalidArgumentException(t('crm.err.pipeline_required'));
        }
        if ($stageId < 1) {
            $stageId = CrmPipelinesRepository::firstStageId($pipelineId);
        }
        if (class_exists(CrmQa::class, false) && CrmQa::active()) {
            CrmQa::refuseWrite('crm_deal_create', [
                'id' => 0,
                'deal_id' => 0,
                'item' => ['id' => 0, 'title' => $title, 'pipeline_id' => $pipelineId, 'stage_id' => $stageId] + $data,
            ]);
        }
        self::assertStageInPipeline($pipelineId, $stageId);
        $now = time();
        $pdo = Database::pdo();
        $hasUtm = Database::columnExists('base_crm_deals', 'utm_source');
        if ($hasUtm) {
            $pdo->prepare(
                'INSERT INTO base_crm_deals
                 (title, pipeline_id, stage_id, company_id, amount, currency, responsible_user_id, source,
                  utm_source, utm_medium, utm_campaign, notes, closed_at, created_at, updated_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $title,
                $pipelineId,
                $stageId,
                (int)($data['company_id'] ?? 0),
                (float)($data['amount'] ?? 0),
                trim((string)($data['currency'] ?? 'RUB')) ?: 'RUB',
                (int)($data['responsible_user_id'] ?? 0),
                trim((string)($data['source'] ?? '')),
                trim((string)($data['utm_source'] ?? '')),
                trim((string)($data['utm_medium'] ?? '')),
                trim((string)($data['utm_campaign'] ?? '')),
                (string)($data['notes'] ?? ''),
                (int)($data['closed_at'] ?? 0),
                $now,
                $now,
            ]);
        } else {
            $pdo->prepare(
                'INSERT INTO base_crm_deals
                 (title, pipeline_id, stage_id, company_id, amount, currency, responsible_user_id, source, notes, closed_at, created_at, updated_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $title,
                $pipelineId,
                $stageId,
                (int)($data['company_id'] ?? 0),
                (float)($data['amount'] ?? 0),
                trim((string)($data['currency'] ?? 'RUB')) ?: 'RUB',
                (int)($data['responsible_user_id'] ?? 0),
                trim((string)($data['source'] ?? '')),
                (string)($data['notes'] ?? ''),
                (int)($data['closed_at'] ?? 0),
                $now,
                $now,
            ]);
        }
        $id = (int)$pdo->lastInsertId();
        self::setContacts($id, $clientIds, $primaryClientId);
        self::recordStageHistory($id, 0, $stageId);
        $row = self::find($id);
        EventBus::emit('crm.deal.created', CrmSyncContext::withOrigin([
            'id' => $id,
            'row' => $row,
        ]));
        return $id;
    }

    /**
     * @param array<string,mixed> $data
     * @param list<int>|null $clientIds
     */
    public static function update(int $id, array $data, ?array $clientIds = null, int $primaryClientId = 0): void
    {
        $prev = self::find($id);
        if ($prev === null) {
            throw new InvalidArgumentException('Invalid deal id');
        }
        $title = trim((string)($data['title'] ?? ''));
        if ($title === '') {
            throw new InvalidArgumentException(t('crm.err.deal_title'));
        }
        $pipelineId = (int)($data['pipeline_id'] ?? $prev['pipeline_id']);
        $stageId = (int)($data['stage_id'] ?? $prev['stage_id']);
        if ($pipelineId < 1) {
            throw new InvalidArgumentException(t('crm.err.pipeline_required'));
        }
        if (class_exists(CrmQa::class, false) && CrmQa::active()) {
            CrmQa::refuseWrite('crm_deal_update', [
                'id' => $id,
                'deal_id' => $id,
                'item' => ['id' => $id, 'title' => $title, 'pipeline_id' => $pipelineId, 'stage_id' => $stageId] + $data,
            ]);
        }
        self::assertStageInPipeline($pipelineId, $stageId);
        $fromStage = (int)$prev['stage_id'];
        $closedAt = (int)($data['closed_at'] ?? $prev['closed_at']);
        $stage = CrmPipelinesRepository::findStage($stageId);
        if ($stage !== null && in_array((string)$stage['semantic'], ['S', 'F'], true) && $closedAt < 1) {
            $closedAt = time();
        }
        if ($stage !== null && (string)$stage['semantic'] === 'P') {
            $closedAt = 0;
        }
        if (Database::columnExists('base_crm_deals', 'utm_source')) {
            Database::pdo()->prepare(
                'UPDATE base_crm_deals SET
                 title = ?, pipeline_id = ?, stage_id = ?, company_id = ?, amount = ?, currency = ?,
                 responsible_user_id = ?, source = ?, utm_source = ?, utm_medium = ?, utm_campaign = ?,
                 notes = ?, closed_at = ?, updated_at = ?
                 WHERE id = ?'
            )->execute([
                $title,
                $pipelineId,
                $stageId,
                (int)($data['company_id'] ?? 0),
                (float)($data['amount'] ?? 0),
                trim((string)($data['currency'] ?? 'RUB')) ?: 'RUB',
                (int)($data['responsible_user_id'] ?? 0),
                trim((string)($data['source'] ?? $prev['source'] ?? '')),
                trim((string)($data['utm_source'] ?? $prev['utm_source'] ?? '')),
                trim((string)($data['utm_medium'] ?? $prev['utm_medium'] ?? '')),
                trim((string)($data['utm_campaign'] ?? $prev['utm_campaign'] ?? '')),
                (string)($data['notes'] ?? ''),
                $closedAt,
                time(),
                $id,
            ]);
        } else {
            Database::pdo()->prepare(
                'UPDATE base_crm_deals SET
                 title = ?, pipeline_id = ?, stage_id = ?, company_id = ?, amount = ?, currency = ?,
                 responsible_user_id = ?, source = ?, notes = ?, closed_at = ?, updated_at = ?
                 WHERE id = ?'
            )->execute([
                $title,
                $pipelineId,
                $stageId,
                (int)($data['company_id'] ?? 0),
                (float)($data['amount'] ?? 0),
                trim((string)($data['currency'] ?? 'RUB')) ?: 'RUB',
                (int)($data['responsible_user_id'] ?? 0),
                trim((string)($data['source'] ?? '')),
                (string)($data['notes'] ?? ''),
                $closedAt,
                time(),
                $id,
            ]);
        }
        if ($clientIds !== null) {
            self::setContacts($id, $clientIds, $primaryClientId);
        }
        $row = self::find($id);
        EventBus::emit('crm.deal.updated', CrmSyncContext::withOrigin([
            'id' => $id,
            'row' => $row,
        ]));
        if ($fromStage !== $stageId) {
            self::recordStageHistory($id, $fromStage, $stageId);
            EventBus::emit('crm.deal.stage_changed', CrmSyncContext::withOrigin([
                'id' => $id,
                'row' => $row,
                'from_stage_id' => $fromStage,
                'to_stage_id' => $stageId,
            ]));
        }
    }

    public static function moveStage(int $id, int $stageId): void
    {
        $row = self::find($id);
        if ($row === null) {
            throw new InvalidArgumentException('Invalid deal id');
        }
        self::update($id, array_merge($row, ['stage_id' => $stageId]));
    }

    /** Set the deal amount only (deal line items recalc) and notify subscribers. */
    public static function setAmount(int $id, float $amount): void
    {
        if ($id < 1 || !self::tableReady()) {
            return;
        }
        Database::pdo()->prepare('UPDATE base_crm_deals SET amount = ?, updated_at = ? WHERE id = ?')
            ->execute([$amount, time(), $id]);
        EventBus::emit('crm.deal.updated', CrmSyncContext::withOrigin([
            'id' => $id,
            'row' => self::find($id),
        ]));
    }

    /**
     * Lead → sale: move the deal into another pipeline/stage (history + stage_changed via update()).
     *
     * @throws InvalidArgumentException when the deal is not a lead or the target is not a sale stage
     */
    public static function convertLead(int $id, int $stageId): void
    {
        $row = self::find($id);
        if ($row === null) {
            throw new InvalidArgumentException('Invalid deal id');
        }
        if ((string)($row['pipeline_kind'] ?? '') !== 'lead') {
            throw new InvalidArgumentException(t('crm.err.convert_not_lead'));
        }
        $stage = CrmPipelinesRepository::findStage($stageId);
        $pipeline = $stage !== null ? CrmPipelinesRepository::findPipeline((int)$stage['pipeline_id']) : null;
        if ($stage === null || $pipeline === null || (string)$pipeline['kind'] !== 'sale' || empty($pipeline['enabled']) || empty($stage['enabled'])) {
            throw new InvalidArgumentException(t('crm.err.convert_target'));
        }
        self::update($id, array_merge($row, [
            'pipeline_id' => (int)$pipeline['id'],
            'stage_id' => $stageId,
        ]));
        CrmNotesRepository::create(
            'deal',
            $id,
            t('crm.convert.note', ['from' => (string)($row['pipeline_name'] ?? ''), 'to' => (string)$pipeline['name'] . ' · ' . (string)$stage['name']])
        );
    }

    /**
     * Prefer the pipeline that already has deals (so a new empty B2B board is not the default).
     *
     * @param list<int>|array<int,mixed> $pipelineIds
     */
    public static function defaultKanbanPipelineId(array $pipelineIds): int
    {
        $ids = [];
        foreach ($pipelineIds as $pid) {
            $pid = (int)$pid;
            if ($pid > 0) {
                $ids[$pid] = $pid;
            }
        }
        $ids = array_values($ids);
        if ($ids === []) {
            return 0;
        }
        if (!self::tableReady()) {
            return (int)$ids[0];
        }
        $in = implode(',', $ids);
        $st = Database::pdo()->query(
            "SELECT pipeline_id FROM base_crm_deals
             WHERE pipeline_id IN ($in)
             GROUP BY pipeline_id
             ORDER BY COUNT(*) DESC, pipeline_id ASC
             LIMIT 1"
        );
        $best = $st ? (int)$st->fetchColumn() : 0;
        return $best > 0 ? $best : (int)$ids[0];
    }

    /**
     * Deals of one pipeline grouped by enabled stage, with count and amount per currency.
     *
     * @param array<string,mixed> $opts passed through to list() plus limit
     * @return list<array{stage:array<string,mixed>,count:int,sums:array<string,float>,items:list<array<string,mixed>>}>
     */
    public static function kanban(int $pipelineId, array $opts = []): array
    {
        $stages = CrmPipelinesRepository::listStages($pipelineId, true);
        if ($stages === []) {
            return [];
        }
        $listOpts = $opts;
        $listOpts['pipeline_id'] = $pipelineId;
        $listOpts['limit'] = max(1, min(2000, (int)($opts['limit'] ?? 500)));
        $listOpts['offset'] = 0;
        $listOpts['order'] = 'd.updated_at DESC';
        $res = self::list($listOpts);
        $cols = [];
        foreach ($stages as $s) {
            $cols[(int)$s['id']] = ['stage' => $s, 'count' => 0, 'sums' => [], 'items' => []];
        }
        foreach ($res['items'] as $d) {
            $sid = (int)$d['stage_id'];
            if (!isset($cols[$sid])) {
                continue;
            }
            $cur = (string)($d['currency'] ?: 'RUB');
            $cols[$sid]['count']++;
            $cols[$sid]['sums'][$cur] = ($cols[$sid]['sums'][$cur] ?? 0.0) + (float)$d['amount'];
            $cols[$sid]['items'][] = $d;
        }
        return array_values($cols);
    }

    /** Link one contact to a deal (keeps others); first contact becomes primary. */
    public static function addContact(int $dealId, int $clientId, bool $makePrimary = false): void
    {
        if ($dealId < 1 || $clientId < 1 || !Database::tableExists('base_crm_deal_contacts')) {
            throw new InvalidArgumentException(t('crm.err.contact_required'));
        }
        if (class_exists(CrmQa::class, false) && CrmQa::active()) {
            CrmQa::refuseWrite('crm_deal_add_contact', [
                'deal_id' => $dealId,
                'client_id' => $clientId,
            ]);
        }
        if (self::find($dealId) === null) {
            throw new InvalidArgumentException('Invalid deal id');
        }
        $pdo = Database::pdo();
        $hasPrimary = (int)$pdo->query(
            'SELECT COUNT(*) FROM base_crm_deal_contacts WHERE deal_id = ' . $dealId . ' AND is_primary = 1'
        )->fetchColumn() > 0;
        $pdo->prepare(
            'INSERT INTO base_crm_deal_contacts (deal_id, client_id, is_primary) VALUES (?,?,?)
             ON DUPLICATE KEY UPDATE is_primary = IF(VALUES(is_primary) = 1, 1, is_primary)'
        )->execute([$dealId, $clientId, ($makePrimary || !$hasPrimary) ? 1 : 0]);
        if ($makePrimary) {
            $pdo->prepare('UPDATE base_crm_deal_contacts SET is_primary = IF(client_id = ?, 1, 0) WHERE deal_id = ?')
                ->execute([$clientId, $dealId]);
        }
        self::touch($dealId);
    }

    public static function removeContact(int $dealId, int $clientId): void
    {
        if ($dealId < 1 || $clientId < 1 || !Database::tableExists('base_crm_deal_contacts')) {
            return;
        }
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM base_crm_deal_contacts WHERE deal_id = ? AND client_id = ?')
            ->execute([$dealId, $clientId]);
        $left = (int)$pdo->query(
            'SELECT COUNT(*) FROM base_crm_deal_contacts WHERE deal_id = ' . $dealId . ' AND is_primary = 1'
        )->fetchColumn();
        if ($left === 0) {
            $pdo->prepare('UPDATE base_crm_deal_contacts SET is_primary = 1 WHERE deal_id = ? ORDER BY client_id ASC LIMIT 1')
                ->execute([$dealId]);
        }
        self::touch($dealId);
    }

    private static function touch(int $dealId): void
    {
        Database::pdo()->prepare('UPDATE base_crm_deals SET updated_at = ? WHERE id = ?')->execute([time(), $dealId]);
        EventBus::emit('crm.deal.updated', CrmSyncContext::withOrigin([
            'id' => $dealId,
            'row' => self::find($dealId),
        ]));
    }

    /** @param list<int> $clientIds */
    public static function setContacts(int $dealId, array $clientIds, int $primaryClientId = 0): void
    {
        if ($dealId < 1 || !Database::tableExists('base_crm_deal_contacts')) {
            return;
        }
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM base_crm_deal_contacts WHERE deal_id = ?')->execute([$dealId]);
        $seen = [];
        foreach ($clientIds as $cid) {
            $cid = (int)$cid;
            if ($cid < 1 || isset($seen[$cid])) {
                continue;
            }
            $seen[$cid] = true;
            $pdo->prepare(
                'INSERT INTO base_crm_deal_contacts (deal_id, client_id, is_primary) VALUES (?,?,?)'
            )->execute([$dealId, $cid, ($primaryClientId === $cid || ($primaryClientId < 1 && count($seen) === 1)) ? 1 : 0]);
        }
    }

    private static function assertStageInPipeline(int $pipelineId, int $stageId): void
    {
        $stage = CrmPipelinesRepository::findStage($stageId);
        if ($stage === null || (int)$stage['pipeline_id'] !== $pipelineId) {
            throw new InvalidArgumentException(t('crm.err.stage_pipeline_mismatch'));
        }
    }

    /** @param list<int> $ids */
    public static function setResponsibleByIds(array $ids, int $userId): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === [] || !self::tableReady()) {
            return 0;
        }
        $in = implode(',', $ids);
        $st = Database::pdo()->prepare(
            "UPDATE base_crm_deals SET responsible_user_id = ?, updated_at = ? WHERE id IN ({$in})"
        );
        $st->execute([$userId, time()]);

        return $st->rowCount();
    }

    /** @param list<int> $ids */
    public static function moveStageByIds(array $ids, int $stageId): int
    {
        $done = 0;
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($id < 1) {
                continue;
            }
            try {
                self::moveStage($id, $stageId);
                $done++;
            } catch (Throwable) {
                // skip invalid
            }
        }

        return $done;
    }

    /**
     * Pipeline ids that currently have deals (branch-scoped). Ignores list filters.
     *
     * @return list<int>
     */
    public static function distinctPipelineIds(): array
    {
        return self::distinctIntColumn('pipeline_id');
    }

    /**
     * Responsible user ids on deals (branch-scoped). Ignores list filters. Skips unassigned (0).
     *
     * @return list<int>
     */
    public static function distinctResponsibleUserIds(): array
    {
        return self::distinctIntColumn('responsible_user_id');
    }

    /** @return list<int> */
    private static function distinctIntColumn(string $column): array
    {
        if (!in_array($column, ['pipeline_id', 'responsible_user_id'], true) || !self::tableReady()) {
            return [];
        }
        $where = ["d.{$column} > 0"];
        $params = [];
        if (class_exists('BranchContext', false) && class_exists('BranchesSchema', false)
            && BranchesSchema::hasBranchColumn('base_crm_deals')) {
            $bf = BranchContext::sqlFilter('d.ID_BRANCH', null, true);
            if ($bf['sql'] !== '') {
                $where[] = $bf['sql'];
                foreach ($bf['params'] as $bp) {
                    $params[] = $bp;
                }
            }
        }
        $sql = 'SELECT DISTINCT d.' . $column . ' FROM base_crm_deals d WHERE ' . implode(' AND ', $where)
            . ' ORDER BY d.' . $column . ' ASC';
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /** @return array<int,int> pipeline_id => deal count (all branches the viewer can see) */
    public static function dealCountsByPipeline(): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $where = ['1=1'];
        $params = [];
        if (class_exists('BranchContext', false) && class_exists('BranchesSchema', false)
            && BranchesSchema::hasBranchColumn('base_crm_deals')) {
            $bf = BranchContext::sqlFilter('d.ID_BRANCH', null, true);
            if ($bf['sql'] !== '') {
                $where[] = $bf['sql'];
                foreach ($bf['params'] as $bp) {
                    $params[] = $bp;
                }
            }
        }
        $sql = 'SELECT d.pipeline_id, COUNT(*) AS n FROM base_crm_deals d WHERE ' . implode(' AND ', $where)
            . ' GROUP BY d.pipeline_id';
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(int)$row['pipeline_id']] = (int)$row['n'];
        }

        return $out;
    }

    /** @return list<string> */
    public static function distinctSources(int $pipelineId = 0): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $sql = "SELECT DISTINCT source FROM base_crm_deals WHERE source <> ''";
        $params = [];
        if ($pipelineId > 0) {
            $sql .= ' AND pipeline_id = ?';
            $params[] = $pipelineId;
        }
        $sql .= ' ORDER BY source ASC LIMIT 200';
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $s) {
            $s = trim((string)$s);
            if ($s !== '') {
                $out[] = $s;
            }
        }

        return $out;
    }

    /** @param mixed $raw */
    private static function parseDayBound($raw, bool $endOfDay): int
    {
        if ($raw === null || $raw === '') {
            return 0;
        }
        if (is_numeric($raw)) {
            return (int)$raw;
        }
        $s = trim((string)$raw);
        if ($s === '') {
            return 0;
        }
        $ts = strtotime($s . ($endOfDay ? ' 23:59:59' : ' 00:00:00'));

        return $ts !== false ? $ts : 0;
    }

    private static function recordStageHistory(int $dealId, int $from, int $to): void
    {
        if ($dealId < 1 || $to < 1 || !Database::tableExists('base_crm_stage_history')) {
            return;
        }
        $by = 0;
        if (class_exists('Auth', false) && method_exists('Auth', 'userId')) {
            $by = (int)Auth::userId();
        }
        Database::pdo()->prepare(
            'INSERT INTO base_crm_stage_history (deal_id, from_stage_id, to_stage_id, changed_at, changed_by)
             VALUES (?,?,?,?,?)'
        )->execute([$dealId, $from, $to, time(), $by]);
    }

    public static function delete(int $id): void
    {
        if ($id < 1 || !self::tableReady()) {
            return;
        }
        $row = self::find($id);
        $pdo = Database::pdo();
        if (Database::tableExists('base_crm_deal_contacts')) {
            $pdo->prepare('DELETE FROM base_crm_deal_contacts WHERE deal_id = ?')->execute([$id]);
        }
        if (Database::tableExists('base_crm_stage_history')) {
            $pdo->prepare('DELETE FROM base_crm_stage_history WHERE deal_id = ?')->execute([$id]);
        }
        if (class_exists('CrmLinksRepository')) {
            CrmLinksRepository::removeEntity('deal', $id);
        }
        if (Database::tableExists('base_crm_deal_products')) {
            $pdo->prepare('DELETE FROM base_crm_deal_products WHERE deal_id = ?')->execute([$id]);
        }
        if (Database::tableExists('base_crm_activities')) {
            $pdo->prepare('DELETE FROM base_crm_activities WHERE deal_id = ?')->execute([$id]);
        }
        $pdo->prepare('DELETE FROM base_crm_deals WHERE id = ?')->execute([$id]);
        EventBus::emit('crm.deal.deleted', CrmSyncContext::withOrigin([
            'id' => $id,
            'row' => $row,
        ]));
    }

    /** @param list<int> $ids */
    public static function deleteByIds(array $ids): int
    {
        $n = 0;
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($id < 1) {
                continue;
            }
            self::delete($id);
            $n++;
        }
        return $n;
    }

    /** @return list<array<string,mixed>> */
    public static function stageHistory(int $dealId, int $limit = 50): array
    {
        if ($dealId < 1 || !Database::tableExists('base_crm_stage_history')) {
            return [];
        }
        $limit = max(1, min(200, $limit));
        $st = Database::pdo()->prepare(
            'SELECT h.id, h.deal_id, h.from_stage_id, h.to_stage_id, h.changed_at, h.changed_by,
                    fs.name AS from_name, ts.name AS to_name
             FROM base_crm_stage_history h
             LEFT JOIN base_crm_stages fs ON fs.id = h.from_stage_id
             LEFT JOIN base_crm_stages ts ON ts.id = h.to_stage_id
             WHERE h.deal_id = ?
             ORDER BY h.changed_at DESC, h.id DESC
             LIMIT ' . $limit
        );
        $st->execute([$dealId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}
