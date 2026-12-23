<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $sections */
/** @var list<array{type:string,severity:string,n:int,last_at:string}> $exports */
/** @var int $days */
?>
<p class="muted"><?= te('security.access.intro') ?></p>

<?php foreach ($sections as $s): ?>
  <h2 class="security-h2"><?= e((string)$s['title']) ?></h2>
  <?php if ((array)$s['rows'] === []): ?>
    <p class="muted"><?= te('security.access.empty') ?></p>
  <?php else: ?>
  <div class="table-wrap">
    <table class="data">
      <thead><tr><?php foreach ((array)$s['columns'] as $c): ?><th><?= e((string)$c) ?></th><?php endforeach; ?></tr></thead>
      <tbody>
      <?php foreach ((array)$s['rows'] as $row): ?>
        <tr><?php foreach ((array)$row as $cell): ?><td><?= e((string)$cell) ?></td><?php endforeach; ?></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
  <?php if ((string)($s['note'] ?? '') !== ''): ?><p class="muted"><?= e((string)$s['note']) ?></p><?php endif; ?>
<?php endforeach; ?>

<h2 class="security-h2"><?= te('security.access.exports', ['days' => (string)$days]) ?></h2>
<?php if ($exports === []): ?>
  <p class="muted"><?= te('security.access.exports_none') ?></p>
<?php else: ?>
<div class="table-wrap">
  <table class="data">
    <thead><tr><th><?= te('security.access.col.export') ?></th><th><?= te('security.access.col.count') ?></th><th><?= te('security.access.col.last') ?></th></tr></thead>
    <tbody>
    <?php foreach ($exports as $r): ?>
      <tr>
        <td><a href="/security?stream=security&amp;type=<?= e(rawurlencode($r['type'])) ?>"><code><?= e($r['type']) ?></code></a></td>
        <td><?= (int)$r['n'] ?></td>
        <td class="muted"><?= e($r['last_at']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
<p class="muted"><?= te('security.access.exports_hint') ?></p>
