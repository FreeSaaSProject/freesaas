<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var int $total */
/** @var string $q */
/** @var string $enabled */
/** @var int $tagId */
/** @var array<int,string> $tags */
/** @var array<string,string> $has */
/** @var bool $canEdit */
$path = '/crm/companies';
$listId = 'crm_companies';
$showAll = !empty($showAll);
$tagId = (int)($tagId ?? 0);
$tags = is_array($tags ?? null) ? $tags : [];
$has = is_array($has ?? null) ? $has : [];
$pager = ListQuery::pager((int)$total, (int)$page, (int)$perPage, $path, $filters, $showAll);
$colSpan = 6 + BulkActions::colSpanExtra($listId);
$actionUrl = ListQuery::url($path, $filters, []);

$completeness = [
    'has_inn' => ['label' => t('crm.col.inn'), 'short' => t('crm.complete.short.inn')],
    'has_email' => ['label' => t('crm.col.email'), 'short' => t('crm.complete.short.email')],
    'has_phone' => ['label' => t('crm.col.phone'), 'short' => t('crm.complete.short.phone')],
    'has_website' => ['label' => t('crm.col.website'), 'short' => t('crm.complete.short.website')],
    'has_address' => ['label' => t('crm.col.address'), 'short' => t('crm.complete.short.address')],
    'has_contact' => ['label' => t('crm.col.contact_person'), 'short' => t('crm.complete.short.contact')],
];
?>
<section class="page-head">
  <?php if ($canEdit): ?>
  <div class="page-head-row">
    <div></div>
    <div class="page-actions">
      <a class="btn-primary" href="/crm/companies/new"><?= te('crm.companies.new') ?></a>
    </div>
  </div>
  <?php endif; ?>
</section>
<?php if (!empty($bulkFlash)): ?><?= BulkActions::flashHtml($bulkFlash) ?><?php endif; ?>
<form class="filters crm-companies-filters" method="get" action="<?= e($path) ?>" data-auto-filter>
  <?= ListQuery::sortHiddenInputs($sort, $dir, (int)$perPage) ?>
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('crm.companies.search') ?>" data-filter-debounce>
  <select name="enabled" data-auto-submit>
    <option value="1"<?= $enabled === '1' ? ' selected' : '' ?>><?= te('crm.filter.enabled') ?></option>
    <option value=""<?= $enabled === '' ? ' selected' : '' ?>><?= te('crm.filter.all') ?></option>
    <option value="0"<?= $enabled === '0' ? ' selected' : '' ?>><?= te('core.common.no') ?></option>
  </select>
  <?php if ($tags): ?>
  <select name="tag_id" data-auto-submit>
    <option value="0"><?= te('crm.filter.all_tags') ?></option>
    <?php foreach ($tags as $tid => $tname): ?>
      <option value="<?= (int)$tid ?>"<?= $tagId === (int)$tid ? ' selected' : '' ?>><?= e($tname) ?></option>
    <?php endforeach; ?>
  </select>
  <?php endif; ?>
  <select name="has_deals" data-auto-submit title="<?= te('crm.filter.has_deals') ?>">
    <option value=""><?= te('crm.filter.has_deals_any') ?></option>
    <option value="1"<?= ($has['has_deals'] ?? '') === '1' ? ' selected' : '' ?>><?= te('crm.filter.has_deals_yes') ?></option>
    <option value="0"<?= ($has['has_deals'] ?? '') === '0' ? ' selected' : '' ?>><?= te('crm.filter.has_deals_no') ?></option>
  </select>
  <?php foreach ($completeness as $key => $meta): ?>
  <select name="<?= e($key) ?>" data-auto-submit title="<?= e($meta['label']) ?>">
    <option value=""><?= e($meta['label']) ?>: <?= te('crm.filter.any') ?></option>
    <option value="1"<?= ($has[$key] ?? '') === '1' ? ' selected' : '' ?>><?= e($meta['label']) ?>: <?= te('crm.filter.present') ?></option>
    <option value="0"<?= ($has[$key] ?? '') === '0' ? ' selected' : '' ?>><?= e($meta['label']) ?>: <?= te('crm.filter.absent') ?></option>
  </select>
  <?php endforeach; ?>
</form>
<?= $pager ?>
<?= BulkActions::beginForm($listId, $actionUrl) ?>
<?= BulkActions::bar($listId) ?>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <?= BulkActions::th($listId) ?>
        <?= ListQuery::sortTh('ID', 'id', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('crm.col.name'), 'name', $sort, $dir, $path, $filters) ?>
        <th class="crm-complete-th" aria-label="<?= te('crm.col.completeness') ?>">
          <span class="crm-complete-head">
            <?php foreach ($completeness as $key => $meta): ?>
              <?php
                $isActive = $sort === $key;
                $nextDir = ($isActive && $dir === 'asc') ? 'desc' : 'asc';
                $href = ListQuery::url($path, $filters, ['sort' => $key, 'dir' => $nextDir, 'page' => 1]);
                $mark = $isActive ? ($dir === 'asc' ? ' ↑' : ' ↓') : '';
              ?>
              <a class="crm-complete-sort<?= $isActive ? ' is-active' : '' ?>"
                 href="<?= e($href) ?>"
                 title="<?= e($meta['label']) ?>"><?= e($meta['short']) ?><?= e($mark) ?></a>
            <?php endforeach; ?>
          </span>
        </th>
        <th><?= te('crm.col.tags') ?></th>
        <?= ListQuery::sortTh(t('crm.col.deals'), 'deals_count', $sort, $dir, $path, $filters) ?>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($items as $c): ?>
      <?php
        $dealsCount = (int)($c['deals_count'] ?? 0);
        $tagNames = is_array($c['tag_names'] ?? null) ? $c['tag_names'] : [];
      ?>
      <tr>
        <?= BulkActions::td($listId, (int)$c['id']) ?>
        <td class="muted"><a href="/crm/companies/<?= (int)$c['id'] ?>"><?= (int)$c['id'] ?></a></td>
        <td><a href="/crm/companies/<?= (int)$c['id'] ?>"><?= e((string)$c['name']) ?></a></td>
        <td>
          <span class="crm-complete" role="list">
            <?php foreach ($completeness as $key => $meta): ?>
              <?php $ok = !empty($c[$key]); ?>
              <span class="crm-complete-item<?= $ok ? ' is-on' : ' is-off' ?>"
                    role="listitem"
                    title="<?= e($meta['label'] . ': ' . ($ok ? t('crm.filter.present') : t('crm.filter.absent'))) ?>">
                <span class="crm-complete-mark" aria-hidden="true"><?= e($meta['short']) ?></span>
                <span class="visually-hidden"><?= e($meta['label']) ?>: <?= $ok ? te('crm.filter.present') : te('crm.filter.absent') ?></span>
              </span>
            <?php endforeach; ?>
          </span>
        </td>
        <td class="crm-tags-cell">
          <?php if ($tagNames === []): ?>
            <span class="muted">—</span>
          <?php else: ?>
            <?php foreach ($tagNames as $tn): ?>
              <span class="pill"><?= e((string)$tn) ?></span>
            <?php endforeach; ?>
          <?php endif; ?>
        </td>
        <td>
          <?php if ($dealsCount > 0): ?>
            <span class="crm-funnel is-on" title="<?= e(t('crm.companies.deals_count', ['n' => $dealsCount])) ?>">
              <span class="crm-funnel-mark" aria-hidden="true">◇</span>
              <?= (int)$dealsCount ?>
            </span>
          <?php else: ?>
            <span class="crm-funnel is-off" title="<?= te('crm.filter.has_deals_no') ?>">
              <span class="crm-funnel-mark" aria-hidden="true">◇</span>
            </span>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$items): ?>
      <tr><td colspan="<?= (int)$colSpan ?>" class="muted"><?= te('crm.companies.empty') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>
<?= BulkActions::endForm($listId) ?>
<?= $pager ?>
