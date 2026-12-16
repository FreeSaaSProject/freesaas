<?php
declare(strict_types=1);

/**
 * CRM robots MVP: «deal entered stage → action».
 * Actions: create_activity, add_note, notify (stub: EventBus crm.robot.notify).
 */
final class CrmRobotsRepository
{
    public const KINDS = ['create_activity', 'add_note', 'notify'];

    public static function tableReady(): bool
    {
        return Database::tableExists('base_crm_robots');
    }

    /** @return list<array<string,mixed>> rows with decoded config + pipeline/stage names */
    public static function list(): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $rows = Database::pdo()->query(
            'SELECT r.id, r.pipeline_id, r.stage_id, r.action_kind, r.config_json, r.enabled, r.created_at,
                    p.name AS pipeline_name, s.name AS stage_name
             FROM base_crm_robots r
             LEFT JOIN base_crm_pipelines p ON p.id = r.pipeline_id
             LEFT JOIN base_crm_stages s ON s.id = r.stage_id
             ORDER BY r.pipeline_id ASC, r.stage_id ASC, r.id ASC'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$r) {
            $r['config'] = self::decode((string)($r['config_json'] ?? ''));
        }
        unset($r);

        return $rows;
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT id, pipeline_id, stage_id, action_kind, config_json, enabled, created_at FROM base_crm_robots WHERE id = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['config'] = self::decode((string)($row['config_json'] ?? ''));

        return $row;
    }

    /**
     * @param array<string,mixed> $in stage_id, action_kind, enabled + kind fields (activity_kind, title, due_hours, body, message)
     * @return array{pipeline_id:int,stage_id:int,action_kind:string,config:array<string,mixed>,enabled:int}
     */
    public static function normalize(array $in): array
    {
        $stage = CrmPipelinesRepository::findStage((int)($in['stage_id'] ?? 0));
        if ($stage === null) {
            throw new InvalidArgumentException(t('crm.robots.err.stage'));
        }
        $kind = (string)($in['action_kind'] ?? '');
        if (!in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException(t('crm.robots.err.kind'));
        }
        $config = [];
        if ($kind === 'create_activity') {
            $ak = (string)($in['activity_kind'] ?? 'task');
            $config = [
                'activity_kind' => in_array($ak, CrmActivitiesRepository::KINDS, true) ? $ak : 'task',
                'title' => mb_substr(trim((string)($in['title'] ?? '')), 0, 255),
                'due_hours' => max(1, min(24 * 365, (int)($in['due_hours'] ?? 24))),
            ];
        } elseif ($kind === 'add_note') {
            $body = trim((string)($in['body'] ?? ''));
            if ($body === '') {
                throw new InvalidArgumentException(t('crm.robots.err.body'));
            }
            $config = ['body' => mb_substr($body, 0, 2000)];
        } else {
            $msg = trim((string)($in['message'] ?? ''));
            if ($msg === '') {
                throw new InvalidArgumentException(t('crm.robots.err.message'));
            }
            $config = ['message' => mb_substr($msg, 0, 1000)];
        }

        return [
            'pipeline_id' => (int)$stage['pipeline_id'],
            'stage_id' => (int)$stage['id'],
            'action_kind' => $kind,
            'config' => $config,
            'enabled' => !empty($in['enabled']) ? 1 : 0,
        ];
    }

    /** @param array<string,mixed> $in */
    public static function create(array $in): int
    {
        $d = self::normalize($in);
        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT INTO base_crm_robots (pipeline_id, stage_id, action_kind, config_json, enabled, created_at) VALUES (?,?,?,?,?,?)'
        )->execute([
            $d['pipeline_id'],
            $d['stage_id'],
            $d['action_kind'],
            json_encode($d['config'], JSON_UNESCAPED_UNICODE),
            $d['enabled'],
            time(),
        ]);

        return (int)$pdo->lastInsertId();
    }

    /** @param array<string,mixed> $in */
    public static function update(int $id, array $in): void
    {
        if (self::find($id) === null) {
            throw new InvalidArgumentException(t('crm.robots.err.not_found'));
        }
        $d = self::normalize($in);
        Database::pdo()->prepare(
            'UPDATE base_crm_robots SET pipeline_id = ?, stage_id = ?, action_kind = ?, config_json = ?, enabled = ? WHERE id = ?'
        )->execute([
            $d['pipeline_id'],
            $d['stage_id'],
            $d['action_kind'],
            json_encode($d['config'], JSON_UNESCAPED_UNICODE),
            $d['enabled'],
            $id,
        ]);
    }

    public static function delete(int $id): void
    {
        if ($id < 1 || !self::tableReady()) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_crm_robots WHERE id = ?')->execute([$id]);
    }

    /**
     * Run enabled robots bound to the stage the deal just entered.
     * Failures of one robot never block the stage change or the other robots.
     *
     * @return int number of robots that ran OK
     */
    public static function runForStage(int $dealId, int $stageId): int
    {
        if (!CrmDesk::robots() || $dealId < 1 || $stageId < 1 || !self::tableReady()) {
            return 0;
        }
        $st = Database::pdo()->prepare(
            'SELECT id, pipeline_id, stage_id, action_kind, config_json FROM base_crm_robots WHERE stage_id = ? AND enabled = 1 ORDER BY id ASC'
        );
        $st->execute([$stageId]);
        $deal = CrmDealsRepository::find($dealId);
        if ($deal === null) {
            return 0;
        }
        $ran = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            try {
                self::runOne($deal, (string)$r['action_kind'], self::decode((string)($r['config_json'] ?? '')), (int)$r['id']);
                $ran++;
            } catch (Throwable $e) {
                if (class_exists('AgentHttp', false)) {
                    AgentHttp::rethrowIfCapture($e);
                }
                error_log('[crm.robot #' . (int)$r['id'] . '] ' . $e->getMessage());
            }
        }

        return $ran;
    }

    /**
     * @param array<string,mixed> $deal
     * @param array<string,mixed> $config
     */
    private static function runOne(array $deal, string $kind, array $config, int $robotId): void
    {
        $dealId = (int)$deal['id'];
        $subst = static function (string $text) use ($deal): string {
            return strtr($text, [
                '{deal}' => (string)($deal['title'] ?? ''),
                '{stage}' => (string)($deal['stage_name'] ?? ''),
                '{pipeline}' => (string)($deal['pipeline_name'] ?? ''),
            ]);
        };
        if ($kind === 'create_activity') {
            $ak = (string)($config['activity_kind'] ?? 'task');
            $title = $subst((string)($config['title'] ?? ''));
            CrmActivitiesRepository::create($dealId, [
                'kind' => $ak,
                'title' => $title,
                'due_at' => time() + max(1, (int)($config['due_hours'] ?? 24)) * 3600,
                'responsible_user_id' => (int)($deal['responsible_user_id'] ?? 0),
            ]);
        } elseif ($kind === 'add_note') {
            CrmNotesRepository::create('deal', $dealId, $subst((string)($config['body'] ?? '')));
        } elseif ($kind === 'notify') {
            // Stub: transport (bots / mail / notify) subscribes to this hook.
            EventBus::emit('crm.robot.notify', [
                'robot_id' => $robotId,
                'deal_id' => $dealId,
                'deal' => $deal,
                'user_id' => (int)($deal['responsible_user_id'] ?? 0),
                'message' => $subst((string)($config['message'] ?? '')),
            ]);
        }
    }

    /** @return array<string,mixed> */
    private static function decode(string $json): array
    {
        $d = json_decode($json, true);

        return is_array($d) ? $d : [];
    }
}
