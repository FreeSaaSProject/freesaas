<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $coverage */
/** @var list<array{module:string,table:string,column:string}> $undeclared */
/** @var array<string,string> $keys */
?>
<p class="muted"><?= te('security.data.intro') ?></p>

<h2 class="security-h2"><?= te('security.data.coverage') ?></h2>
<?php if ($coverage === []): ?>
  <p class="muted"><?= te('security.data.empty') ?></p>
<?php else: ?>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th><?= te('security.data.col.module') ?></th>
        <th><?= te('security.data.col.declared') ?></th>
        <th><?= te('security.data.col.tables') ?></th>
        <th><?= te('security.data.col.undeclared') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($coverage as $c): ?>
      <tr>
        <td><code><?= e((string)$c['module']) ?></code></td>
        <td><?= (int)$c['declared'] ?></td>
        <td class="muted"><?= e(implode(', ', (array)$c['tables'])) ?></td>
        <td><?php if ((int)$c['undeclared'] > 0): ?><span class="security-badge security-posture-attention"><?= (int)$c['undeclared'] ?></span><?php else: ?>0<?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php if ($undeclared !== []): ?>
<h2 class="security-h2"><?= te('security.data.undeclared') ?></h2>
<p class="muted"><?= te('security.data.undeclared_hint') ?></p>
<div class="table-wrap">
  <table class="data">
    <thead><tr><th><?= te('security.data.col.module') ?></th><th><?= te('security.data.col.column') ?></th></tr></thead>
    <tbody>
    <?php foreach ($undeclared as $u): ?>
      <tr><td><code><?= e($u['module']) ?></code></td><td><code><?= e($u['table'] . '.' . $u['column']) ?></code></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<h2 class="security-h2"><?= te('security.data.keys') ?></h2>
<p class="muted"><?= te('security.data.keys_hint') ?></p>
<p>
  <?php foreach ($keys as $k => $cls): ?>
    <span class="security-badge"><code><?= e($k) ?></code> · <?= te('security.class.' . $cls) ?></span>
  <?php endforeach; ?>
</p>
