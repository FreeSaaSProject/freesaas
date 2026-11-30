<?php
declare(strict_types=1);
/** @var array<string,mixed> $branch */
/** @var list<array<string,mixed>> $rows */
/** @var string $q */
/** @var string $message */
/** @var string $error */
$bid = (int)($branch['id'] ?? 0);
$path = '/branches/' . $bid . '/catalog';
$priceField = (string)($branch['price_field'] ?? 'price');
?>
<section class="page-head">
  <div class="page-head-row">
    <h1><?= e(t('branches.catalog.title', ['name' => (string)($branch['name'] ?? '')])) ?></h1>
    <div class="page-actions">
      <a class="btn-secondary" href="/branches/<?= $bid ?>/edit"><?= te('branches.catalog.back_to_branch') ?></a>
    </div>
  </div>
  <p class="muted"><?= e(t('branches.catalog.hint', ['field' => $priceField])) ?></p>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form class="filters" method="get" action="<?= e($path) ?>" data-auto-filter>
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('branches.catalog.search') ?>" data-filter-debounce>
</form>

<form method="post" action="<?= e($path) ?>">
  <input type="hidden" name="action" value="save">
  <div class="table-wrap">
    <table class="data branch-matrix-table">
      <thead>
        <tr>
          <th>ID</th>
          <th><?= te('branches.catalog.col.product') ?></th>
          <th><?= te('branches.catalog.col.category') ?></th>
          <th><?= te('branches.catalog.col.base_price') ?></th>
          <th><?= te('branches.catalog.col.state') ?></th>
          <th><?= te('branches.catalog.col.override') ?></th>
          <th><?= te('branches.catalog.col.effective') ?></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($rows as $r):
        $pid = (int)$r['id'];
        $st = (int)$r['state'];
        $ovVal = $r['price_override'] !== null ? (string)$r['price_override'] : '';
      ?>
        <tr>
          <td class="muted"><a href="/products/<?= $pid ?>/edit"><?= $pid ?></a></td>
          <td><?= e((string)$r['name']) ?></td>
          <td class="muted"><?= e((string)$r['category_name']) ?></td>
          <td><?= number_format((float)$r['base_price'], 2, '.', ' ') ?></td>
          <td>
            <select name="state[<?= $pid ?>]">
              <option value="-1"<?= $st === -1 ? ' selected' : '' ?>><?= te('branches.catalog.state.inherit') ?></option>
              <option value="1"<?= $st === 1 ? ' selected' : '' ?>><?= te('branches.catalog.state.on') ?></option>
              <option value="0"<?= $st === 0 ? ' selected' : '' ?>><?= te('branches.catalog.state.off') ?></option>
            </select>
          </td>
          <td>
            <input type="number" step="0.01" min="0" name="price_override[<?= $pid ?>]" value="<?= e($ovVal) ?>" placeholder="—">
          </td>
          <td>
            <?php if (!empty($r['effective_allowed'])): ?>
              <strong><?= number_format((float)$r['effective_price'], 2, '.', ' ') ?></strong>
              <span class="muted">(<?= te('branches.catalog.effective_on') ?>)</span>
            <?php else: ?>
              <span class="muted"><?= te('branches.catalog.effective_off') ?></span>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?>
        <tr><td colspan="7" class="muted"><?= te('core.common.empty') ?></td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>

  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
  </div>
</form>

<form method="post" action="<?= e($path) ?>" onsubmit="return confirm(<?= tj('branches.catalog.reset_confirm') ?>);" style="margin-top:0.75rem;">
  <input type="hidden" name="action" value="reset">
  <button class="btn-secondary" type="submit"><?= te('branches.catalog.reset_all') ?></button>
</form>
