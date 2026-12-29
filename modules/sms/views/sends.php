<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var int $total */
/** @var int $page */
?>
<section class="page-head"><p class="lede"><?= te('sms.sends.lede') ?></p></section>
<?php if ($items === []): ?>
  <p class="muted"><?= te('sms.sends.empty') ?></p>
<?php else: ?>
<table class="data-table">
  <thead>
    <tr>
      <th>ID</th>
      <th><?= te('sms.col.phone') ?></th>
      <th><?= te('sms.col.status') ?></th>
      <th><?= te('sms.col.text') ?></th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($items as $row): ?>
    <tr>
      <td><?= (int)$row['ID'] ?></td>
      <td><?= e((string)$row['PHONE']) ?></td>
      <td><?= (int)$row['STATUS'] ?></td>
      <td><?= e(mb_substr((string)$row['TEXT'], 0, 80)) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<p class="muted"><?= te('sms.sends.pager', ['total' => (string)$total, 'page' => (string)$page]) ?></p>
<?php endif; ?>
