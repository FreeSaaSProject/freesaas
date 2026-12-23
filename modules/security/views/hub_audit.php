<?php
declare(strict_types=1);
/** @var array<string,mixed> $audit */
/** @var array<string,array<string,mixed>> $profiles */
/** @var array<string,mixed>|null $preview */
/** @var bool $canApply */
$s = $audit['summary'];
$badge = static function (string $status): string {
    $cls = ['ok' => 'security-posture-ok', 'warn' => 'security-posture-partial', 'fail' => 'security-posture-attention', 'info' => ''][$status] ?? '';

    return '<span class="security-badge ' . $cls . '">' . te('security.audit.status.' . $status) . '</span>';
};
$pid = (string)$audit['profile'];
?>
<p class="muted"><?= te('security.audit.intro') ?></p>

<form method="get" action="/advisor" class="security-form" data-nav-no-ret>
  <input type="hidden" name="tab" value="audit">
  <label><?= te('security.audit.profile') ?>
    <select name="profile" onchange="this.form.submit()">
      <?php foreach ($profiles as $p): ?>
        <option value="<?= e((string)$p['id']) ?>"<?= $p['id'] === $pid ? ' selected' : '' ?>><?= te((string)$p['title']) ?><?= $p['id'] === $audit['applied_profile'] ? ' ✓' : '' ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <noscript><button type="submit" class="btn"><?= te('security.audit.show') ?></button></noscript>
  <?php if (isset($profiles[$pid])): ?><p class="muted"><?= te((string)$profiles[$pid]['description']) ?></p><?php endif; ?>
</form>

<p>
  <?= $badge($audit['verdict'] === 'attention' ? 'warn' : $audit['verdict']) ?>
  <strong><?= te('security.report.verdict.' . $audit['verdict']) ?></strong> ·
  <?= (int)$s['ok'] ?> <?= te('security.audit.status.ok') ?> · <?= (int)$s['warn'] ?> <?= te('security.audit.status.warn') ?> ·
  <?= (int)$s['fail'] ?> <?= te('security.audit.status.fail') ?> · <?= (int)$s['info'] ?> <?= te('security.audit.status.info') ?>
</p>
<p class="page-actions">
  <a class="btn" href="/advisor?tab=audit&amp;profile=<?= e($pid) ?>&amp;format=md" data-nav-no-ret><?= te('security.audit.download') ?></a>
</p>

<?php if ($preview !== null && ($preview['changes'] !== [] || $preview['manual'] !== [])): ?>
<h2 class="security-h2"><?= te('security.audit.preview') ?></h2>
<p class="muted"><?= te('security.audit.preview_hint') ?></p>
<div class="table-wrap">
  <table class="data">
    <thead><tr><th><?= te('security.audit.col.setting') ?></th><th><?= te('security.audit.col.effective') ?></th><th><?= te('security.audit.col.expected') ?></th></tr></thead>
    <tbody>
    <?php foreach (array_merge($preview['changes'], $preview['manual']) as $r): ?>
      <tr>
        <td><code><?= e($r['section'] . '.' . $r['key']) ?></code><?= $r['manual'] ? ' <span class="muted">(' . te('security.audit.manual') . ')</span>' : '' ?></td>
        <td><?= $r['effective'] === '' ? '—' : e($r['effective']) ?></td>
        <td><?= $r['manual'] ? '≠ ' : '' ?><?= e($r['expected']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
<?php if ($canApply): ?>
<form method="post" action="/security/profile" class="security-form" onsubmit="return confirm(<?= tj('security.audit.apply_confirm') ?>)">
  <input type="hidden" name="profile" value="<?= e($pid) ?>">
  <button type="submit" class="btn"><?= te('security.audit.apply') ?></button>
  <span class="muted"><?= te('security.audit.apply_hint') ?></span>
</form>
<?php endif; ?>

<h2 class="security-h2"><?= te('security.audit.checks') ?></h2>
<div class="table-wrap">
  <table class="data">
    <thead><tr><th><?= te('security.report.col.status') ?></th><th><?= te('security.report.col.area') ?></th><th><?= te('security.report.col.message') ?></th><th><?= te('security.report.fix') ?></th></tr></thead>
    <tbody>
    <?php foreach ($audit['checks'] as $c): ?>
      <tr>
        <td><?= $badge((string)$c['status']) ?></td>
        <td class="muted"><?= e((string)$c['area']) ?></td>
        <td><code class="muted"><?= e((string)$c['id']) ?></code><br><?= e((string)$c['message']) ?><?= !empty($c['required']) ? ' <span class="security-badge">' . te('security.report.required') . '</span>' : '' ?></td>
        <td class="muted"><?= e((string)$c['fix']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<h2 class="security-h2"><?= te('security.report.limits') ?></h2>
<ul class="muted">
  <?php foreach ([1, 2, 3, 4] as $i): ?><li><?= te('security.report.limit.' . $i) ?></li><?php endforeach; ?>
</ul>
