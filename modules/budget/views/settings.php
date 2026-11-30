<?php
declare(strict_types=1);
/** @var array<string,mixed> $values resolved BudgetSettings::values() */
/** @var list<array<string,mixed>> $articles */
/** @var array<int,string> $typeNames */
/** @var list<string> $extraHtml budget.settings.sections html[] */
/** @var bool $branchActive */
/** @var array<int,string> $rowErrors */
/** @var string $message */
/** @var string $error */
$select = static function (string $name, string $current, array $options, string $labelPrefix): string {
    $html = '<select name="' . e($name) . '">';
    foreach ($options as $o) {
        $html .= '<option value="' . e($o) . '"' . ($current === $o ? ' selected' : '') . '>' . te($labelPrefix . $o) . '</option>';
    }
    return $html . '</select>';
};
$val = static function (string $k) use ($values): string {
    $v = $values[$k] ?? '';
    return is_array($v) ? implode(',', $v) : (string)$v;
};
$excluded = $values['be_exclude_kinds'] ?? [];
$excluded = is_array($excluded) ? array_map('strval', $excluded) : array_filter(array_map('trim', explode(',', (string)$excluded)));
$kinds = BudgetArticlesRepository::kinds();
$secList = BudgetArticlesRepository::sections();
$secKeys = array_map('strval', array_is_list($secList) ? $secList : array_keys($secList));
$scopes = BudgetArticlesRepository::scopes();
$scopes = array_map('strval', array_is_list($scopes) ? $scopes : array_keys($scopes));

// Income planning: every registered metric / line family, grouped; checked = planned (not in income_metrics_off).
$incomeOff = $values['income_metrics_off'] ?? [];
$incomeOff = is_array($incomeOff) ? array_map('strval', $incomeOff) : [];
$incomeGroups = [];
foreach (BudgetIncomeMetrics::all(true) as $m) {
    $gk = !empty($m['family']) ? 'lines' : (string)$m['kind'];
    $incomeGroups[$gk][] = $m;
}
$incomeGroupLabel = static function (string $gk): string {
    $key = 'budget.settings.income_group.' . $gk;
    $label = t($key);
    return $label !== $key ? $label : $gk;
};

$groups = [];
foreach ($secKeys as $sk) {
    $groups[$sk] = [];
}
$other = [];
foreach ($articles as $a) {
    $sk = (string)($a['section'] ?? '');
    if (isset($groups[$sk])) {
        $groups[$sk][] = $a;
    } else {
        $other[] = $a;
    }
}

// Plan usage per article: shown on the delete confirm; a delete is refused while lines sit in locked (past) months.
$usageByArticle = BudgetArticlesRepository::usageAll();
$deleteBlock = [];
foreach ($articles as $a) {
    $aid = (int)$a['id'];
    $deleteBlock[$aid] = $aid > 0 && BulkActions::actionDef('budget_articles', 'delete') !== null
        ? BulkActions::checkItem('budget_articles', 'delete', $aid)
        : '';
}
$canDelete = Auth::can('budget.edit');

$articleRow = static function (array $a) use ($typeNames, $rowErrors, $kinds, $secKeys, $scopes, $branchActive, $deleteBlock, $canDelete): string {
    $id = (int)$a['id'];
    $n = 'art[' . $id . ']';
    $opts = static function (array $list, string $cur, string $prefix): string {
        $html = '';
        foreach ($list as $k) {
            $html .= '<option value="' . e($k) . '"' . ($cur === $k ? ' selected' : '') . '>' . te($prefix . $k) . '</option>';
        }
        return $html;
    };
    $types = '<option value="0">—</option>';
    foreach ($typeNames as $tid => $tname) {
        $types .= '<option value="' . (int)$tid . '"' . ((int)$a['type_id'] === (int)$tid ? ' selected' : '') . '>' . e((string)$tname) . '</option>';
    }
    $secOpts = ($id > 0 ? '' : '<option value="">' . te('budget.articles.section.auto') . '</option>')
        . $opts($secKeys, (string)($a['section'] ?? ''), 'budget.articles.section.');
    $scope = (string)($a['scope'] ?? 'any');
    $scopeField = $branchActive
        ? '<label class="bud-f">' . te('budget.articles.col.scope') . '<select name="' . $n . '[scope]">' . $opts($scopes, $scope, 'budget.articles.scope.') . '</select></label>'
        : '<input type="hidden" name="' . $n . '[scope]" value="' . e($scope) . '">';
    $ext = EventBus::emit('budget.article.fields', ['article' => $a, 'name_prefix' => $n, 'context' => 'settings', 'cells' => []]);
    $extCells = implode('', array_filter((array)($ext['cells'] ?? []), 'is_string'));
    $hasErr = isset($rowErrors[$id]);
    $lab = static function (string $key, string $field, string $cls = ''): string {
        return '<label class="bud-f' . ($cls !== '' ? ' ' . $cls : '') . '">' . te($key) . $field . '</label>';
    };
    return '<div class="bud-art-card' . ($id > 0 ? '' : ' bud-art-new') . ($hasErr ? ' bud-row-error' : '') . '"' . ($hasErr ? ' title="' . e($rowErrors[$id]) . '"' : '') . '>'
        . '<div class="bud-art-line">'
        . $lab('budget.articles.col.code', '<input name="' . $n . '[code]" value="' . e((string)$a['code']) . '" size="7" maxlength="32"' . ($id > 0 ? ' required' : '') . '>')
        . $lab('budget.articles.col.name', '<input name="' . $n . '[name]" value="' . e((string)$a['name']) . '" size="28" maxlength="160"' . ($id > 0 ? ' required' : '') . '>', 'bud-f-grow')
        . $lab('budget.articles.col.kind', '<select name="' . $n . '[kind]">' . $opts($kinds, (string)$a['kind'], 'budget.articles.kind.') . '</select>')
        . $lab('budget.articles.col.section', '<select name="' . $n . '[section]">' . $secOpts . '</select>')
        . $lab('budget.articles.col.sort', '<input type="number" name="' . $n . '[sort]" value="' . (int)$a['sort'] . '" class="bud-sort-input">')
        . '<label class="bud-f bud-f-check"><input type="checkbox" name="' . $n . '[enabled]" value="1"' . (!empty($a['enabled']) ? ' checked' : '') . '> ' . te('budget.common.enabled') . '</label>'
        . '</div><div class="bud-art-line">'
        . $lab('budget.settings.col.type', '<select name="' . $n . '[type_id]">' . $types . '</select>')
        . $lab('budget.articles.behavior', '<select name="' . $n . '[behavior]">' . $opts(BudgetArticlesRepository::behaviors(), (string)$a['behavior'], 'budget.articles.behavior.') . '</select>')
        . '<label class="bud-f bud-f-check" title="' . te('budget.articles.flag_mkt_hint') . '"><input type="checkbox" name="' . $n . '[flag_mkt]" value="1"' . (!empty($a['flag_mkt']) ? ' checked' : '') . '> ' . te('budget.articles.col.flag_mkt') . '</label>'
        . $scopeField
        . $extCells
        . ($id > 0 && $canDelete
            ? ($deleteBlock[$id] ?? '') !== ''
                // refused: the reason (e.g. lines in past months) sits in the tooltip, «enabled» stays the way to retire it
                ? '<span class="bud-f bud-f-check"><button class="btn-danger" type="button" disabled aria-disabled="true" title="' . e((string)$deleteBlock[$id]) . '" data-bud-art-delete-blocked="' . $id . '">' . te('core.common.delete') . '</button></span>'
                // own POST form after the settings form (forms cannot nest): the button points at it with form=""
                : '<span class="bud-f bud-f-check"><button class="btn-danger" type="submit" form="bud-art-del-' . $id . '" data-bud-art-delete="' . $id . '">' . te('core.common.delete') . '</button></span>'
            : '')
        . '</div></div>';
};
?>
<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<form method="post" class="form-grid form-wide">
  <h2><?= te('budget.settings.group.plan') ?></h2>
  <label><?= te('budget.settings.plan_input') ?>
    <?= $select('plan_input', $val('plan_input'), ['both', 'pct', 'amount'], 'budget.settings.plan_input.') ?>
  </label>
  <label><?= te('budget.settings.variant_shift') ?>
    <input type="text" inputmode="decimal" name="variant_shift_pct" value="<?= e($val('variant_shift_pct')) ?>" size="5">
  </label>
  <label><?= te('budget.settings.analytics_window') ?>
    <?= $select('analytics_window', $val('analytics_window'), BudgetAnalytics::WINDOWS, 'budget.window.') ?>
  </label>
  <label><?= te('budget.settings.cost_plan_base') ?>
    <?= $select('cost_plan_base', $val('cost_plan_base'), ['target', 'fact_income'], 'budget.settings.cost_plan_base.') ?>
  </label>

  <h2><?= te('budget.settings.group.sheet') ?></h2>
  <label><?= te('budget.settings.tolerance_warn_pct') ?>
    <input type="text" inputmode="decimal" name="tolerance_warn_pct" value="<?= e($val('tolerance_warn_pct')) ?>" size="5">
  </label>
  <label><?= te('budget.settings.tolerance_crit_pct') ?>
    <input type="text" inputmode="decimal" name="tolerance_crit_pct" value="<?= e($val('tolerance_crit_pct')) ?>" size="5">
  </label>
  <label><?= te('budget.settings.tolerance_abs_floor') ?>
    <input type="text" inputmode="decimal" name="tolerance_abs_floor" value="<?= e($val('tolerance_abs_floor')) ?>" size="8">
  </label>
  <label><?= te('budget.settings.month_basis') ?>
    <?= $select('month_basis', $val('month_basis'), BudgetPeriods::BASES, 'budget.settings.month_basis.') ?>
  </label>
  <p class="muted"><?= te('budget.settings.month_basis_hint') ?></p>
  <label><?= te('budget.settings.week_split') ?>
    <?= $select('week_split', $val('week_split'), ['days', 'equal'], 'budget.settings.week_split.') ?>
  </label>

  <h2><?= te('budget.settings.group.fact') ?></h2>
  <label><?= te('budget.settings.revenue_source') ?>
    <?= $select('revenue_source', $val('revenue_source'), ['operating', 'rev_articles'], 'budget.settings.revenue_source.') ?>
  </label>
  <label><?= te('budget.settings.unallocated_row') ?>
    <?= $select('unallocated_row', $val('unallocated_row'), ['on', 'off'], 'budget.settings.unallocated_row.') ?>
  </label>
  <label><?= te('budget.settings.type_rollup') ?>
    <?= $select('type_rollup', $val('type_rollup'), ['subtree', 'one_level'], 'budget.settings.type_rollup.') ?>
  </label>

  <h2><?= te('budget.settings.group.be') ?></h2>
  <fieldset class="bud-kinds">
    <legend><?= te('budget.settings.be_exclude_kinds') ?></legend>
    <input type="hidden" name="be_exclude_kinds[]" value="">
    <?php foreach ($kinds as $k): ?>
      <label class="check">
        <input type="checkbox" name="be_exclude_kinds[]" value="<?= e($k) ?>"<?= in_array($k, $excluded, true) ? ' checked' : '' ?>>
        <?= te('budget.articles.kind.' . $k) ?>
      </label>
    <?php endforeach; ?>
  </fieldset>
  <label><?= te('budget.settings.be_target_profit') ?>
    <input type="text" inputmode="decimal" name="be_target_profit" value="<?= e($val('be_target_profit')) ?>" size="12">
  </label>

  <h2 id="income"><?= te('budget.settings.group.income') ?></h2>
  <p class="muted"><?= te('budget.settings.income_hint') ?></p>
  <label><?= te('budget.settings.income_staff_detail') ?>
    <?= $select('income_staff_detail', $val('income_staff_detail'), ['by_service', 'total'], 'budget.settings.income_staff_detail.') ?>
  </label>
  <p class="muted"><?= te('budget.settings.income_staff_detail_hint') ?></p>
  <label><?= te('budget.settings.income_goods_detail') ?>
    <?= $select('income_goods_detail', $val('income_goods_detail'), ['on', 'off'], 'budget.settings.income_goods_detail.') ?>
  </label>
  <input type="hidden" name="income_metrics_form" value="1">
  <?php foreach ($incomeGroups as $gk => $items): ?>
    <fieldset class="bud-kinds bud-income-metrics" data-bud-income-group="<?= e($gk) ?>">
      <legend><?= e($incomeGroupLabel($gk)) ?></legend>
      <?php foreach ($items as $m):
          $mid = (string)$m['id'];
          $reason = (string)($m['off_reason'] ?? '');
          $isOffByUser = in_array($mid, $incomeOff, true);
          ?>
        <label class="check">
          <input type="checkbox" name="income_metrics_on[]" value="<?= e($mid) ?>"<?= $isOffByUser ? '' : ' checked' ?>>
          <?= te((string)$m['label_key']) ?>
          <?php if (empty($m['plannable'])): ?><span class="muted"><?= te('budget.settings.income_fact_only') ?></span><?php endif; ?>
          <?php if (empty($m['active'])): ?><span class="muted"><?= te('budget.income.module_off') ?></span><?php endif; ?>
          <?php if (!$isOffByUser && $reason === 'mode'): ?><span class="muted"><?= te('budget.settings.income_reason.mode') ?></span><?php endif; ?>
          <?php if (!$isOffByUser && $reason === 'requires'): ?><span class="muted"><?= te('budget.settings.income_reason.requires') ?></span><?php endif; ?>
        </label>
      <?php endforeach; ?>
    </fieldset>
  <?php endforeach; ?>

  <?php foreach ($extraHtml as $html): ?>
    <?= $html ?>
  <?php endforeach; ?>

  <h2 id="articles"><?= te('budget.settings.articles') ?></h2>
  <p class="muted"><?= te('budget.articles.map_hint') ?> <?= te('budget.articles.behavior_hint') ?></p>
  <div class="bud-art-list">
  <?php foreach ($groups as $sk => $items): ?>
    <?php if ($items === []) {
        continue;
    } ?>
    <h3 class="bud-art-section"><?= te('budget.articles.section.' . $sk) ?></h3>
    <?php foreach ($items as $a): ?>
      <?= $articleRow($a) ?>
    <?php endforeach; ?>
  <?php endforeach; ?>
  <?php if ($other !== []): ?>
    <h3 class="bud-art-section"><?= te('budget.articles.section.other') ?></h3>
    <?php foreach ($other as $a): ?>
      <?= $articleRow($a) ?>
    <?php endforeach; ?>
  <?php endif; ?>
    <h3 class="bud-art-section"><?= te('budget.articles.new') ?></h3>
    <?= $articleRow(['id' => 0, 'code' => '', 'name' => '', 'kind' => 'opex', 'section' => '', 'type_id' => 0, 'behavior' => 'var', 'flag_mkt' => 0, 'scope' => 'any', 'sort' => 100, 'enabled' => 1]) ?>
  </div>
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
  </div>
</form>
<?php if ($canDelete): ?>
  <?php // One POST form per deletable article (EntityDelete pattern: after the settings </form>, no nesting); the row button targets it. ?>
  <?php foreach ($articles as $a):
      $aid = (int)$a['id'];
      if ($aid < 1 || ($deleteBlock[$aid] ?? '') !== '') {
          continue;
      }
      $u = $usageByArticle[$aid] ?? ['lines' => 0, 'months' => 0];
      $confirmKey = (int)$u['lines'] > 0 ? 'budget.articles.confirm_delete' : 'budget.articles.confirm_delete_unused';
      ?>
    <form method="post" action="/budget/articles/<?= $aid ?>/delete" id="bud-art-del-<?= $aid ?>" class="bud-art-delete-form"
          onsubmit="return confirm(<?= tj($confirmKey, ['code' => (string)$a['code'], 'name' => (string)$a['name'], 'lines' => (string)(int)$u['lines'], 'months' => (string)(int)$u['months']]) ?>);">
      <input type="hidden" name="action" value="delete">
    </form>
  <?php endforeach; ?>
<?php endif; ?>
