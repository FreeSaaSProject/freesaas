<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var bool $canEdit */
$active = 'series';
$canEdit = !empty($canEdit);
require __DIR__ . '/_nav.php';
?>
<section class="page-head">
  <div class="page-head-row">
    <p class="lede"><?= te('social.series.lede') ?></p>
    <?php if ($canEdit): ?>
    <div class="page-actions">
      <a class="btn-primary" href="/social/series/new"><?= te('social.series.new') ?></a>
    </div>
    <?php endif; ?>
  </div>
</section>

<?php if ($items === []): ?>
  <p class="muted"><?= te('social.series.empty') ?></p>
<?php else: ?>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th>ID</th>
        <th><?= te('social.series.field.title') ?></th>
        <th><?= te('social.series.field.audience') ?></th>
        <th><?= te('social.series.col.materials') ?></th>
        <th><?= te('social.series.field.enabled') ?></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($items as $s): ?>
        <tr>
          <td class="muted"><?= (int)$s['id'] ?></td>
          <td>
            <?php if ($canEdit): ?>
              <a href="/social/series/<?= (int)$s['id'] ?>/edit"><?= e((string)$s['title']) ?></a>
            <?php else: ?>
              <?= e((string)$s['title']) ?>
            <?php endif; ?>
          </td>
          <td><?= e((string)$s['audience']) ?></td>
          <td><?= (int)($s['materials_count'] ?? 0) ?></td>
          <td><?= !empty($s['enabled']) ? te('core.common.on') : te('core.common.off') ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
