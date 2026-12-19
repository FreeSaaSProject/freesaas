<?php
declare(strict_types=1);
/** @var string $familyId */
/** @var array<string,mixed> $params */
/** @var list<array<string,mixed>> $controls */
/** @var bool $shareMode */
/** @var string $workUrl */
/** @var string|null $formAction */
/** @var string $shareToken */
$controls = is_array($controls ?? null) ? $controls : BiControls::forFamily($familyId);
$shareMode = !empty($shareMode);
$shareToken = trim((string)($shareToken ?? ''));
$years = range((int)date('Y') + 1, (int)date('Y') - 8);
$grain = (($params['grain'] ?? 'month') === 'year') ? 'year' : 'month';
$adj = BiFilterOptions::adjacentMonth((int)$params['year'], (int)$params['month']);
$formAction = (string)($formAction ?? ($shareMode ? $workUrl : '/bi/run'));
$showEntityFilters = !$shareMode || (class_exists('Auth', false) && Auth::check());
$prevTitle = $grain === 'year' ? t('bi.run.prev_year') : t('bi.run.prev_month');
$nextTitle = $grain === 'year' ? t('bi.run.next_year') : t('bi.run.next_month');
$navAria = $grain === 'year' ? t('bi.run.nav_aria_year') : t('bi.run.nav_aria');

$hasPeriod = false;
foreach ($controls as $c) {
    if (($c['type'] ?? '') === 'period') {
        $hasPeriod = true;
        break;
    }
}
if (!$hasPeriod) {
    array_unshift($controls, ['type' => 'period', 'grain' => true]);
}
?>
<form id="bi-run-form" class="bi-run-form" method="get" action="<?= e($formAction) ?>"
      data-bi-nav
      data-bi-grain="<?= e($grain) ?>"
      data-prev-year="<?= (int)$adj['prev_year'] ?>"
      data-prev-month="<?= (int)$adj['prev_month'] ?>"
      data-next-year="<?= (int)$adj['next_year'] ?>"
      data-next-month="<?= (int)$adj['next_month'] ?>">
  <?php if (!$shareMode): ?>
    <input type="hidden" name="family" value="<?= e($familyId) ?>">
  <?php endif; ?>
  <?php if ($shareToken !== ''): ?>
    <input type="hidden" name="share" value="<?= e($shareToken) ?>">
  <?php endif; ?>

  <?php foreach ($controls as $c): ?>
    <?php if (($c['type'] ?? '') !== 'period') {
        continue;
    } ?>
    <div class="bi-month-nav" role="group" aria-label="<?= e($navAria) ?>">
      <button type="button" class="btn-secondary bi-nav-btn" data-bi-nav-dir="-1" title="<?= e($prevTitle) ?>" aria-label="<?= e($prevTitle) ?>">«</button>
      <?php if (!empty($c['grain'])): ?>
        <label class="bi-nav-grain"><?= te('bi.run.grain') ?>
          <select name="grain" data-bi-auto data-bi-grain-select>
            <option value="month"<?= $grain === 'month' ? ' selected' : '' ?>><?= te('bi.run.grain_month') ?></option>
            <option value="year"<?= $grain === 'year' ? ' selected' : '' ?>><?= te('bi.run.grain_year') ?></option>
          </select>
        </label>
      <?php else: ?>
        <input type="hidden" name="grain" value="month">
      <?php endif; ?>
      <label class="bi-nav-year"><?= te('bi.run.year') ?>
        <select name="year" data-bi-auto>
          <?php foreach ($years as $y): ?>
            <option value="<?= (int)$y ?>"<?= (int)$params['year'] === (int)$y ? ' selected' : '' ?>><?= (int)$y ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="bi-nav-month"<?= $grain === 'year' ? ' hidden' : '' ?> data-bi-month-wrap><?= te('bi.run.month') ?>
        <select name="month" data-bi-auto>
          <?php for ($m = 1; $m <= 12; $m++): ?>
            <option value="<?= $m ?>"<?= (int)$params['month'] === $m ? ' selected' : '' ?>><?= e(t('bi.month.' . $m)) ?></option>
          <?php endfor; ?>
        </select>
      </label>
      <button type="button" class="btn-secondary bi-nav-btn" data-bi-nav-dir="1" title="<?= e($nextTitle) ?>" aria-label="<?= e($nextTitle) ?>">»</button>
      <span class="muted bi-nav-hint"><?= te('bi.run.keyboard') ?></span>
      <button type="button" class="btn-secondary bi-present-btn" data-bi-present aria-pressed="false" title="<?= te('bi.run.present_hint') ?>"><?= te('bi.run.present') ?></button>
      <button type="button" class="btn-secondary bi-xlsx-btn" data-bi-xlsx><?= te('bi.run.xlsx') ?></button>
    </div>
  <?php endforeach; ?>

  <div class="bi-run-grid">
    <?php if ($familyId === 'staff_kpi'): ?>
      <label><?= te('bi.run.variant') ?>
        <select name="variant" data-bi-auto>
          <option value="full"<?= ($params['variant'] ?? '') === 'full' ? ' selected' : '' ?>><?= te('bi.run.variant_full') ?></option>
          <option value="ppa"<?= ($params['variant'] ?? '') === 'ppa' ? ' selected' : '' ?>><?= te('bi.run.variant_ppa') ?></option>
        </select>
      </label>
    <?php endif; ?>

    <?php foreach ($controls as $c): ?>
      <?php
        $ctype = (string)($c['type'] ?? '');
        if ($ctype === 'period') {
            continue;
        }
        if ($ctype === 'checkbox') {
            $param = (string)($c['param'] ?? '');
            if ($param === '') {
                continue;
            }
            ?>
            <label class="bi-check">
              <input type="checkbox" name="<?= e($param) ?>" value="1" data-bi-auto<?= !empty($params[$param]) ? ' checked' : '' ?>>
              <?= e(BiControls::label($c)) ?>
            </label>
            <?php
            continue;
        }
        if ($ctype !== 'select' || !$showEntityFilters) {
            continue;
        }
        $param = (string)($c['param'] ?? '');
        if ($param === '') {
            continue;
        }
        $options = BiControls::optionsFor($c);
        $cur = $params[$param] ?? 0;
        $curInt = is_numeric($cur) ? (int)$cur : 0;
        $empty = ($c['empty'] ?? 'all') !== 'none';
      ?>
      <label><?= e(BiControls::label($c)) ?>
        <select name="<?= e($param) ?>" data-bi-auto>
          <?php if ($empty): ?>
            <option value="0"><?= te('bi.run.filter_all') ?></option>
          <?php endif; ?>
          <?php foreach ($options as $opt): ?>
            <?php
              $oid = $opt['id'];
              $oidInt = is_numeric($oid) ? (int)$oid : 0;
              $selected = $oidInt > 0 ? ($curInt === $oidInt) : ((string)$cur === (string)$oid);
            ?>
            <option value="<?= e((string)$oid) ?>"<?= $selected ? ' selected' : '' ?>><?= e((string)$opt['label']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    <?php endforeach; ?>
  </div>
</form>

<div id="bi-progress-strip" class="bi-progress-strip" hidden aria-live="polite">
  <div class="bi-progress-bar"></div>
  <div id="bi-progress-status" class="bi-progress-status"><?= te('bi.run.progress') ?></div>
</div>

<div id="bi-report" class="bi-report"></div>

<footer id="bi-build-footer" class="bi-build-footer" hidden>
  <div class="bi-build-footer-title"><?= te('bi.run.build_log') ?></div>
  <div id="bi-progress-log" class="bi-progress-log"></div>
</footer>
<iframe id="bi-work-frame" name="bi_work_frame" class="bi-work-frame" title="<?= te('bi.run.progress') ?>"></iframe>
