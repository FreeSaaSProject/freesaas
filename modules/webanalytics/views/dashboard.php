<?php
declare(strict_types=1);
/** @var int $hostId */
/** @var array<int,string> $options */
/** @var int $year */
/** @var int $month */
/** @var string $grain */
/** @var array<string,mixed> $params */
/** @var bool $uniquesOn */
/** @var string $family */
/** @var bool $geoip */
?>
<section class="page-head">
  <h1><?= te('webanalytics.menu.dashboard') ?></h1>
  <p class="lede"><?= te('webanalytics.dashboard.lede') ?></p>
</section>

<?php if ($uniquesOn): ?>
  <div class="flash flash-warn"><?= te('webanalytics.uniques.banner') ?></div>
<?php endif; ?>
<?php if (!$geoip): ?>
  <div class="flash flash-warn"><?= te('webanalytics.geoip.missing') ?></div>
<?php endif; ?>

<form class="filters" method="get" action="/webanalytics">
  <label><?= te('webanalytics.filter.host') ?>
    <select name="id_host">
      <?php foreach ($options as $id => $label): ?>
        <option value="<?= (int)$id ?>"<?= (int)$id === $hostId ? ' selected' : '' ?>><?= e($label) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><?= te('webanalytics.filter.year') ?>
    <input type="number" name="year" value="<?= (int)$year ?>" min="2000" max="2100">
  </label>
  <label><?= te('webanalytics.filter.month') ?>
    <input type="number" name="month" value="<?= (int)$month ?>" min="1" max="12">
  </label>
  <label><?= te('webanalytics.filter.grain') ?>
    <select name="grain">
      <option value="month"<?= $grain === 'month' ? ' selected' : '' ?>><?= te('webanalytics.filter.grain_month') ?></option>
      <option value="year"<?= $grain === 'year' ? ' selected' : '' ?>><?= te('webanalytics.filter.grain_year') ?></option>
    </select>
  </label>
  <button class="btn-primary" type="submit"><?= te('webanalytics.filter.apply') ?></button>
</form>

<?php if ($hostId < 1): ?>
  <p class="muted"><?= te('webanalytics.dashboard.no_hosts') ?></p>
<?php else: ?>
  <?php
    try {
        BiPanel::render($family !== '' ? $family : 'webanalytics_overview', $params, ['skip_acl' => true, 'wrap' => true]);
    } catch (Throwable $e) {
        echo '<p class="flash flash-warn">' . e($e->getMessage()) . '</p>';
    }
  ?>
<?php endif; ?>
