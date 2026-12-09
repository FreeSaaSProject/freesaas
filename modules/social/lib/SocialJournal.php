<?php
declare(strict_types=1);

final class SocialJournal
{
    public const ACTOR_USER = 'user';
    public const ACTOR_AI = 'ai_employee';
    public const ACTOR_AGENT = 'agent';

    /**
     * @param array<string,mixed> $detail
     */
    public static function log(
        string $action,
        string $entityType,
        int $entityId,
        array $detail = [],
        ?string $actorType = null,
        ?int $actorId = null
    ): void {
        if (!Database::tableExists('base_social_journal')) {
            return;
        }
        if ($actorType === null || $actorId === null) {
            $resolved = self::resolveActor();
            $actorType = $resolved['type'];
            $actorId = $resolved['id'];
        }
        Database::pdo()->prepare(
            'INSERT INTO base_social_journal (DT, ACTOR_TYPE, ACTOR_ID, ACTION, ENTITY_TYPE, ENTITY_ID, DETAIL_JSON)
             VALUES (?,?,?,?,?,?,?)'
        )->execute([
            time(),
            $actorType,
            $actorId,
            substr($action, 0, 64),
            substr($entityType, 0, 32),
            $entityId,
            $detail === [] ? null : json_encode($detail, JSON_UNESCAPED_UNICODE),
        ]);
    }

    /** @return array{type:string,id:int} */
    public static function resolveActor(): array
    {
        $uid = 0;
        if (class_exists('Auth', false)) {
            $uid = (int)Auth::userId();
        }
        // Platform /agent/* (agent_token) runs without a staff session.
        $path = function_exists('request_path') ? request_path() : (string)($_SERVER['REQUEST_URI'] ?? '');
        if ($uid < 1 && str_starts_with($path, '/agent/')) {
            return ['type' => self::ACTOR_AGENT, 'id' => 0];
        }

        return ['type' => self::ACTOR_USER, 'id' => $uid];
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function listRecent(int $limit = 50, string $entityType = '', int $entityId = 0): array
    {
        if (!Database::tableExists('base_social_journal')) {
            return [];
        }
        $limit = max(1, min(200, $limit));
        $sql = 'SELECT ID AS id, DT AS dt, ACTOR_TYPE AS actor_type, ACTOR_ID AS actor_id,
                       ACTION AS action, ENTITY_TYPE AS entity_type, ENTITY_ID AS entity_id, DETAIL_JSON AS detail_json
                FROM base_social_journal WHERE 1=1';
        $args = [];
        if ($entityType !== '') {
            $sql .= ' AND ENTITY_TYPE = ?';
            $args[] = $entityType;
        }
        if ($entityId > 0) {
            $sql .= ' AND ENTITY_ID = ?';
            $args[] = $entityId;
        }
        $sql .= ' ORDER BY ID DESC LIMIT ' . $limit;
        $st = Database::pdo()->prepare($sql);
        $st->execute($args);
        $out = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $row['id'] = (int)$row['id'];
            $row['dt'] = (int)$row['dt'];
            $row['actor_id'] = (int)$row['actor_id'];
            $row['entity_id'] = (int)$row['entity_id'];
            $detail = [];
            if (!empty($row['detail_json'])) {
                $decoded = json_decode((string)$row['detail_json'], true);
                if (is_array($decoded)) {
                    $detail = $decoded;
                }
            }
            $row['detail'] = $detail;
            unset($row['detail_json']);
            $out[] = $row;
        }

        return $out;
    }
}
