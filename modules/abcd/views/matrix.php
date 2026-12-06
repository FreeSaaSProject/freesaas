<?php
declare(strict_types=1);
/** @var string $periodYm */
/** @var array<string,mixed> $matrix */
/** @var bool $canManage */
/** @var string $urlPrev */
/** @var string $urlNext */
/** @var array<int,string> $serviceOptions */

$services = is_array($matrix['services'] ?? null) ? $matrix['services'] : [];
$byClass = is_array($matrix['by_class'] ?? null) ? $matrix['by_class'] : [];
$serviceOptions = isset($serviceOptions) && is_array($serviceOptions) ? $serviceOptions : [];
$sharedMat = (float)($matrix['shared_materials_monthly'] ?? 0);
$fmt = static function ($n, int $dec = 0): string {
    return number_format((float)$n, $dec, '.', ' ');
};
$pct = static function (float $v): string {
    return rtrim(rtrim(number_format(100.0 * $v, 1, '.', ''), '0'), '.') . '%';
};
$monthLabel = $periodYm;
?>
<section class="page-head">
  <div class="page-head-row">
    <nav class="pager date-day-nav" aria-label="<?= te('abcd.matrix.title') ?>"
         data-pager-prev="<?= e($urlPrev) ?>" data-pager-next="<?= e($urlNext) ?>">
      <a class="btn-secondary" href="<?= e($urlPrev) ?>">‹</a>
      <strong><?= e($monthLabel) ?></strong>
      <a class="btn-secondary" href="<?= e($urlNext) ?>">›</a>
    </nav>
    <div class="page-actions">
      <a class="btn-secondary" href="/abcd/reconcile?year=<?= (int)substr((string)$periodYm, 0, 4) ?>"><?= te('abcd.matrix.link_reconcile') ?></a>
      <?php if (!empty($canManage)): ?>
        <a class="btn-secondary" href="/abcd/settings"><?= te('abcd.matrix.open_settings') ?></a>
      <?php endif; ?>
    </div>
  </div>
  <p class="lede"><?= te('abcd.matrix.lede') ?></p>
  <p class="muted">
    <?= te('abcd.matrix.threshold_liq') ?>: <?= e($pct((float)($matrix['liquidity_cutoff'] ?? 0))) ?>
    (<?= e((string)($matrix['liquidity_threshold'] ?? 'median')) ?>)
    ·
    <?= te('abcd.matrix.threshold_mar') ?>: <?= e($pct((float)($matrix['margin_cutoff'] ?? 0))) ?>
    (<?= e((string)($matrix['margin_threshold'] ?? 'median')) ?>)
  </p>
  <?php if ($sharedMat > 0.00001): ?>
    <p class="muted" title="<?= te('abcd.matrix.shared_materials_hint') ?>">
      <?= te('abcd.matrix.shared_materials') ?>:
      <strong><?= e($fmt($sharedMat, 2)) ?></strong>
      · <a href="/finance/directions?year=<?= (int)substr((string)$periodYm, 0, 4) ?>"><?= te('abcd.matrix.shared_materials_link') ?></a>
    </p>
  <?php endif; ?>
  <?php if (!empty($matrix['incomplete'])): ?>
    <div class="flash flash-warn"><?= te('abcd.matrix.incomplete') ?></div>
  <?php endif; ?>
  <?php if ($serviceOptions !== []): ?>
    <form class="abcd-service-pick" method="get" action="/abcd">
      <input type="hidden" name="ym" value="<?= e($periodYm) ?>">
      <label>
        <?= te('abcd.matrix.pick_service') ?>
        <select name="service_id" required>
          <option value=""><?= te('abcd.matrix.pick_service_placeholder') ?></option>
          <?php foreach ($serviceOptions as $sid => $sname): ?>
            <option value="<?= (int)$sid ?>"><?= e((string)$sname) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <button type="submit" class="btn-secondary"><?= te('abcd.matrix.open_service') ?></button>
    </form>
  <?php endif; ?>
</section>

<div class="abcd-quads">
  <?php foreach (['A', 'B', 'C', 'D'] as $cls):
      $list = is_array($byClass[$cls] ?? null) ? $byClass[$cls] : [];
      ?>
    <div class="abcd-quad abcd-quad-<?= e($cls) ?>">
      <h3>
        <span class="abcd-badge abcd-badge-<?= e(strtolower($cls)) ?>"><?= te('abcd.class.' . $cls) ?></span>
        <?= te('abcd.matrix.quad.' . $cls) ?>
      </h3>
      <?php if ($list === []): ?>
        <p class="muted"><?= te('abcd.matrix.empty') ?></p>
      <?php else: ?>
        <ul>
          <?php foreach (array_slice($list, 0, 6) as $svc): ?>
            <li>
              <a href="/abcd/services/<?= (int)$svc['good_id'] ?>?ym=<?= e(rawurlencode($periodYm)) ?>"><?= e((string)$svc['name']) ?></a>
              <span class="muted"><?= e($fmt($svc['revenue'])) ?></span>
            </li>
          <?php endforeach; ?>
          <?php if (count($list) > 6): ?>
            <li class="muted">+<?= count($list) - 6 ?></li>
          <?php endif; ?>
        </ul>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</div>

<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th><?= te('abcd.matrix.col.class') ?></th>
        <th><?= te('abcd.matrix.col.service') ?></th>
        <th class="num"><?= te('abcd.matrix.col.count') ?></th>
        <th class="num"><?= te('abcd.matrix.col.revenue') ?></th>
        <th class="num"><?= te('abcd.matrix.col.volume_share') ?></th>
        <th class="num"><?= te('abcd.matrix.col.materials') ?></th>
        <th class="num"><?= te('abcd.matrix.col.pay') ?></th>
        <th class="num"><?= te('abcd.matrix.col.contribution') ?></th>
        <th class="num"><?= te('abcd.matrix.col.margin_pct') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php if ($services === []): ?>
      <tr><td colspan="9" class="muted"><?= te('abcd.matrix.empty') ?></td></tr>
    <?php endif; ?>
    <?php foreach ($services as $svc):
        $cls = (string)($svc['class'] ?? '');
        ?>
      <tr>
        <td><span class="abcd-badge abcd-badge-<?= e(strtolower($cls)) ?>" title="<?= te('abcd.matrix.quad.' . $cls) ?>"><?= te('abcd.class.' . $cls) ?></span></td>
        <td><a href="/abcd/services/<?= (int)$svc['good_id'] ?>?ym=<?= e(rawurlencode($periodYm)) ?>"><?= e((string)$svc['name']) ?></a></td>
        <td class="num"><?= (int)$svc['count'] ?></td>
        <td class="num"><?= e($fmt($svc['revenue'])) ?></td>
        <td class="num"><?= e($pct((float)$svc['volume_share'])) ?></td>
        <td class="num"><?= e($fmt($svc['materials'])) ?></td>
        <td class="num"><?= e($fmt($svc['pay'])) ?></td>
        <td class="num"><?= e($fmt($svc['contribution'])) ?></td>
        <td class="num"><?= e($pct((float)$svc['margin_pct'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
