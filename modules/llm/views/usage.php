<?php
declare(strict_types=1);
/** @var string $message */
/** @var string $error */
/** @var string $month */
/** @var array<string,mixed> $report */
/** @var list<array<string,mixed>> $rows */
/** @var array<string,mixed> $limits */
/** @var array<string,float> $spent */
$int = static fn ($n): string => number_format((float)$n, 0, ',', ' ');
$usd = static fn ($n): string => (float)$n > 0 && (float)$n < 0.0001 ? '<$0,0001' : '$' . number_format((float)$n, (float)$n > 0 && (float)$n < 1 ? 4 : 2, ',', ' ');
$num = static fn ($n): string => (float)str_replace(',', '.', (string)$n) == 0.0 ? '' : str_replace('.', ',', (string)$n);
?>
<section class="page-head">
  <p class="lede"><?= te('llm.usage.lede') ?></p>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<div class="llm-usage-cards">
  <?php foreach (['limit_day' => 'llm.usage.today', 'limit_month' => 'llm.usage.this_month'] as $k => $label): ?>
    <?php $lim = (float)str_replace(',', '.', (string)$limits[$k]); ?>
    <div class="llm-usage-card">
      <span class="muted"><?= te($label) ?></span>
      <b><?= e($usd($spent[$k])) ?></b>
      <?php if ($lim > 0): ?>
        <progress max="<?= e((string)$lim) ?>" value="<?= e((string)min($lim, $spent[$k])) ?>"></progress>
        <span class="muted"><?= te('llm.usage.of_limit', ['sum' => $usd($lim)]) ?></span>
      <?php else: ?>
        <span class="muted"><?= te('llm.usage.no_limit') ?></span>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</div>

<form method="get" class="filters">
  <label><?= te('llm.usage.month') ?> <input type="month" name="month" value="<?= e($month) ?>" onchange="this.form.submit()"></label>
</form>

<?php if ($report['model'] === []): ?>
  <p class="muted"><?= te('llm.usage.empty') ?></p>
<?php endif; ?>
<?php foreach (['model', 'user', 'module', 'day'] as $block): ?>
  <?php if ($report[$block] === []) { continue; } ?>
  <div class="table-wrap">
    <table class="data">
      <thead>
        <tr>
          <th><?= te('llm.usage.by.' . $block) ?></th>
          <th><?= te('llm.usage.col.calls') ?></th>
          <th><?= te('llm.usage.col.errors') ?></th>
          <th><?= te('llm.usage.col.in') ?></th>
          <th><?= te('llm.usage.col.cached') ?></th>
          <th><?= te('llm.usage.col.out') ?></th>
          <th><?= te('llm.usage.col.cost') ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($report[$block] as $r): ?>
        <tr>
          <td><?= e($block === 'day' ? date('d.m.Y', (int)strtotime($r['label'])) : (string)$r['label']) ?></td>
          <td><?= e($int($r['calls'])) ?></td>
          <td><?= $r['errors'] > 0 ? e($int($r['errors'])) : '' ?></td>
          <td><?= e($int($r['tok_in'])) ?></td>
          <td><?= e($int($r['tok_cached'])) ?></td>
          <td><?= e($int($r['tok_out'])) ?></td>
          <td><?= e($usd($r['cost'])) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <?php if ($block === 'model' && count($report['model']) > 1): ?>
      <tfoot>
        <tr>
          <th><?= te('llm.usage.total') ?></th>
          <?php foreach (['calls', 'errors', 'tok_in', 'tok_cached', 'tok_out'] as $k): ?><th><?= e($int($report['total'][$k])) ?></th><?php endforeach; ?>
          <th><?= e($usd($report['total']['cost'])) ?></th>
        </tr>
      </tfoot>
      <?php endif; ?>
    </table>
  </div>
<?php endforeach; ?>

<form method="post" action="/llm/usage" class="llm-usage-form">
  <h2 class="subhead"><?= te('llm.usage.limits') ?></h2>
  <p class="muted"><?= te('llm.usage.limits_hint') ?></p>
  <div class="llm-usage-limits">
    <?php foreach (LlmUsage::LIMITS as $k): ?>
      <label><?= te('llm.usage.' . $k) ?>
        <input type="text" inputmode="decimal" name="<?= e($k) ?>" value="<?= e($num($limits[$k])) ?>" placeholder="<?= te('llm.usage.no_limit') ?>">
      </label>
    <?php endforeach; ?>
  </div>

  <h2 class="subhead"><?= te('llm.usage.prices') ?></h2>
  <p class="muted"><?= te('llm.usage.prices_hint') ?></p>
  <div class="table-wrap">
    <table class="data llm-usage-prices">
      <thead>
        <tr>
          <th><?= te('llm.usage.by.model') ?></th>
          <?php foreach (['in', 'cached', 'out'] as $k): ?><th><?= te('llm.usage.col.' . $k) ?></th><?php endforeach; ?>
          <th><?= te('llm.usage.peak') ?></th>
          <th><?= te('llm.usage.peak_hours') ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($rows as $i => $r): ?>
        <?php $n = 'prices[' . (int)$i . ']'; ?>
        <tr>
          <td>
            <input type="hidden" name="<?= e($n) ?>[model]" value="<?= e((string)$r['model']) ?>">
            <?= e((string)$r['model']) ?>
            <?php if (!empty($r['external']) && !isset($r['in'])): ?><span class="pill"><?= te('llm.usage.no_price') ?></span><?php endif; ?>
          </td>
          <?php foreach (['in', 'cached', 'out'] as $k): ?>
            <td><input type="text" inputmode="decimal" name="<?= e($n . '[' . $k . ']') ?>" value="<?= e(isset($r[$k]) ? str_replace('.', ',', (string)$r[$k]) : '') ?>" aria-label="<?= te('llm.usage.col.' . $k) ?>"></td>
          <?php endforeach; ?>
          <td><input type="text" inputmode="decimal" name="<?= e($n) ?>[peak]" value="<?= e((float)str_replace(',', '.', (string)($r['peak'] ?? 1)) > 1 ? $num($r['peak']) : '') ?>" aria-label="<?= te('llm.usage.peak') ?>"></td>
          <td><input type="text" class="is-wide" name="<?= e($n) ?>[peak_hours]" value="<?= e((string)($r['peak_hours'] ?? '')) ?>" placeholder="1-5 01:00-04:00, 06:00-10:00" aria-label="<?= te('llm.usage.peak_hours') ?>"></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="page-actions"><button type="submit" class="btn-primary"><?= te('core.common.save') ?></button></p>
</form>
