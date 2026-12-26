<?php
declare(strict_types=1);

/**
 * Root-poll template scopes: company | project.
 * Unscoped polls are «general» and always appear in context pickers.
 */
final class PollScopesRepository
{
    public const TYPE_COMPANY = 'company';
    public const TYPE_PROJECT = 'project';

    public static function tableReady(): bool
    {
        return Database::tableExists('base_poll_scopes');
    }

    /** @return list<string> */
    public static function types(): array
    {
        return [self::TYPE_COMPANY, self::TYPE_PROJECT];
    }

    public static function normalizeType(string $type): string
    {
        $t = strtolower(trim($type));
        return in_array($t, self::types(), true) ? $t : '';
    }

    /** @return list<array{id:int,poll_id:int,scope_type:string,scope_id:int,created_at:int,created_by:int}> */
    public static function forPoll(int $pollId): array
    {
        if ($pollId < 1 || !self::tableReady()) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, POLL_ID AS poll_id, SCOPE_TYPE AS scope_type, SCOPE_ID AS scope_id,
                    CREATED_AT AS created_at, CREATED_BY AS created_by
             FROM base_poll_scopes WHERE POLL_ID = ? ORDER BY SCOPE_TYPE ASC, SCOPE_ID ASC'
        );
        $st->execute([$pollId]);

        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function attach(int $pollId, string $type, int $scopeId, int $userId = 0): int
    {
        $type = self::normalizeType($type);
        if ($pollId < 1 || $type === '' || $scopeId < 1) {
            throw new InvalidArgumentException(t('polls.scopes.err.invalid'));
        }
        self::assertRootPoll($pollId);
        self::assertScopeExists($type, $scopeId);
        if (!self::tableReady()) {
            throw new RuntimeException(t('polls.scopes.err.schema'));
        }
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            'SELECT ID FROM base_poll_scopes WHERE POLL_ID = ? AND SCOPE_TYPE = ? AND SCOPE_ID = ? LIMIT 1'
        );
        $st->execute([$pollId, $type, $scopeId]);
        $existing = (int)$st->fetchColumn();
        if ($existing > 0) {
            return $existing;
        }
        $pdo->prepare(
            'INSERT INTO base_poll_scopes (POLL_ID, SCOPE_TYPE, SCOPE_ID, CREATED_AT, CREATED_BY) VALUES (?,?,?,?,?)'
        )->execute([$pollId, $type, $scopeId, time(), max(0, $userId)]);

        return (int)$pdo->lastInsertId();
    }

    public static function detach(int $pollId, int $linkId): void
    {
        if ($pollId < 1 || $linkId < 1 || !self::tableReady()) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_poll_scopes WHERE ID = ? AND POLL_ID = ?')->execute([$linkId, $pollId]);
    }

    /**
     * Root poll names visible in a CRM/project context.
     * General (no scopes) + polls matching any provided company/project id.
     *
     * @param array{company_ids?:list<int>,project_ids?:list<int>} $ctx
     * @return array<int,string>
     */
    public static function rootNamesForContext(array $ctx, bool $enabledOnly = true): array
    {
        $all = PollsRepository::rootNames($enabledOnly);
        if ($all === [] || !self::tableReady()) {
            return $all;
        }
        $companyIds = self::idList($ctx['company_ids'] ?? []);
        $projectIds = self::idList($ctx['project_ids'] ?? []);

        $scopedPollIds = [];
        $st = Database::pdo()->query('SELECT DISTINCT POLL_ID FROM base_poll_scopes');
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $pid) {
            $scopedPollIds[(int)$pid] = true;
        }

        $matched = [];
        if ($companyIds !== []) {
            $in = implode(',', array_fill(0, count($companyIds), '?'));
            $q = Database::pdo()->prepare(
                "SELECT DISTINCT POLL_ID FROM base_poll_scopes WHERE SCOPE_TYPE = ? AND SCOPE_ID IN ($in)"
            );
            $q->execute(array_merge([self::TYPE_COMPANY], $companyIds));
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) ?: [] as $pid) {
                $matched[(int)$pid] = true;
            }
        }
        if ($projectIds !== []) {
            $in = implode(',', array_fill(0, count($projectIds), '?'));
            $q = Database::pdo()->prepare(
                "SELECT DISTINCT POLL_ID FROM base_poll_scopes WHERE SCOPE_TYPE = ? AND SCOPE_ID IN ($in)"
            );
            $q->execute(array_merge([self::TYPE_PROJECT], $projectIds));
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) ?: [] as $pid) {
                $matched[(int)$pid] = true;
            }
        }

        $out = [];
        foreach ($all as $id => $name) {
            if (!isset($scopedPollIds[$id]) || isset($matched[$id])) {
                $out[$id] = $name;
            }
        }

        return $out;
    }

    /**
     * Labels for UI: resolve company/project names when modules are present.
     *
     * @return list<array{id:int,scope_type:string,scope_id:int,label:string}>
     */
    public static function forPollLabeled(int $pollId): array
    {
        $rows = self::forPoll($pollId);
        $companyIds = [];
        $projectIds = [];
        foreach ($rows as $r) {
            if ($r['scope_type'] === self::TYPE_COMPANY) {
                $companyIds[] = (int)$r['scope_id'];
            } elseif ($r['scope_type'] === self::TYPE_PROJECT) {
                $projectIds[] = (int)$r['scope_id'];
            }
        }
        $companyNames = self::companyNames($companyIds);
        $projectNames = self::projectNames($projectIds);
        $out = [];
        foreach ($rows as $r) {
            $sid = (int)$r['scope_id'];
            $label = '#' . $sid;
            if ($r['scope_type'] === self::TYPE_COMPANY) {
                $label = $companyNames[$sid] ?? $label;
            } elseif ($r['scope_type'] === self::TYPE_PROJECT) {
                $label = $projectNames[$sid] ?? $label;
            }
            $out[] = [
                'id' => (int)$r['id'],
                'scope_type' => (string)$r['scope_type'],
                'scope_id' => $sid,
                'label' => $label,
            ];
        }

        return $out;
    }

    /** @return array<int,string> */
    public static function companyOptions(int $limit = 200): array
    {
        if (!ModuleManager::isEnabled('crm') || !class_exists('CrmCompaniesRepository', false)) {
            return [];
        }
        $res = CrmCompaniesRepository::list(['limit' => $limit, 'offset' => 0, 'q' => '']);
        $out = [];
        foreach ($res['items'] ?? [] as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id > 0) {
                $out[$id] = (string)($row['name'] ?? ('#' . $id));
            }
        }

        return $out;
    }

    /** @return array<int,string> */
    public static function projectOptions(int $limit = 200): array
    {
        if (!ModuleManager::isEnabled('projects') || !class_exists('ProjectsRepository', false)) {
            return [];
        }
        $viewer = (int)Auth::userId();
        $hasAll = Auth::can('projects.view_all') || Auth::capability('SUPERADMIN_ACCESS');
        $res = ProjectsRepository::listProjects(
            ['status' => 'active', 'limit' => $limit, 'offset' => 0],
            $viewer,
            $hasAll
        );
        $out = [];
        foreach ($res['rows'] ?? [] as $row) {
            $id = (int)($row['ID'] ?? 0);
            if ($id > 0 && !ProjectsRepository::isPersonal($row)) {
                $out[$id] = (string)($row['NAME'] ?? ('#' . $id));
            }
        }

        return $out;
    }

    private static function assertRootPoll(int $pollId): void
    {
        $row = PollsRepository::find($pollId);
        if ($row === null || (int)$row['pid'] !== 0 || (int)$row['el_type'] !== PollsRepository::EL_POLL) {
            throw new InvalidArgumentException(t('polls.scopes.err.not_root'));
        }
    }

    private static function assertScopeExists(string $type, int $scopeId): void
    {
        if ($type === self::TYPE_COMPANY) {
            if (!ModuleManager::isEnabled('crm') || !class_exists('CrmCompaniesRepository', false)) {
                throw new RuntimeException(t('polls.scopes.err.crm_off'));
            }
            if (CrmCompaniesRepository::find($scopeId) === null) {
                throw new InvalidArgumentException(t('polls.scopes.err.company'));
            }
            return;
        }
        if ($type === self::TYPE_PROJECT) {
            if (!ModuleManager::isEnabled('projects') || !class_exists('ProjectsRepository', false)) {
                throw new RuntimeException(t('polls.scopes.err.projects_off'));
            }
            $project = ProjectsRepository::find($scopeId);
            if ($project === null || ProjectsRepository::isPersonal($project)) {
                throw new InvalidArgumentException(t('polls.scopes.err.project'));
            }
        }
    }

    /** @param list<int>|mixed $raw @return list<int> */
    private static function idList($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $v) {
            $id = (int)$v;
            if ($id > 0) {
                $out[$id] = $id;
            }
        }

        return array_values($out);
    }

    /** @param list<int> $ids @return array<int,string> */
    private static function companyNames(array $ids): array
    {
        if ($ids === [] || !class_exists('CrmCompaniesRepository', false)) {
            return [];
        }
        $out = [];
        foreach ($ids as $id) {
            $row = CrmCompaniesRepository::find($id);
            if ($row !== null) {
                $out[$id] = (string)($row['name'] ?? ('#' . $id));
            }
        }

        return $out;
    }

    /** @param list<int> $ids @return array<int,string> */
    private static function projectNames(array $ids): array
    {
        if ($ids === [] || !class_exists('ProjectsRepository', false)) {
            return [];
        }
        $out = [];
        foreach ($ids as $id) {
            $row = ProjectsRepository::find($id);
            if ($row !== null) {
                $out[$id] = (string)($row['NAME'] ?? ('#' . $id));
            }
        }

        return $out;
    }
}
