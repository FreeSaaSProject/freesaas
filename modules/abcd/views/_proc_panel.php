<?php
declare(strict_types=1);
/** @var array<string,mixed> $abcdSnap */
$snap = is_array($abcdSnap ?? null) ? $abcdSnap : [];
$goodId = (int)($snap['good_id'] ?? 0);
$class = (string)($snap['class'] ?? '');
$ym = (string)($snap['ym'] ?? date('Y-m'));
$fmt = static function ($n): string {
    return number_format((float)$n, 0, '.', ' ');
};
$pct = static function (float $v): string {
    return rtrim(rtrim(number_format(100.0 * $v, 1, '.', ''), '0'), '.');
};
?>
<section class="abcd-proc-panel">
  <h3><?= te('abcd.proc.section') ?></h3>
  <?php if ($goodId < 1): ?>
    <p class="muted"><?= te('abcd.proc.no_good') ?></p>
  <?php else: ?>
    <p>
      <?php if ($class !== ''): ?>
        <span class="abcd-badge abcd-badge-<?= e(strtolower($class)) ?>"><?= e(t('abcd.proc.class', ['class' => $class])) ?></span>
      <?php endif; ?>
      <?= e(t('abcd.proc.margin', ['pct' => $pct((float)($snap['margin_pct'] ?? 0))])) ?>
      ·
      <?= e(t('abcd.proc.contribution', ['amount' => $fmt($snap['contribution'] ?? 0)])) ?>
    </p>
    <p>
      <a href="/abcd/services/<?= $goodId ?>?ym=<?= e(rawurlencode($ym)) ?>"><?= te('abcd.proc.open_service') ?></a>
    </p>
  <?php endif; ?>
</section>
