<?php
declare(strict_types=1);

/**
 * Soft CRM bridge for client messenger: ensure an open Leads deal for inbound chats.
 */
final class ClientMessengerLead
{
    public static function crmReady(): bool
    {
        return class_exists('CrmDealsRepository', false)
            && class_exists('CrmPipelinesRepository', false)
            && CrmPipelinesRepository::tableReady()
            && Database::tableExists('base_crm_deals')
            && Database::tableExists('base_crm_deal_contacts');
    }

    /**
     * Open (semantic P) Leads deal for this client, or 0.
     */
    public static function findOpenDealId(int $clientId): int
    {
        if ($clientId < 1 || !self::crmReady()) {
            return 0;
        }
        $pipeId = CrmPipelinesRepository::leadsPipelineId();
        if ($pipeId < 1) {
            return 0;
        }
        $st = Database::pdo()->prepare(
            'SELECT d.id
             FROM base_crm_deals d
             INNER JOIN base_crm_deal_contacts dc ON dc.deal_id = d.id AND dc.client_id = ?
             INNER JOIN base_crm_stages s ON s.id = d.stage_id
             WHERE d.pipeline_id = ? AND s.semantic = \'P\' AND (d.closed_at IS NULL OR d.closed_at = 0)
             ORDER BY d.id DESC LIMIT 1'
        );
        $st->execute([$clientId, $pipeId]);
        return (int)($st->fetchColumn() ?: 0);
    }

    /**
     * Create or reuse open Leads deal. Stage UNVERIFIED when client trust is unverified.
     *
     * @return array{deal_id:int,created:bool}
     */
    public static function ensureLeadDeal(
        int $clientId,
        string $clientName,
        string $platform,
        int $responsibleUserId,
        string $trustTier
    ): array {
        if ($clientId < 1 || !self::crmReady()) {
            return ['deal_id' => 0, 'created' => false];
        }
        $existing = self::findOpenDealId($clientId);
        if ($existing > 0) {
            return ['deal_id' => $existing, 'created' => false];
        }
        $pipeId = CrmPipelinesRepository::leadsPipelineId();
        if ($pipeId < 1) {
            return ['deal_id' => 0, 'created' => false];
        }
        $trust = class_exists('ClientsRepository', false)
            ? ClientsRepository::normalizeTrustTier($trustTier)
            : 'verified';
        $stageCode = $trust === 'unverified' ? 'UNVERIFIED' : 'NEW';
        $stageId = CrmPipelinesRepository::stageIdByCode($pipeId, $stageCode);
        if ($stageId < 1) {
            $stageId = CrmPipelinesRepository::firstStageId($pipeId);
        }
        if ($stageId < 1) {
            return ['deal_id' => 0, 'created' => false];
        }
        $title = $clientName !== ''
            ? $clientName
            : ('#' . $clientId);
        $source = 'bot:' . strtolower(trim($platform));
        if ($source === 'bot:') {
            $source = 'bot:messenger';
        }
        try {
            $dealId = CrmDealsRepository::create([
                'title' => $title,
                'pipeline_id' => $pipeId,
                'stage_id' => $stageId,
                'responsible_user_id' => max(0, $responsibleUserId),
                'source' => mb_substr($source, 0, 64),
                'notes' => 'messenger',
            ], [$clientId], $clientId);
            return ['deal_id' => $dealId, 'created' => $dealId > 0];
        } catch (Throwable $e) {
            error_log('[bots] ensureLeadDeal: ' . $e->getMessage());
            return ['deal_id' => 0, 'created' => false];
        }
    }

    /** Move open Leads deal from UNVERIFIED → NEW after email elevation. */
    public static function elevateDeal(int $clientId): int
    {
        if ($clientId < 1 || !self::crmReady()) {
            return 0;
        }
        $dealId = self::findOpenDealId($clientId);
        if ($dealId < 1) {
            return 0;
        }
        $deal = CrmDealsRepository::find($dealId);
        if (!is_array($deal)) {
            return 0;
        }
        $pipeId = (int)($deal['pipeline_id'] ?? 0);
        $code = strtoupper((string)($deal['stage_code'] ?? ''));
        if ($code !== '' && $code !== 'UNVERIFIED') {
            return $dealId;
        }
        $newId = CrmPipelinesRepository::stageIdByCode($pipeId, 'NEW');
        if ($newId < 1) {
            return $dealId;
        }
        try {
            CrmDealsRepository::moveStage($dealId, $newId);
        } catch (Throwable $e) {
            error_log('[bots] elevateDeal: ' . $e->getMessage());
        }
        return $dealId;
    }

    /** Move stale open UNVERIFIED deals to JUNK. Returns count moved. */
    public static function junkStaleUnverified(int $olderThanUnix): int
    {
        if ($olderThanUnix < 1 || !self::crmReady()) {
            return 0;
        }
        $pipeId = CrmPipelinesRepository::leadsPipelineId();
        if ($pipeId < 1) {
            return 0;
        }
        $junkId = CrmPipelinesRepository::stageIdByCode($pipeId, 'JUNK');
        $unverifiedId = CrmPipelinesRepository::stageIdByCode($pipeId, 'UNVERIFIED');
        if ($junkId < 1 || $unverifiedId < 1) {
            return 0;
        }
        $st = Database::pdo()->prepare(
            'SELECT d.id
             FROM base_crm_deals d
             WHERE d.pipeline_id = ? AND d.stage_id = ?
               AND (d.closed_at IS NULL OR d.closed_at = 0)
               AND d.created_at > 0 AND d.created_at < ?
             ORDER BY d.id ASC LIMIT 200'
        );
        $st->execute([$pipeId, $unverifiedId, $olderThanUnix]);
        $moved = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            try {
                CrmDealsRepository::moveStage($id, $junkId);
                $moved++;
            } catch (Throwable $e) {
                // continue others
            }
        }
        return $moved;
    }
}
