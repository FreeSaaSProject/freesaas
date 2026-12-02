<?php
declare(strict_types=1);

/**
 * Skills: reusable procedures in the portable SKILL.md shape.
 * EMPLOYEE_ID = 0 means a shared skill (managed by directors only); otherwise a skill owned by one employee.
 * Skills are instructions, never permission grants: they cannot widen the employee's rights.
 */
final class AiEmpSkills
{
    private const SLUG_RE = '/^[a-z0-9][a-z0-9_-]{1,95}$/';

    /** @return list<array<string,mixed>> */
    public static function search(int $employeeId, string $q, int $limit = 20): array
    {
        if (!Database::tableExists('base_ai_emp_skills')) {
            return [];
        }
        $where = "(EMPLOYEE_ID = ? OR EMPLOYEE_ID = 0) AND STATUS = 'active'";
        $params = [$employeeId];
        $q = AiEmpSupport::str($q, 200);
        $order = 'EMPLOYEE_ID DESC, UPDATED_AT DESC';
        if ($q !== '' && mb_strlen($q, 'UTF-8') >= 3) {
            try {
                $sql = "SELECT ID, EMPLOYEE_ID, SLUG, TITLE, DESCRIPTION, VERSION, UPDATED_AT
                        FROM base_ai_emp_skills WHERE $where
                          AND MATCH(TITLE, DESCRIPTION, PURPOSE, BODY_MD) AGAINST (? IN NATURAL LANGUAGE MODE)
                        ORDER BY MATCH(TITLE, DESCRIPTION, PURPOSE, BODY_MD) AGAINST (? IN NATURAL LANGUAGE MODE) DESC
                        LIMIT " . AiEmpSupport::int($limit, 1, 100, 20);
                $st = Database::pdo()->prepare($sql);
                $st->execute([$employeeId, $q, $q]);
                return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } catch (Throwable $e) {
                // fall through to LIKE
            }
        }
        if ($q !== '') {
            $where .= ' AND (TITLE LIKE ? OR DESCRIPTION LIKE ? OR SLUG LIKE ?)';
            $like = '%' . AiEmpSupport::likeEscape($q) . '%';
            array_push($params, $like, $like, $like);
        }
        $st = Database::pdo()->prepare(
            "SELECT ID, EMPLOYEE_ID, SLUG, TITLE, DESCRIPTION, VERSION, UPDATED_AT
             FROM base_ai_emp_skills WHERE $where ORDER BY $order LIMIT " . AiEmpSupport::int($limit, 1, 100, 20)
        );
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<string,mixed>|null own or shared skill */
    public static function get(int $employeeId, int $id): ?array
    {
        if ($id < 1) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_ai_emp_skills WHERE ID = ? AND (EMPLOYEE_ID = ? OR EMPLOYEE_ID = 0) LIMIT 1'
        );
        $st->execute([$id, $employeeId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Create a skill. Agents create only own skills; shared (scope=shared) is manager-only.
     *
     * @param array<string,mixed> $data
     * @return array{id:int,slug:string}
     */
    public static function create(int $employeeId, array $data, int $actorUserId, string $source, bool $shared = false): array
    {
        if ($shared && $source === AiEmpSupport::SOURCE_AGENT) {
            throw new AiEmpException('shared_skill_manager_only', 403);
        }
        $ownerId = $shared ? 0 : $employeeId;
        $title = AiEmpSupport::str($data['title'] ?? '', 255);
        $slug = AiEmpSupport::str($data['slug'] ?? '', 96);
        if ($slug === '') {
            $slug = self::slugify($title !== '' ? $title : 'skill-' . bin2hex(random_bytes(3)));
        }
        if (!preg_match(self::SLUG_RE, $slug)) {
            throw new AiEmpException('slug_invalid', 400);
        }
        if (AiEmpKnowledgePack::isReservedSlug($slug)) {
            throw new AiEmpException('skill_slug_reserved', 403);
        }
        $body = AiEmpSupport::str($data['body_md'] ?? '', 0);
        $desc = AiEmpSupport::str($data['description'] ?? '', 500);
        $purpose = AiEmpSupport::str($data['purpose'] ?? '', 0);
        $when = AiEmpSupport::str($data['applies_when'] ?? '', 0);
        if ($title === '' || $body === '') {
            throw new AiEmpException('skill_title_body_required', 400);
        }
        AiEmpSecretGuard::assertClean([$title, $desc, $purpose, $when, $body]);
        $tools = array_values(array_filter(array_map('strval', (array)($data['required_tools'] ?? [])), 'strlen'));
        $now = AiEmpSupport::now();
        try {
            Database::pdo()->prepare(
                'INSERT INTO base_ai_emp_skills
                 (EMPLOYEE_ID, SLUG, TITLE, DESCRIPTION, PURPOSE, APPLIES_WHEN, REQUIRED_TOOLS_JSON, BODY_MD,
                  VERSION, SOURCE, STATUS, IS_LOCKED, CREATED_AT, UPDATED_AT)
                 VALUES (?,?,?,?,?,?,?,?,1,?,?,0,?,?)'
            )->execute([
                $ownerId, $slug, $title, $desc, $purpose, $when, AiEmpSupport::json($tools), $body,
                $source === AiEmpSupport::SOURCE_IMPORT ? 'import' : ($source === AiEmpSupport::SOURCE_AGENT ? 'agent' : 'manager'),
                'active', $now, $now,
            ]);
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'Duplicate')) {
                throw new AiEmpException('skill_slug_taken', 409);
            }
            throw $e;
        }
        $id = (int)Database::pdo()->lastInsertId();
        AiEmpRevisions::record($ownerId, 'skill', $id, 1, $body, ['slug' => $slug, 'title' => $title], $actorUserId, $source, 'create');
        return ['id' => $id, 'slug' => $slug];
    }

    /** @param array<string,mixed> $data */
    public static function update(int $employeeId, int $id, array $data, int $actorUserId, string $source): void
    {
        $row = self::get($employeeId, $id);
        if ($row === null) {
            throw new AiEmpException('skill_not_found', 404);
        }
        $shared = (int)$row['EMPLOYEE_ID'] === 0;
        if ($shared && $source === AiEmpSupport::SOURCE_AGENT) {
            throw new AiEmpException('shared_skill_manager_only', 403);
        }
        if ((int)$row['IS_LOCKED'] === 1 && $source === AiEmpSupport::SOURCE_AGENT) {
            throw new AiEmpException('skill_locked', 423);
        }
        $title = array_key_exists('title', $data) ? AiEmpSupport::str($data['title'], 255) : (string)$row['TITLE'];
        $desc = array_key_exists('description', $data) ? AiEmpSupport::str($data['description'], 500) : (string)$row['DESCRIPTION'];
        $purpose = array_key_exists('purpose', $data) ? AiEmpSupport::str($data['purpose'], 0) : (string)($row['PURPOSE'] ?? '');
        $when = array_key_exists('applies_when', $data) ? AiEmpSupport::str($data['applies_when'], 0) : (string)($row['APPLIES_WHEN'] ?? '');
        $body = array_key_exists('body_md', $data) ? AiEmpSupport::str($data['body_md'], 0) : (string)($row['BODY_MD'] ?? '');
        if ($title === '' || $body === '') {
            throw new AiEmpException('skill_title_body_required', 400);
        }
        AiEmpSecretGuard::assertClean([$title, $desc, $purpose, $when, $body]);
        $version = (int)$row['VERSION'] + 1;
        Database::pdo()->prepare(
            'UPDATE base_ai_emp_skills SET TITLE = ?, DESCRIPTION = ?, PURPOSE = ?, APPLIES_WHEN = ?, BODY_MD = ?,
                    VERSION = ?, UPDATED_AT = ? WHERE ID = ?'
        )->execute([$title, $desc, $purpose, $when, $body, $version, AiEmpSupport::now(), $id]);
        AiEmpRevisions::record((int)$row['EMPLOYEE_ID'], 'skill', $id, $version, $body, ['title' => $title], $actorUserId, $source, 'update');
        AiEmpJournal::add($employeeId, 'skill_updated', 'Skill updated', (string)$row['SLUG'] . ' v' . $version, '', 0, $actorUserId);
    }

    public static function setLocked(int $employeeId, int $id, bool $locked): void
    {
        $row = self::get($employeeId, $id);
        if ($row === null) {
            throw new AiEmpException('skill_not_found', 404);
        }
        Database::pdo()->prepare('UPDATE base_ai_emp_skills SET IS_LOCKED = ? WHERE ID = ?')->execute([$locked ? 1 : 0, $id]);
    }

    /** Rollback a skill body to an earlier version as a new version. */
    public static function rollback(int $employeeId, int $id, int $toVersion, int $actorUserId): void
    {
        $row = self::get($employeeId, $id);
        if ($row === null) {
            throw new AiEmpException('skill_not_found', 404);
        }
        $rev = AiEmpRevisions::find((int)$row['EMPLOYEE_ID'], 'skill', $id, $toVersion);
        if ($rev === null) {
            throw new AiEmpException('revision_not_found', 404);
        }
        $version = (int)$row['VERSION'] + 1;
        Database::pdo()->prepare('UPDATE base_ai_emp_skills SET BODY_MD = ?, VERSION = ?, UPDATED_AT = ? WHERE ID = ?')
            ->execute([(string)$rev['SNAPSHOT_MD'], $version, AiEmpSupport::now(), $id]);
        AiEmpRevisions::record((int)$row['EMPLOYEE_ID'], 'skill', $id, $version, (string)$rev['SNAPSHOT_MD'], [], $actorUserId,
            AiEmpSupport::SOURCE_MANAGER, 'rollback to v' . $toVersion);
    }

    /**
     * Parse a SKILL.md document (YAML-like front matter with name/description + Markdown body).
     *
     * @return array{slug:string,title:string,description:string,body_md:string,purpose:string,applies_when:string}
     */
    public static function parseSkillMd(string $text): array
    {
        $text = str_replace("\r\n", "\n", $text);
        $meta = [];
        $body = $text;
        if (preg_match('/^---\n(.*?)\n---\n?(.*)$/s', $text, $m)) {
            foreach (explode("\n", $m[1]) as $line) {
                if (preg_match('/^([a-zA-Z_][a-zA-Z0-9_-]*)\s*:\s*(.*)$/', trim($line), $kv)) {
                    $meta[strtolower($kv[1])] = trim($kv[2], " \t\"'");
                }
            }
            $body = $m[2];
        }
        $name = (string)($meta['name'] ?? '');
        $title = $name !== '' ? $name : (string)($meta['title'] ?? '');
        if ($title === '' && preg_match('/^#\s+(.+)$/m', $body, $h)) {
            $title = trim($h[1]);
        }
        return [
            'slug' => self::slugify($name !== '' ? $name : $title),
            'title' => AiEmpSupport::str($title, 255),
            'description' => AiEmpSupport::str((string)($meta['description'] ?? ''), 500),
            'body_md' => trim($body),
            'purpose' => AiEmpSupport::str((string)($meta['purpose'] ?? ''), 0),
            'applies_when' => AiEmpSupport::str((string)($meta['applies_when'] ?? ''), 0),
        ];
    }

    /** Export a skill to SKILL.md (no secrets: skill rows never store credentials). */
    public static function toSkillMd(array $row): string
    {
        $fm = [
            '---',
            'name: ' . (string)$row['SLUG'],
            'description: ' . str_replace(["\n", "\r"], ' ', (string)$row['DESCRIPTION']),
        ];
        if ((string)($row['APPLIES_WHEN'] ?? '') !== '') {
            $fm[] = 'applies_when: ' . str_replace(["\n", "\r"], ' ', (string)$row['APPLIES_WHEN']);
        }
        $fm[] = '---';
        return implode("\n", $fm) . "\n\n# " . (string)$row['TITLE'] . "\n\n" . (string)($row['BODY_MD'] ?? '') . "\n";
    }

    /** @return array{id:int,slug:string} */
    public static function importSkillMd(int $employeeId, string $text, int $actorUserId, string $source, bool $shared = false): array
    {
        $parsed = self::parseSkillMd($text);
        if ($parsed['body_md'] === '') {
            throw new AiEmpException('skill_title_body_required', 400);
        }
        if (AiEmpKnowledgePack::isReservedSlug((string)$parsed['slug'])) {
            throw new AiEmpException('skill_slug_reserved', 403);
        }
        return self::create($employeeId, $parsed, $actorUserId, AiEmpSupport::SOURCE_IMPORT, $shared);
    }

    public static function slugify(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');
        $map = ['а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e', 'ж' => 'zh', 'з' => 'z',
            'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r',
            'с' => 's', 'т' => 't', 'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'c', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch',
            'ъ' => '', 'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya'];
        $s = strtr($s, $map);
        $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
        $s = trim(substr($s, 0, 96), '-');
        return strlen($s) >= 2 ? $s : 'skill-' . bin2hex(random_bytes(3));
    }
}
