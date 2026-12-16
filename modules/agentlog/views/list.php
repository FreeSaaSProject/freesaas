<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var int $total */
/** @var list<array<string,mixed>> $summary */
/** @var array<int,string> $staffOptions */
/** @var array<int,string> $staffNames */
/** @var list<string> $agents */
/** @var string $dateFrom */
/** @var string $dateTo */
/** @var int $userId */
/** @var string $agent */
/** @var string $side */
/** @var bool $tableReady */
/** @var string $sort */
/** @var string $dir */
/** @var int $page */
/** @var int $perPage */
/** @var bool $showAll */
/** @var array $filters */
$path = '/agentlog';
$showAll = !empty($showAll);
$pager = ListQuery::pager((int)$total, (int)$page, (int)$perPage, $path, $filters + ['sort' => $sort, 'dir' => $dir], $showAll);
$sortQuery = $filters;
$userName = static function (int $uid) use ($staffNames): string {
    if ($uid <= 0) {
        return '—';
    }
    return $staffNames[$uid] ?? ('#' . $uid);
};
?>
<?php if (!$tableReady): ?>
  <p class="muted"><?= te('agentlog.not_ready') ?></p>
<?php endif; ?>

<form class="filters" method="get" action="<?= e($path) ?>" data-auto-filter>
  <?= ListQuery::sortHiddenInputs($sort, $dir, (int)$perPage) ?>
  <input type="date" name="date_from" value="<?= e($dateFrom) ?>" title="<?= te('agentlog.filter.date_from') ?>" aria-label="<?= te('agentlog.filter.date_from') ?>">
  <input type="date" name="date_to" value="<?= e($dateTo) ?>" title="<?= te('agentlog.filter.date_to') ?>" aria-label="<?= te('agentlog.filter.date_to') ?>">
  <select name="user_id" aria-label="<?= te('agentlog.filter.user') ?>">
    <option value="0"><?= te('agentlog.filter.all_users') ?></option>
    <?php foreach ($staffOptions as $uid => $uname): ?>
      <option value="<?= (int)$uid ?>"<?= $userId === (int)$uid ? ' selected' : '' ?>><?= e($uname) ?></option>
    <?php endforeach; ?>
  </select>
  <select name="agent" aria-label="<?= te('agentlog.filter.agent') ?>">
    <option value=""><?= te('agentlog.filter.all_agents') ?></option>
    <?php foreach ($agents as $a): ?>
      <option value="<?= e($a) ?>"<?= $agent === $a ? ' selected' : '' ?>><?= e($a) ?></option>
    <?php endforeach; ?>
  </select>
  <select name="side_effect" aria-label="<?= te('agentlog.filter.side_effect') ?>">
    <option value=""><?= te('agentlog.filter.all_effects') ?></option>
    <option value="read"<?= $side === 'read' ? ' selected' : '' ?>><?= te('agentlog.side.read') ?></option>
    <option value="write"<?= $side === 'write' ? ' selected' : '' ?>><?= te('agentlog.side.write') ?></option>
  </select>
</form>

<?php if ($summary !== []): ?>
<h2 class="agentlog-h2"><?= te('agentlog.summary.title') ?></h2>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th><?= te('agentlog.summary.col.staff') ?></th>
        <th><?= te('agentlog.summary.col.calls') ?></th>
        <th><?= te('agentlog.summary.col.reads') ?></th>
        <th><?= te('agentlog.summary.col.writes') ?></th>
        <th><?= te('agentlog.summary.col.errors') ?></th>
        <th><?= te('agentlog.summary.col.last') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($summary as $s): ?>
      <tr>
        <td><strong><?= e($userName((int)$s['user_id'])) ?></strong></td>
        <td><?= (int)$s['calls'] ?></td>
        <td><?= (int)$s['reads'] ?></td>
        <td><?= (int)$s['writes'] ?></td>
        <td><?= (int)$s['errors'] > 0 ? '<span class="agentlog-err">' . (int)$s['errors'] . '</span>' : '0' ?></td>
        <td class="muted"><?= e((string)$s['last_at']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<h2 class="agentlog-h2"><?= te('agentlog.journal.title') ?></h2>
<?= $pager ?>

<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <?= ListQuery::sortTh(t('agentlog.col.when'), 'dt', $sort, $dir, $path, $sortQuery) ?>
        <th><?= te('agentlog.col.staff') ?></th>
        <th><?= te('agentlog.col.agent') ?></th>
        <?= ListQuery::sortTh(t('agentlog.col.op'), 'op', $sort, $dir, $path, $sortQuery) ?>
        <th><?= te('agentlog.col.effect') ?></th>
        <th><?= te('agentlog.col.result') ?></th>
        <?= ListQuery::sortTh(t('agentlog.col.duration'), 'dur', $sort, $dir, $path, $sortQuery) ?>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($items as $row): ?>
      <tr>
        <td class="muted"><?= e((string)$row['created_at']) ?></td>
        <td><?= e($userName((int)$row['user_id'])) ?></td>
        <td><?= e((string)$row['agent_label']) ?></td>
        <td>
          <strong><?= e((string)$row['op_id']) ?></strong>
          <div class="muted"><?= e(trim((string)$row['method'] . ' ' . (string)$row['path'])) ?></div>
        </td>
        <td><span class="agentlog-badge agentlog-<?= $row['side_effect'] === 'write' ? 'write' : 'read' ?>"><?= te('agentlog.side.' . ($row['side_effect'] === 'write' ? 'write' : 'read')) ?></span></td>
        <td>
          <?php if ($row['ok']): ?>
            <span class="agentlog-ok"><?= te('agentlog.result.ok') ?></span>
          <?php else: ?>
            <span class="agentlog-err"><?= te('agentlog.result.error') ?></span>
            <?php if ($row['error_code'] !== ''): ?><div class="muted"><?= e((string)$row['error_code']) ?></div><?php endif; ?>
          <?php endif; ?>
        </td>
        <td class="muted"><?= (int)$row['duration_ms'] ?> <?= te('agentlog.unit.ms') ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($items === []): ?>
      <tr><td colspan="7" class="muted"><?= te('agentlog.empty') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>

<?= $pager ?>
