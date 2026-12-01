<?php
declare(strict_types=1);

/**
 * Knowledge base for employees.
 * - corporate items: EMPLOYEE_ID = 0, visible to an employee only through a binding row;
 * - personal items: EMPLOYEE_ID = owner, visible only to that employee (and to the director in the card UI).
 * Every search hit is labelled with its provenance (`scope`, `fact_marking`) so the runtime can
 * distinguish a curated company fact from a personal note or an external source.
 */
final class AiEmpKb
{
    public const REF_TYPES = ['none', 'news', 'url', 'file'];
    public const SCOPES = ['corporate', 'personal'];

    /**
     * @param array<string,mixed> $data
     * @return array{id:int}
     */
    public static function save(int $employeeId, array $data, string $scope, int $actorUserId, string $source, int $id = 0): array
    {
        if (!in_array($scope, self::SCOPES, true)) {
            throw new AiEmpException('scope_invalid', 400);
        }
        if ($scope === 'corporate' && $source === AiEmpSupport::SOURCE_AGENT) {
            throw new AiEmpException('kb_corporate_manager_only', 403);
        }
        $ownerId = $scope === 'corporate' ? 0 : $employeeId;
        $title = AiEmpSupport::str($data['title'] ?? '', 255);
        $content = AiEmpSupport::str($data['content_md'] ?? '', 0);
        $category = AiEmpSupport::str($data['category'] ?? '', 64);
        $url = AiEmpSupport::str($data['external_url'] ?? '', 500);
        $refType = AiEmpSupport::str($data['ref_type'] ?? 'none', 16);
        if (!in_array($refType, self::REF_TYPES, true)) {
            $refType = 'none';
        }
        $refId = AiEmpSupport::int($data['ref_id'] ?? 0, 0, PHP_INT_MAX, 0);
        $tags = AiEmpSupport::tags($data['tags'] ?? []);
        if ($title === '' || $content === '') {
            throw new AiEmpException('kb_title_content_required', 400);
        }
        AiEmpSecretGuard::assertClean([$title, $content, $url, implode(' ', $tags)]);
        $now = AiEmpSupport::now();
        $pdo = Database::pdo();
        if ($id > 0) {
            $st = $pdo->prepare('SELECT * FROM base_ai_emp_kb_items WHERE ID = ? LIMIT 1');
            $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                throw new AiEmpException('kb_not_found', 404);
            }
            $ownerId = (int)$row['EMPLOYEE_ID'];
            if ($ownerId === 0) {
                // Corporate items are edited by managers only (no binding needed for that).
                if ($source === AiEmpSupport::SOURCE_AGENT) {
                    throw new AiEmpException('kb_corporate_manager_only', 403);
                }
            } elseif ($ownerId !== $employeeId) {
                throw new AiEmpException('kb_not_found', 404);
            }
            $version = (int)$row['VERSION'] + 1;
            $pdo->prepare(
                'UPDATE base_ai_emp_kb_items SET CATEGORY = ?, TITLE = ?, TAGS_JSON = ?, TAGS_TEXT = ?, CONTENT_MD = ?,
                        EXTERNAL_URL = ?, REF_TYPE = ?, REF_ID = ?, VERSION = ?, UPDATED_AT = ? WHERE ID = ?'
            )->execute([$category, $title, AiEmpSupport::json($tags), AiEmpSupport::tagsText($tags), $content,
                $url, $refType, $refId, $version, $now, $id]);
            AiEmpRevisions::record($ownerId, 'kb', $id, $version, $content, ['title' => $title], $actorUserId, $source, 'update');
            return ['id' => $id];
        }
        $pdo->prepare(
            'INSERT INTO base_ai_emp_kb_items
             (EMPLOYEE_ID, CATEGORY, TITLE, TAGS_JSON, TAGS_TEXT, CONTENT_MD, EXTERNAL_URL, REF_TYPE, REF_ID,
              VERSION, ENABLED, CREATED_AT, UPDATED_AT)
             VALUES (?,?,?,?,?,?,?,?,?,1,1,?,?)'
        )->execute([$ownerId, $category, $title, AiEmpSupport::json($tags), AiEmpSupport::tagsText($tags), $content,
            $url, $refType, $refId, $now, $now]);
        $newId = (int)$pdo->lastInsertId();
        AiEmpRevisions::record($ownerId, 'kb', $newId, 1, $content, ['title' => $title], $actorUserId, $source, 'create');
        return ['id' => $newId];
    }

    /** Visible item: own personal, or corporate bound to this employee. @return array<string,mixed>|null */
    public static function find(int $employeeId, int $id): ?array
    {
        if ($id < 1) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT k.* FROM base_ai_emp_kb_items k
             WHERE k.ID = ? AND (k.EMPLOYEE_ID = ? OR (k.EMPLOYEE_ID = 0 AND EXISTS (
                SELECT 1 FROM base_ai_emp_kb_bindings b WHERE b.KB_ITEM_ID = k.ID AND b.EMPLOYEE_ID = ?)))
             LIMIT 1'
        );
        $st->execute([$id, $employeeId, $employeeId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::decorate($row) : null;
    }

    /**
     * Full-text search across visible enabled items.
     *
     * @return list<array<string,mixed>>
     */
    public static function search(int $employeeId, string $q, string $scope = '', int $limit = 10): array
    {
        if (!Database::tableExists('base_ai_emp_kb_items')) {
            return [];
        }
        $q = AiEmpSupport::str($q, 200);
        $limit = AiEmpSupport::int($limit, 1, 50, 10);
        $visible = '(k.EMPLOYEE_ID = ? OR (k.EMPLOYEE_ID = 0 AND EXISTS (
            SELECT 1 FROM base_ai_emp_kb_bindings b WHERE b.KB_ITEM_ID = k.ID AND b.EMPLOYEE_ID = ?)))';
        $where = [$visible, 'k.ENABLED = 1'];
        $params = [$employeeId, $employeeId];
        if ($scope === 'corporate') {
            $where[] = 'k.EMPLOYEE_ID = 0';
        } elseif ($scope === 'personal') {
            $where[] = 'k.EMPLOYEE_ID = ?';
            $params[] = $employeeId;
        }
        $cols = 'k.ID, k.EMPLOYEE_ID, k.CATEGORY, k.TITLE, k.TAGS_TEXT, k.CONTENT_MD, k.EXTERNAL_URL, k.REF_TYPE, k.REF_ID, k.VERSION, k.UPDATED_AT';
        if ($q !== '' && mb_strlen($q, 'UTF-8') >= 3) {
            try {
                $sql = "SELECT $cols FROM base_ai_emp_kb_items k WHERE " . implode(' AND ', $where)
                    . " AND MATCH(k.TITLE, k.CATEGORY, k.TAGS_TEXT, k.CONTENT_MD) AGAINST (? IN NATURAL LANGUAGE MODE)
                        ORDER BY MATCH(k.TITLE, k.CATEGORY, k.TAGS_TEXT, k.CONTENT_MD) AGAINST (? IN NATURAL LANGUAGE MODE) DESC
                        LIMIT $limit";
                $st = Database::pdo()->prepare($sql);
                $st->execute(array_merge($params, [$q, $q]));
                return self::decorateList($st->fetchAll(PDO::FETCH_ASSOC) ?: []);
            } catch (Throwable $e) {
                // fall through to LIKE
            }
        }
        if ($q !== '') {
            $where[] = '(k.TITLE LIKE ? OR k.CONTENT_MD LIKE ? OR k.TAGS_TEXT LIKE ? OR k.CATEGORY LIKE ?)';
            $like = '%' . AiEmpSupport::likeEscape($q) . '%';
            array_push($params, $like, $like, $like, $like);
        }
        $st = Database::pdo()->prepare(
            "SELECT $cols FROM base_ai_emp_kb_items k WHERE " . implode(' AND ', $where) . " ORDER BY k.UPDATED_AT DESC LIMIT $limit"
        );
        $st->execute($params);
        return self::decorateList($st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** Manager lists all items of one scope (corporate catalogue or one employee's personal KB). @return list<array<string,mixed>> */
    public static function listScope(string $scope, int $employeeId = 0, int $limit = 100): array
    {
        $owner = $scope === 'corporate' ? 0 : $employeeId;
        $st = Database::pdo()->prepare(
            'SELECT ID, EMPLOYEE_ID, CATEGORY, TITLE, TAGS_TEXT, REF_TYPE, REF_ID, EXTERNAL_URL, VERSION, ENABLED, UPDATED_AT
             FROM base_ai_emp_kb_items WHERE EMPLOYEE_ID = ? ORDER BY UPDATED_AT DESC LIMIT ' . AiEmpSupport::int($limit, 1, 500, 100)
        );
        $st->execute([$owner]);
        return self::decorateList($st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** Manager binds a corporate item to employees (empty array removes all bindings for the item). @param list<int> $employeeIds */
    public static function bind(int $kbItemId, array $employeeIds): void
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT EMPLOYEE_ID FROM base_ai_emp_kb_items WHERE ID = ? LIMIT 1');
        $st->execute([$kbItemId]);
        $owner = $st->fetchColumn();
        if ($owner === false || (int)$owner !== 0) {
            // Only corporate items can be bound; personal items stay private.
            throw new AiEmpException('kb_not_corporate', 400);
        }
        $pdo->prepare('DELETE FROM base_ai_emp_kb_bindings WHERE KB_ITEM_ID = ?')->execute([$kbItemId]);
        $ins = $pdo->prepare('INSERT IGNORE INTO base_ai_emp_kb_bindings (KB_ITEM_ID, EMPLOYEE_ID, CREATED_AT) VALUES (?,?,?)');
        $now = AiEmpSupport::now();
        foreach (array_unique(array_map('intval', $employeeIds)) as $eid) {
            if ($eid > 0) {
                $ins->execute([$kbItemId, $eid, $now]);
            }
        }
    }

    /** Add or remove one employee's binding to a corporate item (manager card action). */
    public static function setBinding(int $kbItemId, int $employeeId, bool $bound): void
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT EMPLOYEE_ID FROM base_ai_emp_kb_items WHERE ID = ? LIMIT 1');
        $st->execute([$kbItemId]);
        $owner = $st->fetchColumn();
        if ($owner === false || (int)$owner !== 0) {
            throw new AiEmpException('kb_not_corporate', 400);
        }
        if ($bound) {
            $pdo->prepare('INSERT IGNORE INTO base_ai_emp_kb_bindings (KB_ITEM_ID, EMPLOYEE_ID, CREATED_AT) VALUES (?,?,?)')
                ->execute([$kbItemId, $employeeId, AiEmpSupport::now()]);
        } else {
            $pdo->prepare('DELETE FROM base_ai_emp_kb_bindings WHERE KB_ITEM_ID = ? AND EMPLOYEE_ID = ?')
                ->execute([$kbItemId, $employeeId]);
        }
    }

    public static function setEnabled(int $kbItemId, bool $enabled): void
    {
        Database::pdo()->prepare('UPDATE base_ai_emp_kb_items SET ENABLED = ?, UPDATED_AT = ? WHERE ID = ?')
            ->execute([$enabled ? 1 : 0, AiEmpSupport::now(), $kbItemId]);
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function decorate(array $row): array
    {
        $corporate = (int)$row['EMPLOYEE_ID'] === 0;
        $row['scope'] = $corporate ? 'corporate' : 'personal';
        // Corporate items are curated company facts; personal notes are unverified by default.
        $row['fact_marking'] = $corporate ? 'corporate_curated' : 'personal_note';
        return $row;
    }

    /** @param list<array<string,mixed>> $rows @return list<array<string,mixed>> */
    private static function decorateList(array $rows): array
    {
        foreach ($rows as &$r) {
            if (array_key_exists('CONTENT_MD', $r)) {
                $r['CONTENT_MD'] = mb_substr((string)$r['CONTENT_MD'], 0, 1500, 'UTF-8');
            }
            $corporate = (int)($r['EMPLOYEE_ID'] ?? 0) === 0;
            $r['scope'] = $corporate ? 'corporate' : 'personal';
            $r['fact_marking'] = $corporate ? 'corporate_curated' : 'personal_note';
        }
        unset($r);
        return $rows;
    }
}
