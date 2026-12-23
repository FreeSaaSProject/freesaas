<?php
declare(strict_types=1);
/** @var list<array<string,string>> $posture */
?>
<?php if ($posture !== []): ?>
<h2 class="security-h2"><?= te('security.posture.title') ?></h2>
<p class="muted"><?= te('security.posture.note') ?></p>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th><?= te('security.posture.col.setting') ?></th>
        <th><?= te('security.posture.col.current') ?></th>
        <th><?= te('security.posture.col.recommended') ?></th>
        <th><?= te('security.posture.col.status') ?></th>
        <th><?= te('security.posture.col.hint') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($posture as $p): ?>
      <tr>
        <td><code><?= e($p['section'] . '.' . $p['key']) ?></code></td>
        <td><?= e($p['current']) ?></td>
        <td><?= e($p['recommended']) ?></td>
        <td><span class="security-badge security-posture-<?= e($p['status']) ?>"><?= te('security.posture.status.' . $p['status']) ?></span></td>
        <td class="muted"><?= te($p['hint']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
