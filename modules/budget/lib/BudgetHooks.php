<?php
declare(strict_types=1);

/** EventBus subscriptions of the budget module. */
final class BudgetHooks
{
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        EventBus::on('ledger.moves.badges', static function ($payload) {
            return BudgetHooks::onLedgerBadges($payload);
        });
        EventBus::on('core.bulk.check_item', static function ($payload) {
            return BudgetHooks::onBulkCheck($payload);
        });
    }

    /**
     * An article with lines in locked (past) plan months cannot be deleted (history) — only disabled.
     *
     * @param mixed $payload
     * @return mixed
     */
    public static function onBulkCheck($payload)
    {
        if (!is_array($payload) || !empty($payload['blocked'])) {
            return $payload;
        }
        if ((string)($payload['list_id'] ?? '') !== 'budget_articles' || (string)($payload['action'] ?? '') !== 'delete') {
            return $payload;
        }
        $id = (int)($payload['id'] ?? 0);
        if (BudgetArticlesRepository::find($id) === null) {
            $payload['blocked'] = true;
            $payload['reason'] = t('budget.articles.err.not_found');
            return $payload;
        }
        $reason = BudgetArticlesRepository::deleteBlockReason($id);
        if ($reason !== '') {
            $payload['blocked'] = true;
            $payload['reason'] = $reason;
        }
        return $payload;
    }

    /**
     * Ledger moves list: a badge with the budget article code next to a DPS whose type belongs to an article.
     *
     * @param mixed $payload
     * @return mixed
     */
    public static function onLedgerBadges($payload)
    {
        if (!is_array($payload) || !Auth::can('budget.view')) {
            return $payload;
        }
        $ids = is_array($payload['ids'] ?? null) ? $payload['ids'] : [];
        if ($ids === [] || !BudgetArticlesRepository::tableReady()) {
            return $payload;
        }
        $typeByMove = is_array($payload['type_by_move'] ?? null) ? $payload['type_by_move'] : [];
        $articles = [];
        foreach (BudgetArticlesRepository::listAll(true) as $a) {
            if ((int)($a['type_id'] ?? 0) > 0) {
                $articles[] = $a;
            }
        }
        if ($articles === []) {
            return $payload;
        }
        /** @var array<int,array{code:string,name:string}> $byType */
        $byType = [];
        // the article's own type first, then the descendants it rolls up (an own article of a child type wins)
        foreach ($articles as $a) {
            $byType[(int)$a['type_id']] = ['code' => (string)$a['code'], 'name' => (string)$a['name']];
        }
        foreach ($articles as $a) {
            foreach (BudgetFact::typeSubtree((int)$a['type_id']) as $tid) {
                if (!isset($byType[(int)$tid])) {
                    $byType[(int)$tid] = ['code' => (string)$a['code'], 'name' => (string)$a['name']];
                }
            }
        }
        $byId = is_array($payload['by_id'] ?? null) ? $payload['by_id'] : [];
        foreach ($ids as $mid) {
            $mid = (int)$mid;
            $tid = (int)($typeByMove[$mid] ?? 0);
            if ($tid > 0 && isset($byType[$tid])) {
                $prev = (string)($byId[$mid] ?? '');
                $byId[$mid] = trim(
                    $prev . ' <span class="badge" title="' . e($byType[$tid]['name']) . '">' . e($byType[$tid]['code']) . '</span>'
                );
            }
        }
        $payload['by_id'] = $byId;
        return $payload;
    }
}
