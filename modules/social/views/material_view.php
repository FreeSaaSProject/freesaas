<?php
declare(strict_types=1);
/** @var array<string,mixed> $row */
/** @var list<array<string,mixed>> $posts */
/** @var list<array<string,mixed>> $relations */
/** @var list<array{id:int,title:string,num:int}> $series */
/** @var bool $canEdit */
$relations = $relations ?? [];
$series = $series ?? [];
$canEdit = !empty($canEdit);
?>
<div class="page-actions">
  <?php if ($canEdit): ?>
    <a class="btn-secondary" href="/social/materials/<?= (int)$row['id'] ?>/edit"><?= te('social.btn.edit') ?></a>
    <a class="btn-primary" href="/social/posts/new?material_id=<?= (int)$row['id'] ?>"><?= te('social.material.add_post') ?></a>
  <?php endif; ?>
</div>

<p class="muted">
  <?= te('social.status.' . (string)$row['status']) ?>
  · <?= te('social.editorial.' . (string)($row['editorial_status'] ?? 'unreviewed')) ?>
  · <?= te('social.kind.' . (((string)($row['material_kind'] ?? '') !== '') ? (string)$row['material_kind'] : 'source')) ?>
  <?php if ((int)($row['priority'] ?? 0) !== 0): ?>
    · <?= te('social.material.field.priority') ?>: <?= (int)$row['priority'] ?>
  <?php endif; ?>
  <?php if (!empty($row['used'])): ?>
    · <?= !empty($row['used_indirect']) && (int)$row['posts_count'] < 1
      ? te('social.material.used_indirect')
      : te('social.backlog.used_yes', ['n' => (string)(int)$row['posts_count']]) ?>
  <?php endif; ?>
</p>
<?php if (trim((string)($row['summary'] ?? '')) !== ''): ?>
  <p><strong><?= te('social.material.field.summary') ?>:</strong> <?= e((string)$row['summary']) ?></p>
<?php endif; ?>
<?php if (trim((string)($row['editorial_reason'] ?? '')) !== ''): ?>
  <p class="muted"><?= te('social.material.field.editorial_reason') ?>: <?= e((string)$row['editorial_reason']) ?></p>
<?php endif; ?>
<?php if (trim((string)$row['description']) !== ''): ?>
  <p><?= e_nl((string)$row['description']) ?></p>
<?php endif; ?>
<?php if (!empty($row['tags']) && is_array($row['tags'])): ?>
  <p class="muted"><?= te('social.material.field.tags') ?>:
    <?php
    $bits = [];
    foreach ($row['tags'] as $t) {
        if (is_array($t)) {
            $bits[] = (string)($t['name'] ?? '');
        } else {
            $bits[] = (string)$t;
        }
    }
    echo e(implode(', ', array_filter($bits)));
    ?>
  </p>
<?php endif; ?>
<?php if ($series !== []): ?>
  <p class="muted"><?= te('social.menu.series') ?>:
    <?php foreach ($series as $i => $s): ?>
      <?= $i > 0 ? ', ' : '' ?><a href="/social/series/<?= (int)$s['id'] ?>/edit"><?= e((string)$s['title']) ?></a>
    <?php endforeach; ?>
  </p>
<?php endif; ?>
<?php if (trim((string)$row['source_text']) !== ''): ?>
  <h3><?= te('social.material.field.source_text') ?></h3>
  <div class="prose"><?= e_nl((string)$row['source_text']) ?></div>
<?php endif; ?>

<h2><?= te('social.relations.title') ?></h2>
<?php if ($relations === []): ?>
  <p class="muted"><?= te('social.relations.empty') ?></p>
<?php else: ?>
  <ul class="social-relations">
    <?php foreach ($relations as $r): ?>
      <li>
        <span class="muted"><?= te('social.relation.' . (string)$r['relation_type']) ?>
          (<?= $r['direction'] === 'out' ? te('social.relations.out') : te('social.relations.in') ?>)</span>
        → <a href="/social/materials/<?= (int)$r['other_material_id'] ?>"><?= e((string)$r['other_title'] !== '' ? (string)$r['other_title'] : ('#' . (int)$r['other_material_id'])) ?></a>
        <?php if ($canEdit): ?>
          <form method="post" class="inline" onsubmit="return confirm(<?= tj('social.confirm.delete') ?>);">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="relation_delete">
            <input type="hidden" name="relation_id" value="<?= (int)$r['id'] ?>">
            <button type="submit" class="btn-secondary"><?= te('core.common.delete') ?></button>
          </form>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
<?php endif; ?>
<?php if ($canEdit): ?>
<form method="post" class="form-grid" style="margin-top:1rem">
  <?= Csrf::field() ?>
  <input type="hidden" name="action" value="relation_create">
  <input type="hidden" name="source_material_id" value="<?= (int)$row['id'] ?>">
  <fieldset>
    <legend><?= te('social.relations.add') ?></legend>
    <label><?= te('social.relations.field.target') ?>
      <input type="number" name="target_material_id" min="1" required>
    </label>
    <label><?= te('social.relations.field.type') ?>
      <select name="relation_type">
        <?php foreach (SocialMaterialRelationsRepository::TYPES as $tp): ?>
          <option value="<?= e($tp) ?>"><?= te('social.relation.' . $tp) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('social.relations.field.notes') ?>
      <input type="text" name="notes">
    </label>
  </fieldset>
  <div class="page-actions">
    <button type="submit" class="btn-secondary"><?= te('social.relations.add') ?></button>
  </div>
</form>
<?php endif; ?>

<h2><?= te('social.material.versions') ?></h2>
<?php if ($posts === []): ?>
  <p class="muted"><?= te('social.material.no_posts') ?></p>
<?php else: ?>
  <table class="table">
    <thead>
      <tr>
        <th><?= te('social.post.field.title') ?></th>
        <th><?= te('social.post.field.locale') ?></th>
        <th><?= te('social.post.field.channel') ?></th>
        <th><?= te('social.post.field.format') ?></th>
        <th><?= te('social.post.field.status') ?></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($posts as $p): ?>
        <tr>
          <td><a href="/social/posts/<?= (int)$p['id'] ?>"><?= e((string)($p['title'] !== '' ? $p['title'] : ('#' . $p['id']))) ?></a></td>
          <td><?= e((string)$p['locale']) ?></td>
          <td><?= e((string)($p['channel_name'] ?? '')) ?></td>
          <td><?= te('social.format.' . (string)$p['format']) ?></td>
          <td><?= te('social.status.' . (string)$p['content_status']) ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
