<?php
declare(strict_types=1);

/**
 * Storage for polymorphic project <-> entity links (base_project_links).
 */
final class ProjectLinksRepository
{
    public static function normalizeType(string $type): string
    {
        $t = strtolower(trim($type));
        return preg_match('/^[a-z0-9_]{1,48}$/', $t) === 1 ? $t : '';
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function listForProject(int $projectId): array
    {
        if ($projectId <= 0) {
            return [];
        }
        $stmt = Database::pdo()->prepare(
            'SELECT ID, PROJECT_ID, ENTITY_TYPE, ENTITY_ID, NOTE, CREATED_BY, CREATED_AT
             FROM base_project_links
             WHERE PROJECT_ID = ?
             ORDER BY ENTITY_TYPE ASC, ID DESC'
        );
        $stmt->execute([$projectId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Projects linked to a given entity, filtered by viewer access.
     *
     * @return list<array{ID:int,NAME:string,CODE:string,STATUS:string,LINK_ID:int}>
     */
    public static function listProjectsForEntity(string $entityType, int $entityId, int $viewerId, bool $hasViewAll): array
    {
        $type = self::normalizeType($entityType);
        if ($type === '' || $entityId <= 0) {
            return [];
        }
        $stmt = Database::pdo()->prepare(
            'SELECT l.ID AS LINK_ID, p.*
             FROM base_project_links l
             INNER JOIN base_projects p ON p.ID = l.PROJECT_ID
             WHERE l.ENTITY_TYPE = ? AND l.ENTITY_ID = ?
             ORDER BY p.NAME ASC'
        );
        $stmt->execute([$type, $entityId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            if (!ProjectsRepository::canUserAccess($row, $viewerId, $hasViewAll)) {
                continue;
            }
            $out[] = [
                'ID' => (int)$row['ID'],
                'NAME' => (string)$row['NAME'],
                'CODE' => (string)$row['CODE'],
                'STATUS' => (string)$row['STATUS'],
                'LINK_ID' => (int)$row['LINK_ID'],
            ];
        }
        return $out;
    }

    public static function attach(int $projectId, string $entityType, int $entityId, int $actorUserId, string $note = ''): int
    {
        $type = self::normalizeType($entityType);
        if ($projectId <= 0 || $type === '' || $entityId <= 0) {
            throw new InvalidArgumentException(t('projects.err.link_invalid'));
        }
        $note = mb_substr(trim($note), 0, 255);
        $now = gmdate('Y-m-d H:i:s');
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO base_project_links (PROJECT_ID, ENTITY_TYPE, ENTITY_ID, NOTE, CREATED_BY, CREATED_AT)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE NOTE = IF(VALUES(NOTE) <> \'\', VALUES(NOTE), NOTE)'
        );
        $stmt->execute([$projectId, $type, $entityId, $note, $actorUserId, $now]);
        $id = (int)$pdo->lastInsertId();
        if ($id > 0) {
            return $id;
        }
        $q = $pdo->prepare('SELECT ID FROM base_project_links WHERE PROJECT_ID = ? AND ENTITY_TYPE = ? AND ENTITY_ID = ? LIMIT 1');
        $q->execute([$projectId, $type, $entityId]);
        return (int)$q->fetchColumn();
    }

    public static function detach(int $projectId, int $linkId): bool
    {
        if ($projectId <= 0 || $linkId <= 0) {
            return false;
        }
        $stmt = Database::pdo()->prepare('DELETE FROM base_project_links WHERE ID = ? AND PROJECT_ID = ?');
        $stmt->execute([$linkId, $projectId]);
        return $stmt->rowCount() > 0;
    }
}
