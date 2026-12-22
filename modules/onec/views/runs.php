<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $runs */
/** @var array<int,string> $names */
?>
<p class="muted"><?= te('onec.runs.lede') ?></p>
<?php if ($runs === []): ?>
  <p class="muted"><?= te('onec.runs.empty') ?></p>
<?php else: ?>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th><?= te('onec.col.when') ?></th>
        <th><?= te('onec.col.connection') ?></th>
        <th><?= te('onec.col.kind') ?></th>
        <th><?= te('onec.col.status') ?></th>
        <th><?= te('onec.col.fetched') ?></th>
        <th><?= te('onec.col.applied') ?></th>
        <th><?= te('onec.col.errors') ?></th>
        <th><?= te('onec.col.details') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($runs as $r): ?>
      <?php
      $parts = [];
      foreach ((array)($r['details']['entities'] ?? []) as $eid => $d) {
          $bit = (string)$eid . ': ' . (int)$d['fetched'];
          if ((string)($d['error'] ?? '') !== '') {
              $bit .= ' [' . (string)$d['error'] . ']';
          } elseif ((string)($d['note'] ?? '') !== '') {
              $bit .= ' (' . (string)$d['note'] . ')';
          }
          $parts[] = $bit;
      }
      ?>
      <tr>
        <td><?= e(date('Y-m-d H:i', (int)$r['started_at'])) ?></td>
        <td><?= e($names[(int)$r['connection_id']] ?? '#' . (int)$r['connection_id']) ?></td>
        <td><?= e((string)$r['kind']) ?> <span class="muted">· <?= e((string)$r['data_mode']) ?> · <?= e((string)$r['by']) ?></span></td>
        <td><?= te('onec.status.' . $r['status']) ?></td>
        <td><?= (int)$r['fetched'] ?></td>
        <td><?= (int)$r['created'] + (int)$r['updated'] ?></td>
        <td><?= (int)$r['errors'] ?></td>
        <td class="muted"><?= e(implode('; ', $parts)) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
