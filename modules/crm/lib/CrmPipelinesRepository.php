<?php
declare(strict_types=1);

final class CrmPipelinesRepository
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_crm_pipelines')
            && Database::tableExists('base_crm_stages');
    }

    /** @return list<array<string,mixed>> */
    public static function listPipelines(bool $enabledOnly = false): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $sql = 'SELECT id, name, kind, enabled, sort_order, created_at
                FROM base_crm_pipelines';
        if ($enabledOnly) {
            $sql .= ' WHERE enabled = 1';
        }
        $sql .= ' ORDER BY sort_order ASC, id ASC';
        return Database::pdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function findPipeline(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT id, name, kind, enabled, sort_order, created_at
             FROM base_crm_pipelines WHERE id = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @return list<array<string,mixed>> */
    public static function listStages(int $pipelineId, bool $enabledOnly = false): array
    {
        if ($pipelineId < 1 || !self::tableReady()) {
            return [];
        }
        $sql = 'SELECT id, pipeline_id, name, code, semantic, sort_order, enabled
                FROM base_crm_stages WHERE pipeline_id = ?';
        if ($enabledOnly) {
            $sql .= ' AND enabled = 1';
        }
        $sql .= ' ORDER BY sort_order ASC, id ASC';
        $st = Database::pdo()->prepare($sql);
        $st->execute([$pipelineId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function findStage(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT id, pipeline_id, name, code, semantic, sort_order, enabled
             FROM base_crm_stages WHERE id = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function firstStageId(int $pipelineId): int
    {
        $stages = self::listStages($pipelineId, true);
        return $stages !== [] ? (int)$stages[0]['id'] : 0;
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function createPipeline(array $data): int
    {
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException(t('crm.err.pipeline_name'));
        }
        $kind = (string)($data['kind'] ?? 'sale');
        if ($kind !== 'lead' && $kind !== 'sale') {
            $kind = 'sale';
        }
        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT INTO base_crm_pipelines (name, kind, enabled, sort_order, created_at)
             VALUES (?,?,?,?,?)'
        )->execute([
            $name,
            $kind,
            !empty($data['enabled']) ? 1 : 0,
            (int)($data['sort_order'] ?? 0),
            time(),
        ]);
        return (int)$pdo->lastInsertId();
    }

    /** @param array<string,mixed> $data */
    public static function updatePipeline(int $id, array $data): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Invalid pipeline id');
        }
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException(t('crm.err.pipeline_name'));
        }
        $kind = (string)($data['kind'] ?? 'sale');
        if ($kind !== 'lead' && $kind !== 'sale') {
            $kind = 'sale';
        }
        $enabled = !empty($data['enabled']) ? 1 : 0;
        if ($enabled === 0) {
            self::assertCanDisable($id);
        }
        Database::pdo()->prepare(
            'UPDATE base_crm_pipelines SET name = ?, kind = ?, enabled = ?, sort_order = ? WHERE id = ?'
        )->execute([
            $name,
            $kind,
            $enabled,
            (int)($data['sort_order'] ?? 0),
            $id,
        ]);
    }

    public static function setEnabled(int $id, bool $on): void
    {
        $row = self::findPipeline($id);
        if ($row === null) {
            throw new InvalidArgumentException(t('core.common.not_found'));
        }
        if (!$on) {
            self::assertCanDisable($id);
        }
        Database::pdo()->prepare('UPDATE base_crm_pipelines SET enabled = ? WHERE id = ?')
            ->execute([$on ? 1 : 0, $id]);
    }

    public static function enabledCount(): int
    {
        if (!self::tableReady()) {
            return 0;
        }

        return (int)Database::pdo()->query('SELECT COUNT(*) FROM base_crm_pipelines WHERE enabled = 1')->fetchColumn();
    }

    public static function deletePipeline(int $id): void
    {
        $row = self::findPipeline($id);
        if ($row === null) {
            throw new InvalidArgumentException(t('core.common.not_found'));
        }
        $deals = 0;
        if (Database::tableExists('base_crm_deals')) {
            $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_crm_deals WHERE pipeline_id = ?');
            $st->execute([$id]);
            $deals = (int)$st->fetchColumn();
        }
        if ($deals > 0) {
            throw new InvalidArgumentException(t('crm.err.pipeline_has_deals'));
        }
        if (!empty($row['enabled']) && self::enabledCount() <= 1) {
            throw new InvalidArgumentException(t('crm.err.pipeline_last'));
        }
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM base_crm_stages WHERE pipeline_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM base_crm_pipelines WHERE id = ?')->execute([$id]);
    }

    private static function assertCanDisable(int $id): void
    {
        $row = self::findPipeline($id);
        if ($row === null || empty($row['enabled'])) {
            return;
        }
        if (self::enabledCount() <= 1) {
            throw new InvalidArgumentException(t('crm.err.pipeline_last'));
        }
    }

    /** @param array<string,mixed> $data */
    public static function createStage(array $data): int
    {
        $pipelineId = (int)($data['pipeline_id'] ?? 0);
        $name = trim((string)($data['name'] ?? ''));
        $code = strtoupper(trim((string)($data['code'] ?? '')));
        if ($pipelineId < 1 || $name === '' || $code === '') {
            throw new InvalidArgumentException(t('crm.err.stage_required'));
        }
        $semantic = strtoupper(substr((string)($data['semantic'] ?? 'P'), 0, 1));
        if (!in_array($semantic, ['P', 'S', 'F'], true)) {
            $semantic = 'P';
        }
        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT INTO base_crm_stages (pipeline_id, name, code, semantic, sort_order, enabled)
             VALUES (?,?,?,?,?,?)'
        )->execute([
            $pipelineId,
            $name,
            $code,
            $semantic,
            (int)($data['sort_order'] ?? 0),
            !empty($data['enabled']) ? 1 : 0,
        ]);
        return (int)$pdo->lastInsertId();
    }

    /** @param array<string,mixed> $data */
    public static function updateStage(int $id, array $data): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Invalid stage id');
        }
        $name = trim((string)($data['name'] ?? ''));
        $code = strtoupper(trim((string)($data['code'] ?? '')));
        if ($name === '' || $code === '') {
            throw new InvalidArgumentException(t('crm.err.stage_required'));
        }
        $semantic = strtoupper(substr((string)($data['semantic'] ?? 'P'), 0, 1));
        if (!in_array($semantic, ['P', 'S', 'F'], true)) {
            $semantic = 'P';
        }
        Database::pdo()->prepare(
            'UPDATE base_crm_stages SET name = ?, code = ?, semantic = ?, sort_order = ?, enabled = ?
             WHERE id = ?'
        )->execute([
            $name,
            $code,
            $semantic,
            (int)($data['sort_order'] ?? 0),
            !empty($data['enabled']) ? 1 : 0,
            $id,
        ]);
    }

    /** @return array<int,string> */
    public static function pipelineNames(bool $enabledOnly = true): array
    {
        $out = [];
        foreach (self::listPipelines($enabledOnly) as $p) {
            $out[(int)$p['id']] = (string)$p['name'];
        }
        return $out;
    }

    /** First enabled pipeline with kind=lead (seed name «Leads» preferred). */
    public static function leadsPipelineId(): int
    {
        if (!self::tableReady()) {
            return 0;
        }
        $prefer = 0;
        $any = 0;
        foreach (self::listPipelines(true) as $p) {
            if ((string)($p['kind'] ?? '') !== 'lead') {
                continue;
            }
            $id = (int)($p['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            if ($any < 1) {
                $any = $id;
            }
            if (strcasecmp((string)($p['name'] ?? ''), 'Leads') === 0) {
                $prefer = $id;
                break;
            }
        }
        return $prefer > 0 ? $prefer : $any;
    }

    public static function stageIdByCode(int $pipelineId, string $code): int
    {
        $code = strtoupper(trim($code));
        if ($pipelineId < 1 || $code === '') {
            return 0;
        }
        foreach (self::listStages($pipelineId, true) as $s) {
            if (strcasecmp((string)($s['code'] ?? ''), $code) === 0) {
                return (int)$s['id'];
            }
        }
        return 0;
    }
}
