<?php
declare(strict_types=1);
/** @var string $periodYm */
/** @var array<string,mixed> $service */
/** @var string $urlPrev */
/** @var string $urlNext */
/** @var string $urlMatrix */
/** @var string $formAction */

$fmt = static function ($n, int $dec = 0): string {
    return number_format((float)$n, $dec, '.', ' ');
};
$pct = static function (float $v): string {
    return rtrim(rtrim(number_format(100.0 * $v, 1, '.', ''), '0'), '.') . '%';
};
$class = (string)($service['class'] ?? '');
$normLines = is_array($service['norm_lines'] ?? null) ? $service['norm_lines'] : [];
$urlPrev = (string)($urlPrev ?? '');
$urlNext = (string)($urlNext ?? '');
$urlMatrix = (string)($urlMatrix ?? ('/abcd?ym=' . rawurlencode($periodYm)));
$formAction = (string)($formAction ?? '/abcd/services/' . (int)($service['good_id'] ?? 0));

$matAlloc = (string)($service['mat_alloc'] ?? AbcdServiceCalc::MAT_ROLL12);
$feeId = (int)($service['fee_id'] ?? 0);
$rateMode = (string)($service['rate_mode'] ?? 'avg');
$feeAgreements = is_array($service['fee_agreements'] ?? null) ? $service['fee_agreements'] : [];
$rateEligible = is_array($service['rate_eligible'] ?? null) ? $service['rate_eligible'] : [];
?>
<section class="page-head">
  <div class="page-head-row">
    <nav class="pager date-day-nav" aria-label="<?= te('abcd.service.period') ?>"
         data-pager-prev="<?= e($urlPrev) ?>" data-pager-next="<?= e($urlNext) ?>">
      <a class="btn-secondary" href="<?= e($urlPrev) ?>">‹</a>
      <strong><?= e($periodYm) ?></strong>
      <a class="btn-secondary" href="<?= e($urlNext) ?>">›</a>
    </nav>
    <div class="page-actions">
      <a class="btn-secondary" href="<?= e($urlMatrix) ?>"><?= te('abcd.service.back') ?></a>
    </div>
  </div>
  <h1><?= e((string)$service['name']) ?></h1>
  <p class="muted">
    <?php if ($class !== ''): ?>
      <?= te('abcd.service.class') ?>:
      <span class="abcd-badge abcd-badge-<?= e(strtolower($class)) ?>"><?= te('abcd.class.' . $class) ?></span>
      <span class="muted"><?= te('abcd.matrix.quad.' . $class) ?></span>
    <?php endif; ?>
  </p>
  <?php if (!empty($service['estimate'])): ?>
    <div class="flash flash-ok"><?= te('abcd.service.estimate') ?></div>
  <?php endif; ?>
  <?php if (!empty($service['incomplete'])): ?>
    <div class="flash flash-warn"><?= te('abcd.matrix.incomplete') ?></div>
  <?php endif; ?>
</section>

<?php
$count = (int)($service['count'] ?? 0);
$estimate = !empty($service['estimate']);
$periodRev = (float)($service['revenue'] ?? 0);
$periodMat = (float)($service['materials'] ?? 0);
$unitRev = (float)($service['unit_revenue'] ?? 0);
$unitMat = (float)($service['unit_materials'] ?? $service['materials_per_delivery'] ?? 0);
$unitMatShared = (float)($service['unit_materials_shared'] ?? 0);
$unitPay = (float)($service['unit_pay'] ?? 0);
$unitFee = (float)($service['unit_fee'] ?? 0);
$unitContrib = (float)($service['unit_contribution'] ?? 0);
$unitRows = [
    ['key' => 'revenue', 'amount' => $unitRev, 'sign' => '+', 'strong' => false],
    ['key' => 'materials', 'amount' => $unitMat, 'sign' => '−', 'strong' => false],
    ['key' => 'materials_shared', 'amount' => $unitMatShared, 'sign' => '−', 'strong' => false],
    ['key' => 'pay', 'amount' => $unitPay, 'sign' => '−', 'strong' => false],
    ['key' => 'fee', 'amount' => $unitFee, 'sign' => '−', 'strong' => false],
    ['key' => 'contribution', 'amount' => $unitContrib, 'sign' => '=', 'strong' => true],
];
$matNote = (string)($service['materials_note'] ?? '');
?>
<div class="abcd-kpis">
  <div class="abcd-kpi">
    <div class="abcd-kpi-label"><?= te('abcd.service.kpi.count') ?></div>
    <div class="abcd-kpi-val"><?= $count ?></div>
  </div>
  <div class="abcd-kpi">
    <div class="abcd-kpi-label"><?= te('abcd.service.kpi.revenue') ?></div>
    <div class="abcd-kpi-val"><?= e($fmt($periodRev)) ?></div>
  </div>
  <div class="abcd-kpi">
    <div class="abcd-kpi-label"><?= te('abcd.service.kpi.margin') ?></div>
    <div class="abcd-kpi-val"><?= e($pct((float)($service['margin_pct'] ?? 0))) ?></div>
  </div>
</div>

<form class="abcd-service-opts" method="get" action="<?= e($formAction) ?>">
  <input type="hidden" name="ym" value="<?= e($periodYm) ?>">
  <label>
    <?= te('abcd.service.opt.mat_alloc') ?>
    <select name="mat_alloc" onchange="this.form.submit()">
      <option value="roll12"<?= $matAlloc === 'roll12' ? ' selected' : '' ?>><?= te('abcd.service.opt.mat_roll12') ?></option>
      <option value="last30"<?= $matAlloc === 'last30' ? ' selected' : '' ?>><?= te('abcd.service.opt.mat_last30') ?></option>
      <option value="off"<?= $matAlloc === 'off' ? ' selected' : '' ?>><?= te('abcd.service.opt.mat_off') ?></option>
    </select>
  </label>
  <label>
    <?= te('abcd.service.opt.fee') ?>
    <select name="fee_id" onchange="this.form.submit()">
      <option value="0"<?= $feeId === 0 ? ' selected' : '' ?>><?= te('abcd.service.opt.fee_off') ?></option>
      <?php foreach ($feeAgreements as $fa): ?>
        <option value="<?= (int)$fa['id'] ?>"<?= $feeId === (int)$fa['id'] ? ' selected' : '' ?>>
          <?= e((string)$fa['name']) ?> (<?= e($fmt((float)$fa['fee_percent'], 2)) ?>%)
        </option>
      <?php endforeach; ?>
    </select>
  </label>
  <label>
    <?= te('abcd.service.opt.rate') ?>
    <select name="rate_mode" onchange="this.form.submit()">
      <option value="avg"<?= $rateMode === 'avg' ? ' selected' : '' ?>><?= te('abcd.service.opt.rate_avg') ?></option>
      <?php foreach ($rateEligible as $re):
          $val = 'op:' . (int)$re['user_id'];
          ?>
        <option value="<?= e($val) ?>"<?= $rateMode === $val ? ' selected' : '' ?>>
          <?= e((string)$re['name']) ?> (<?= e($pct((float)$re['rate'])) ?>)
        </option>
      <?php endforeach; ?>
    </select>
  </label>
</form>
<p class="muted"><?= te('abcd.service.opt.hint') ?></p>

<h2><?= te('abcd.service.unit_title') ?></h2>
<p class="muted"><?= $estimate ? te('abcd.service.unit_hint_estimate') : te('abcd.service.unit_hint') ?></p>
<?php if ($matNote === 'dps_no_fact'): ?>
  <p class="muted"><?= te('abcd.service.materials.dps_no_fact') ?></p>
<?php elseif ($matNote === 'actual_no_fact'): ?>
  <p class="muted"><?= te('abcd.service.materials.actual_no_fact') ?></p>
<?php endif; ?>
<div class="table-wrap">
  <table class="data abcd-unit-table">
    <thead>
      <tr>
        <th><?= te('abcd.service.unit.article') ?></th>
        <th class="num"><?= te('abcd.service.unit.amount') ?></th>
        <th class="num"><?= te('abcd.service.unit.pct') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($unitRows as $ur):
        $amt = (float)$ur['amount'];
        $share = $unitRev > 0 ? ($amt / $unitRev) : 0.0;
        $trClass = !empty($ur['strong']) ? ' class="bud-row-agg"' : '';
        $prefix = (string)$ur['sign'];
        $label = te('abcd.service.unit.' . (string)$ur['key']);
        ?>
      <tr<?= $trClass ?>>
        <td><?= e($prefix === '=' ? $label : ($prefix . ' ' . $label)) ?></td>
        <td class="num"><?= e($fmt($amt, 2)) ?></td>
        <td class="num"><?= e($pct($share)) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php $cogsMode = (string)($service['cogs_mode'] ?? 'norms'); ?>
<?php if ($cogsMode === 'dps'): ?>
<h2><?= te('abcd.service.materials_title') ?></h2>
<p class="muted"><?= te('abcd.service.materials.dps_hint') ?></p>
<?php if ((float)($service['shared_pool'] ?? 0) > 0.00001 && $matAlloc !== 'off'): ?>
  <p class="muted"><?= te('abcd.service.materials.shared_alloc_note', [
      'pool' => $fmt((float)$service['shared_pool'], 2),
      'clinic' => $fmt((float)($service['shared_clinic_rev'] ?? 0), 2),
      'unit' => $fmt($unitMatShared, 2),
  ]) ?></p>
<?php endif; ?>
<p>
  <?= te('abcd.service.materials.period') ?>:
  <strong><?= e($fmt($periodMat, 2)) ?></strong>
  · <?= te('abcd.service.materials.per_delivery') ?>:
  <strong><?= e($fmt($unitMat, 2)) ?></strong>
</p>
<?php elseif ($cogsMode === 'actual'): ?>
<h2><?= te('abcd.service.materials_title') ?></h2>
<p class="muted"><?= te('abcd.service.materials.actual_hint') ?></p>
<p>
  <?= te('abcd.service.materials.period') ?>:
  <strong><?= e($fmt($periodMat, 2)) ?></strong>
</p>
<?php else: ?>
<h2><?= te('abcd.service.norms_title') ?></h2>
<p class="muted"><?= te('abcd.service.norms.unit_cost') ?> × qty → <?= e($fmt($service['materials_per_delivery'] ?? 0, 2)) ?> / delivery</p>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th><?= te('abcd.service.norms.material') ?></th>
        <th class="num"><?= te('abcd.service.norms.qty') ?></th>
        <th class="num"><?= te('abcd.service.norms.unit_cost') ?></th>
        <th class="num"><?= te('abcd.service.norms.line') ?></th>
        <th><?= te('abcd.service.norms.source') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php if ($normLines === []): ?>
      <tr><td colspan="5" class="muted"><?= te('abcd.service.norms.empty') ?></td></tr>
    <?php endif; ?>
    <?php foreach ($normLines as $ln):
        $src = (string)($ln['source'] ?? 'none');
        $srcKey = 'abcd.service.norms.source_' . ($src === 'sticker' || $src === 'catalog' ? $src : 'none');
        ?>
      <tr>
        <td><?= e((string)$ln['name']) ?></td>
        <td class="num"><?= e($fmt($ln['qty'], 2)) ?></td>
        <td class="num"><?= e($fmt($ln['unit_cost'], 2)) ?></td>
        <td class="num"><?= e($fmt($ln['line_cost'], 2)) ?></td>
        <td><?= te($srcKey) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<h2><?= te('abcd.service.pay_title') ?></h2>
<p class="muted"><?= te('abcd.service.pay.hint') ?></p>
<p>
  <?= te('abcd.service.pay.avg_rate') ?>:
  <strong><?= e($pct((float)($service['avg_rate'] ?? 0))) ?></strong>
  <?php if ($rateEligible === []): ?>
    <span class="muted">· <?= te('abcd.service.pay.no_eligible') ?></span>
  <?php else: ?>
    <span class="muted">· <?= te('abcd.service.pay.eligible_n', ['n' => (string)count($rateEligible)]) ?></span>
  <?php endif; ?>
</p>

<?php
$operators = is_array($service['operators'] ?? null) ? $service['operators'] : [];
?>
<h2><?= te('abcd.service.ops_title') ?></h2>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th><?= te('abcd.service.ops.staff') ?></th>
        <th class="num"><?= te('abcd.service.ops.count') ?></th>
        <th class="num"><?= te('abcd.service.ops.revenue') ?></th>
        <th class="num"><?= te('abcd.service.ops.rate') ?></th>
        <th class="num"><?= te('abcd.service.ops.pay') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php if ($operators === []): ?>
      <tr><td colspan="5" class="muted"><?= te('abcd.service.ops.empty') ?></td></tr>
    <?php endif; ?>
    <?php foreach ($operators as $op): ?>
      <tr>
        <td><?= e((string)$op['name']) ?></td>
        <td class="num"><?= (int)$op['count'] ?></td>
        <td class="num"><?= e($fmt($op['revenue'] ?? 0)) ?></td>
        <td class="num"><?= e($pct((float)($op['rate'] ?? 0))) ?></td>
        <td class="num"><?= e($fmt($op['pay'] ?? 0)) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
