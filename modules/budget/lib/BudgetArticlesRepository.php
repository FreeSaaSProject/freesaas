<?php
declare(strict_types=1);

/**
 * Budget articles: one article = one ledger move type with its subtree. Kind, sheet section, behavior
 * (var keeps its share of revenue, fixed holds its monthly sum), marketing flag and scope
 * (network = planned on the network level only).
 */
final class BudgetArticlesRepository
{
    private const TABLE = 'base_budget_articles';

    private static string $lastFlash = '';

    public static function tableReady(): bool
    {
        return Database::tableExists(self::TABLE);
    }

    /** @return list<array<string,mixed>> */
    public static function listAll(bool $enabledOnly = false): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $sql = 'SELECT ' . self::columns() . ' FROM ' . self::TABLE;
        if ($enabledOnly) {
            $sql .= ' WHERE ENABLED > 0';
        }
        $sql .= ' ORDER BY SORT ASC, NAME ASC';
        $items = [];
        foreach (Database::pdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $items[] = self::cast($row);
        }
        return $items;
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT ' . self::columns() . ' FROM ' . self::TABLE . ' WHERE ID = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::cast($row) : null;
    }

    /**
     * Create or update an article. Keys: code, name, kind, section, type_id, behavior, flag_mkt, scope, sort, enabled.
     * On update an absent behavior / section / scope keeps the stored value.
     *
     * @param array<string,mixed> $post
     * @param array{context?:string} $opts
     */
    public static function save(?int $id, array $post, array $opts = []): int
    {
        if (!self::tableReady()) {
            throw new RuntimeException(t('budget.err.no_table'));
        }
        self::$lastFlash = '';
        $code = strtoupper(trim((string)($post['code'] ?? '')));
        $name = trim((string)($post['name'] ?? ''));
        if ($code === '' || $name === '') {
            throw new InvalidArgumentException(t('budget.articles.err.required'));
        }
        $code = mb_substr($code, 0, 32);
        $name = mb_substr($name, 0, 160);
        $prev = ($id !== null && $id > 0) ? self::find($id) : null;
        if ($id !== null && $id > 0 && $prev === null) {
            throw new InvalidArgumentException(t('budget.articles.err.not_found'));
        }
        $kind = trim((string)($post['kind'] ?? 'opex'));
        if (!in_array($kind, self::kinds(), true)) {
            $kind = 'opex';
        }
        $behavior = array_key_exists('behavior', $post) ? (string)$post['behavior'] : (string)($prev['behavior'] ?? 'var');
        if (!in_array($behavior, self::behaviors(), true)) {
            $behavior = 'var';
        }
        $section = array_key_exists('section', $post) ? trim((string)$post['section']) : (string)($prev['section'] ?? '');
        if (!in_array($section, self::sections(), true)) {
            $section = self::defaultSection($kind, $behavior);
        }
        $scope = array_key_exists('scope', $post) ? trim((string)$post['scope']) : (string)($prev['scope'] ?? 'any');
        if (!in_array($scope, self::scopes(), true)) {
            $scope = 'any';
        }
        $flagMkt = !empty($post['flag_mkt']) || ($kind === 'mkt' && !array_key_exists('flag_mkt', $post)) ? 1 : 0;
        $typeId = max(0, (int)($post['type_id'] ?? 0));
        $sort = (int)($post['sort'] ?? 100);
        $enabled = !empty($post['enabled']) ? 1 : 0;

        $pdo = Database::pdo();
        $dup = $pdo->prepare('SELECT ID FROM ' . self::TABLE . ' WHERE CODE = ? AND ID <> ? LIMIT 1');
        $dup->execute([$code, (int)($id ?? 0)]);
        if ((int)$dup->fetchColumn() > 0) {
            throw new InvalidArgumentException(t('budget.articles.err.code_taken', ['code' => $code]));
        }

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $now = time();
            if ($prev !== null) {
                $articleId = (int)$prev['id'];
                $pdo->prepare(
                    'UPDATE ' . self::TABLE . ' SET CODE=?, NAME=?, KIND=?, SECTION=?, BEHAVIOR=?, ID_TYPE=?, FLAG_MKT=?,
                     SCOPE=?, SORT=?, ENABLED=?, DT_UPDATE=? WHERE ID=?'
                )->execute([$code, $name, $kind, $section, $behavior, $typeId, $flagMkt, $scope, $sort, $enabled, $now, $articleId]);
            } else {
                $pdo->prepare(
                    'INSERT INTO ' . self::TABLE . ' (CODE, NAME, KIND, SECTION, BEHAVIOR, ID_TYPE, FLAG_MKT, SCOPE, SORT, ENABLED, DT_UPDATE)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?)'
                )->execute([$code, $name, $kind, $section, $behavior, $typeId, $flagMkt, $scope, $sort, $enabled, $now]);
                $articleId = (int)$pdo->lastInsertId();
            }
            $row = self::find($articleId);
            $payload = EventBus::emit('budget.article.saved', [
                'article' => $row,
                'previous' => $prev,
                'post' => $post,
                'context' => (string)($opts['context'] ?? 'ui'),
                'error' => '',
                'flash' => '',
            ]);
            $payload = is_array($payload) ? $payload : [];
            $error = trim((string)($payload['error'] ?? ''));
            if ($error !== '') {
                throw new InvalidArgumentException($error);
            }
            if ($ownTx) {
                $pdo->commit();
            }
            self::$lastFlash = trim((string)($payload['flash'] ?? ''));
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return $articleId;
    }

    /** Flash text a `budget.article.saved` subscriber returned for the last save() ('' when none). */
    public static function lastFlash(): string
    {
        return self::$lastFlash;
    }

    /**
     * Where an article is used in the month plans: plan lines, months (any level), and the part that lies in
     * locked (past) months, which is history.
     *
     * @return array{lines:int,months:int,months_list:list<string>,locked_lines:int,locked_months:list<string>}
     */
    public static function usage(int $id): array
    {
        $all = self::usageAll($id);
        return $all[$id] ?? self::emptyUsage();
    }

    /**
     * Usage of every article that has plan lines (one query), or of one article.
     *
     * @return array<int,array{lines:int,months:int,months_list:list<string>,locked_lines:int,locked_months:list<string>}>
     */
    public static function usageAll(?int $onlyId = null): array
    {
        if (!self::tableReady() || !Database::tableExists('base_budget_plan_lines') || !Database::tableExists('base_budget_plans')) {
            return [];
        }
        $sql = 'SELECT l.ID_ARTICLE AS aid, p.PERIOD_YM AS ym, p.ID_BRANCH AS branch, COUNT(*) AS n
                FROM base_budget_plan_lines l LEFT JOIN base_budget_plans p ON p.ID = l.ID_PLAN';
        $params = [];
        if ($onlyId !== null) {
            $sql .= ' WHERE l.ID_ARTICLE = ?';
            $params[] = $onlyId;
        }
        $st = Database::pdo()->prepare($sql . ' GROUP BY l.ID_ARTICLE, p.PERIOD_YM, p.ID_BRANCH');
        $st->execute($params);
        $out = [];
        $locked = [];
        $now = time();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $aid = (int)$row['aid'];
            $n = (int)$row['n'];
            $ym = (string)($row['ym'] ?? '');
            $u = $out[$aid] ?? self::emptyUsage();
            $u['lines'] += $n;
            if ($ym !== '') {
                if (!in_array($ym, $u['months_list'], true)) {
                    $u['months_list'][] = $ym;
                }
                // a plan month of a branch level is locked once it is over (BudgetPlan::STATE_PAST)
                if (BudgetPlan::state($ym, $now, (int)($row['branch'] ?? 0)) === BudgetPlan::STATE_PAST) {
                    $u['locked_lines'] += $n;
                    if (!in_array($ym, $u['locked_months'], true)) {
                        $u['locked_months'][] = $ym;
                    }
                }
            }
            $out[$aid] = $u;
        }
        foreach ($out as $aid => $u) {
            sort($u['months_list']);
            sort($u['locked_months']);
            $u['months'] = count($u['months_list']);
            $out[$aid] = $u;
        }
        return $out;
    }

    /**
     * Why an article cannot be deleted ('' when it can): its lines in locked (past) plan months are history, deleting
     * would rewrite it — the article can only be disabled.
     */
    public static function deleteBlockReason(int $id): string
    {
        $u = self::usage($id);
        if ($u['locked_lines'] < 1) {
            return '';
        }
        $months = $u['locked_months'];
        $shown = implode(', ', array_slice($months, -6)) . (count($months) > 6 ? ', …' : '');
        return t('budget.articles.err.in_history', ['n' => (string)count($months), 'months' => $shown]);
    }

    /**
     * Delete an article with its plan lines (plan revisions keep their JSON as history; nothing else is recalculated).
     * Refused for an unknown id, for an article that has lines in locked (past) months, and when a
     * `budget.article.deleted` subscriber answers with `error` (the deletion is then rolled back).
     *
     * @param array{context?:string} $opts
     * @return array{article:array<string,mixed>,usage:array<string,mixed>}
     */
    public static function delete(int $id, array $opts = []): array
    {
        if (!self::tableReady()) {
            throw new RuntimeException(t('budget.err.no_table'));
        }
        $article = self::find($id);
        if ($article === null) {
            throw new InvalidArgumentException(t('budget.articles.err.not_found'));
        }
        $reason = self::deleteBlockReason($id);
        if ($reason !== '') {
            throw new InvalidArgumentException($reason);
        }
        $usage = self::usage($id);
        $pdo = Database::pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            if (Database::tableExists('base_budget_plan_lines')) {
                $pdo->prepare('DELETE FROM base_budget_plan_lines WHERE ID_ARTICLE = ?')->execute([$id]);
            }
            $pdo->prepare('DELETE FROM ' . self::TABLE . ' WHERE ID = ?')->execute([$id]);
            $payload = EventBus::emit('budget.article.deleted', [
                'article' => $article,
                'usage' => $usage,
                'context' => (string)($opts['context'] ?? 'ui'),
                'error' => '',
            ]);
            $error = is_array($payload) ? trim((string)($payload['error'] ?? '')) : '';
            if ($error !== '') {
                throw new InvalidArgumentException($error);
            }
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['article' => $article, 'usage' => $usage];
    }

    /**
     * Delete for the UI and the agent surfaces: checks the blockers of `core.bulk.check_item` (list `budget_articles`),
     * then delete(). Never throws.
     *
     * @param array{context?:string} $opts
     * @return array<string,mixed> ok, http, id, + article/usage on success; error (+ alternative=disable, usage) otherwise
     */
    public static function tryDelete(int $id, array $opts = []): array
    {
        $out = ['ok' => false, 'id' => $id, 'http' => 400];
        if ($id < 1 || self::find($id) === null) {
            return ['error' => t('budget.articles.err.not_found'), 'http' => 404] + $out;
        }
        $history = self::deleteBlockReason($id);
        $blocked = $history !== '' ? $history : BulkActions::checkItem('budget_articles', 'delete', $id);
        if ($blocked !== '') {
            return [
                'error' => $blocked,
                'http' => 409,
                'usage' => self::usage($id),
            ] + ($history !== '' ? ['alternative' => 'disable'] : []) + $out;
        }
        try {
            $done = self::delete($id, $opts);
        } catch (Throwable $e) {
            return ['error' => $e->getMessage(), 'http' => $e instanceof InvalidArgumentException ? 409 : 500] + $out;
        }
        return ['ok' => true, 'http' => 200, 'action' => 'delete', 'article' => $done['article'], 'usage' => $done['usage']] + $out;
    }

    /** @return array{lines:int,months:int,months_list:list<string>,locked_lines:int,locked_months:list<string>} */
    private static function emptyUsage(): array
    {
        return ['lines' => 0, 'months' => 0, 'months_list' => [], 'locked_lines' => 0, 'locked_months' => []];
    }

    /** @return list<string> */
    public static function behaviors(): array
    {
        return ['var', 'fixed'];
    }

    /** var = grows with revenue (keeps its share), fixed = holds its monthly sum. */
    public static function setBehavior(int $id, string $behavior): void
    {
        if ($id < 1 || !self::tableReady()) {
            return;
        }
        $behavior = in_array($behavior, self::behaviors(), true) ? $behavior : 'var';
        Database::pdo()->prepare('UPDATE ' . self::TABLE . ' SET BEHAVIOR = ?, DT_UPDATE = ? WHERE ID = ?')
            ->execute([$behavior, time(), $id]);
    }

    /** @return list<string> own = owner draw (profit withdrawal) */
    public static function kinds(): array
    {
        return ['opex', 'capex', 'fot', 'mkt', 'rev', 'own', 'other'];
    }

    /** @return list<string> sheet sections, top to bottom */
    public static function sections(): array
    {
        return ['revenue', 'variable', 'fixed', 'below'];
    }

    /** @return list<string> */
    public static function scopes(): array
    {
        return ['any', 'network'];
    }

    /** Section of an article without an explicit one. */
    public static function defaultSection(string $kind, string $behavior): string
    {
        if ($kind === 'rev') {
            return 'revenue';
        }
        if ($kind === 'capex' || $kind === 'own') {
            return 'below';
        }
        return $behavior === 'var' ? 'variable' : 'fixed';
    }

    private static function columns(): string
    {
        return 'ID AS id, CODE AS code, NAME AS name, KIND AS kind, SECTION AS section, BEHAVIOR AS behavior, '
            . 'ID_TYPE AS type_id, FLAG_MKT AS flag_mkt, SCOPE AS scope, SORT AS sort, ENABLED AS enabled, DT_UPDATE AS dt_update';
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function cast(array $row): array
    {
        $row['id'] = (int)($row['id'] ?? 0);
        $row['type_id'] = (int)($row['type_id'] ?? 0);
        $row['sort'] = (int)($row['sort'] ?? 0);
        $row['enabled'] = (int)($row['enabled'] ?? 0);
        $row['code'] = (string)($row['code'] ?? '');
        $row['name'] = (string)($row['name'] ?? '');
        $row['kind'] = (string)($row['kind'] ?? '');
        $row['behavior'] = in_array((string)($row['behavior'] ?? ''), self::behaviors(), true) ? (string)$row['behavior'] : 'var';
        $section = (string)($row['section'] ?? '');
        $row['section'] = in_array($section, self::sections(), true) ? $section : self::defaultSection($row['kind'], $row['behavior']);
        $row['flag_mkt'] = (int)($row['flag_mkt'] ?? 0) > 0 ? 1 : 0;
        $row['scope'] = (string)($row['scope'] ?? '') === 'network' ? 'network' : 'any';
        $row['dt_update'] = (int)($row['dt_update'] ?? 0);
        return $row;
    }
}
