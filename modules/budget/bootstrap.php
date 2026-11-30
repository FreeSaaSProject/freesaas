<?php
declare(strict_types=1);

/**
 * Budget: articles over DPS types, month plans (% or amount) with revisions, analytics and scenarios,
 * break-even, plan/fact sheets by year / month / weeks, branches.
 */

require_once __DIR__ . '/lib/BudgetBranch.php';
require_once __DIR__ . '/lib/BudgetPeriods.php';
require_once __DIR__ . '/lib/BudgetSettings.php';
require_once __DIR__ . '/lib/BudgetFact.php';
require_once __DIR__ . '/lib/BudgetRevenue.php';
require_once __DIR__ . '/lib/BudgetArticlesRepository.php';
require_once __DIR__ . '/lib/BudgetPlan.php';
require_once __DIR__ . '/lib/BudgetAnalytics.php';
require_once __DIR__ . '/lib/BudgetScenarios.php';
require_once __DIR__ . '/lib/BudgetBreakEven.php';
require_once __DIR__ . '/lib/BudgetSheet.php';
require_once __DIR__ . '/lib/BudgetHistory.php';
require_once __DIR__ . '/lib/BudgetFactLinks.php';
require_once __DIR__ . '/lib/BudgetIncomeMetrics.php';
require_once __DIR__ . '/lib/BudgetIncomeFacts.php';
require_once __DIR__ . '/lib/BudgetIncomePlansRepository.php';
require_once __DIR__ . '/lib/BudgetIncomeAutofill.php';
require_once __DIR__ . '/lib/BudgetIncomeLink.php';
require_once __DIR__ . '/lib/BudgetIncomeAgent.php';
require_once __DIR__ . '/lib/BudgetHooks.php';
require_once __DIR__ . '/lib/BudgetAgentOps.php';

Assets::register('budget', [
    'css' => ['budget.css'],
    'js' => ['budget.js'],
]);

BudgetHooks::register();
BudgetAgentOps::register();

$pages = [
    '/budget' => ['permission' => 'budget.view', 'methods' => ['GET'], 'file' => 'sheet.php'],
    '/budget/be' => ['permission' => 'budget.view', 'methods' => ['GET'], 'file' => 'sheet.php'],
    '/budget/history' => ['permission' => 'budget.view', 'methods' => ['GET'], 'file' => 'history.php'],
    '/budget/analytics' => ['permission' => 'budget.view', 'methods' => ['GET'], 'file' => 'analytics.php'],
    // writes (POST) also need budget.edit — checked by the page
    '/budget/income' => ['permission' => 'budget.view', 'methods' => ['GET', 'POST'], 'file' => 'income.php'],
    '/budget/plan/edit' => ['permission' => 'budget.edit', 'methods' => ['GET', 'POST'], 'file' => 'plan_edit.php'],
    '/budget/articles' => ['permission' => 'budget.view', 'methods' => ['GET'], 'file' => 'articles_list.php'],
    '/budget/articles/new' => ['permission' => 'budget.edit', 'methods' => ['GET', 'POST'], 'file' => 'articles_edit.php'],
    '/budget/articles/{id}/edit' => ['permission' => 'budget.edit', 'methods' => ['GET', 'POST'], 'file' => 'articles_edit.php'],
    '/budget/articles/{id}/delete' => ['permission' => 'budget.edit', 'methods' => ['GET', 'POST'], 'file' => 'articles_delete.php'],
    '/budget/settings' => ['permission' => 'budget.view', 'capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'settings.php'],
];

// Article delete: staff UI (/budget/settings, per-row control) and the JSON surfaces share this action; the blockers
// (lines in locked past months, subscribers of core.bulk.check_item) are checked by BudgetArticlesRepository::tryDelete().
BulkActions::register('budget_articles', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'budget.edit',
    'confirm' => 'budget.articles.confirm_delete_generic',
    'run' => static function (array $ids, array $params): array {
        $done = 0;
        $skipped = [];
        foreach ($ids as $aid) {
            $res = BudgetArticlesRepository::tryDelete((int)$aid, ['context' => AgentHttp::wantsJson() ? 'agent' : 'ui']);
            if (!empty($res['ok'])) {
                $done++;
            } else {
                $skipped[] = ['id' => (int)$aid, 'reason' => (string)($res['error'] ?? '')];
            }
        }
        return ['done' => $done, 'skipped' => $skipped];
    },
]);

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    ModuleManager::registerRoute($path, [
        'module' => 'budget',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'capability' => $def['capability'] ?? null,
        'handler' => static function () use ($file): void {
            require base_path('modules/budget/pages/' . $file);
        },
    ]);
}
