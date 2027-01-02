<?php
declare(strict_types=1);
/** @var list<array> $items */
$canEditStatuses = Auth::capability('SUPERADMIN_ACCESS');
?>
<section class="page-head">
  <div class="page-head-row">
    <div>
      <p class="lede"><?= t('core.statuses.lede') ?></p>
    </div>
    <?php if ($canEditStatuses): ?>
    <div class="page-actions">
      <a class="btn-primary" href="/statuses/new"><?= te('core.common.add') ?></a>
    </div>
    <?php endif; ?>
  </div>
</section>

<?php
/** @var string $sort */
/** @var string $dir */
/** @var array $filters */
$path = '/statuses';
$sort = $sort ?? 'id';
$dir = $dir ?? 'asc';
$filters = $filters ?? [];
?>

<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <?= ListQuery::sortTh('ID', 'id', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('core.statuses.col_name'), 'name', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('core.statuses.col_type'), 'type', $sort, $dir, $path, $filters) ?>
        <th><?= te('core.statuses.col_flags') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($items as $s): ?>
      <?php
        $flags = [];
        if (!empty($s['SUPERADMIN_ACCESS'])) $flags[] = 'super';
        if (!empty($s['CONTROL_ACCESS'])) $flags[] = 'control';
        foreach (StatusesRepository::registeredFieldGroups() as $group) {
            if (!StatusesRepository::groupVisible((string)($group['when'] ?? ''))) {
                continue;
            }
            $on = false;
            foreach ($group['fields'] as $field) {
                $key = (string)($field['key'] ?? '');
                if ($key !== '' && !empty($s[$key])) {
                    $on = true;
                    break;
                }
            }
            if ($on) {
                $flags[] = (string)$group['when'];
            }
        }
        $type = !empty($s['ASSIST_STA']) ? t('core.statuses.type_partner') : t('core.statuses.type_staff');
      ?>
      <tr>
        <td class="muted"><?php if ($canEditStatuses): ?><a href="/statuses/<?= (int)$s['ID'] ?>/edit"><?= (int)$s['ID'] ?></a><?php else: ?><?= (int)$s['ID'] ?><?php endif; ?></td>
        <td>
          <?= e((string)$s['NAME']) ?>
          <?php if (empty($s['ENABLED'])): ?>
            <span class="pill off"><?= te('core.common.off') ?></span>
          <?php endif; ?>
        </td>
        <td><?= e($type) ?></td>
        <td class="muted"><?= e($flags ? implode(', ', $flags) : '—') ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$items): ?>
      <tr><td colspan="4" class="muted"><?= te('core.statuses.empty') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>
