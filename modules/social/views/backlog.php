<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var int $total */
/** @var string $q */
/** @var string $used */
/** @var string $status */
/** @var string $editorial_status */
/** @var string $sort */
/** @var string $dir */
/** @var int $page */
/** @var int $perPage */
/** @var bool $showAll */
/** @var array $filters */
/** @var string $path */
/** @var string $listId */
/** @var bool $canEdit */
/** @var array|null $bulkFlash */
$active = 'backlog';
$path = (string)($path ?? '/social/backlog');
$listId = (string)($listId ?? 'social_backlog');
$showAll = !empty($showAll);
$canEdit = !empty($canEdit);
$editorial_status = (string)($editorial_status ?? '');
$filters = is_array($filters ?? null) ? $filters : [];
$pager = ListQuery::pager((int)$total, (int)$page, (int)$perPage, $path, $filters, $showAll);
$actionUrl = ListQuery::url($path, $filters, []);
require __DIR__ . '/_nav.php';
?>
<section class="page-head">
  <div class="page-head-row">
    <div>
      <p class="lede"><?= te('social.backlog.lede', ['total' => (string)(int)$total]) ?></p>
    </div>
    <?php if ($canEdit): ?>
    <div class="page-actions">
      <a class="btn-primary" href="/social/materials/new"><?= te('social.backlog.new') ?></a>
    </div>
    <?php endif; ?>
  </div>
</section>

<?php if (!empty($bulkFlash)): ?>
  <?= BulkActions::flashHtml($bulkFlash) ?>
<?php endif; ?>

<form class="filters" method="get" action="<?= e($path) ?>" data-auto-filter>
  <?= ListQuery::sortHiddenInputs($sort, $dir, (int)$perPage) ?>
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('social.backlog.filter.q') ?>" data-filter-debounce>
  <select name="used" data-auto-submit aria-label="<?= te('social.backlog.filter.used') ?>">
    <option value=""><?= te('social.backlog.filter.used_all') ?></option>
    <option value="0"<?= $used === '0' ? ' selected' : '' ?>><?= te('social.backlog.filter.used_no') ?></option>
    <option value="1"<?= $used === '1' ? ' selected' : '' ?>><?= te('social.backlog.filter.used_yes') ?></option>
  </select>
  <select name="status" data-auto-submit aria-label="<?= te('social.material.field.status') ?>">
    <option value=""><?= te('social.backlog.filter.status_backlog') ?></option>
    <?php foreach (SocialMaterialsRepository::STATUSES as $st): ?>
      <option value="<?= e($st) ?>"<?= $status === $st ? ' selected' : '' ?>><?= te('social.status.' . $st) ?></option>
    <?php endforeach; ?>
  </select>
  <select name="editorial_status" data-auto-submit aria-label="<?= te('social.material.field.editorial_status') ?>">
    <option value=""><?= te('social.backlog.filter.editorial_all') ?></option>
    <?php foreach (SocialMaterialsRepository::EDITORIAL_STATUSES as $st): ?>
      <option value="<?= e($st) ?>"<?= $editorial_status === $st ? ' selected' : '' ?>><?= te('social.editorial.' . $st) ?></option>
    <?php endforeach; ?>
  </select>
</form>

<?= $pager ?>

<?php if ($canEdit): ?>
<form method="post" class="form-grid form-wide" style="margin-bottom:1.5rem">
  <?= Csrf::field() ?>
  <input type="hidden" name="action" value="create">
  <fieldset>
    <legend><?= te('social.backlog.quick_create') ?></legend>
    <label><?= te('social.material.field.title') ?>
      <input type="text" name="title" required maxlength="255">
    </label>
    <label><?= te('social.material.field.summary') ?>
      <textarea name="summary" rows="2" maxlength="500"></textarea>
    </label>
    <label><?= te('social.material.field.description') ?>
      <textarea name="description" rows="3"></textarea>
    </label>
    <label><?= te('social.material.field.author_name') ?>
      <input type="text" name="author_name" maxlength="255" placeholder="<?= te('social.material.field.author_name_hint') ?>">
    </label>
    <label><?= te('social.material.field.sources') ?>
      <textarea name="sources" rows="2" placeholder="<?= te('social.material.field.sources_hint') ?>"></textarea>
    </label>
  </fieldset>
  <div class="page-actions">
    <button type="submit" class="btn-primary"><?= te('social.btn.create') ?></button>
  </div>
</form>
<?php endif; ?>

<?php if ($items === []): ?>
  <p class="muted"><?= te('social.backlog.empty') ?></p>
<?php else: ?>
<?= BulkActions::beginForm($listId, $actionUrl) ?>
<?= BulkActions::bar($listId) ?>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <?= BulkActions::th($listId) ?>
        <?= ListQuery::sortTh('ID', 'id', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('social.material.field.title'), 'title', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('social.material.field.author_name'), 'author', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('social.material.field.editorial_status'), 'editorial_status', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('social.material.field.priority'), 'priority', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('social.material.field.status'), 'status', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('social.material.col.posts'), 'posts', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('social.material.col.created'), 'created', $sort, $dir, $path, $filters) ?>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($items as $m): ?>
        <tr>
          <?= BulkActions::td($listId, (int)$m['id']) ?>
          <td class="muted">
            <?php if ($canEdit): ?>
              <a href="/social/materials/<?= (int)$m['id'] ?>/edit"><?= (int)$m['id'] ?></a>
            <?php else: ?>
              <?= (int)$m['id'] ?>
            <?php endif; ?>
          </td>
          <td>
            <a href="/social/materials/<?= (int)$m['id'] ?>"><?= e((string)$m['title']) ?></a>
            <?php if (trim((string)($m['summary'] ?? '')) !== ''): ?>
              <div class="muted small"><?= e((string)$m['summary']) ?></div>
            <?php endif; ?>
          </td>
          <td><?= e((string)($m['author_name'] ?? '')) ?></td>
          <td><?= te('social.editorial.' . (string)($m['editorial_status'] ?? 'unreviewed')) ?></td>
          <td><?= (int)($m['priority'] ?? 0) ?></td>
          <td><?= te('social.status.' . (string)$m['status']) ?></td>
          <td><?= !empty($m['used']) ? te('social.backlog.used_yes', ['n' => (string)(int)$m['posts_count']]) : te('social.backlog.used_no') ?></td>
          <td class="muted"><?= (int)$m['dt_create'] > 0 ? e(date('d.m.Y H:i', (int)$m['dt_create'])) : '—' ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?= BulkActions::endForm($listId) ?>
<?php endif; ?>
