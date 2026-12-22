<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $packs */
/** @var list<array<string,string>> $errors */
/** @var array<string,mixed> $custom */
/** @var list<string> $classes */
/** @var array<string,mixed>|null $testResult */
/** @var string $testText */
$path = '/security/patterns';
$className = static fn (string $c): string => t('security.class.' . $c);
?>
<p class="muted"><?= te('security.patterns.intro') ?></p>
<p class="muted"><?= te('security.patterns.limits') ?></p>

<h2 class="security-h2"><?= te('security.patterns.test.title') ?></h2>
<form method="post" action="<?= e($path) ?>">
  <input type="hidden" name="action" value="test">
  <textarea name="text" rows="5" class="security-wide" placeholder="<?= te('security.patterns.test.placeholder') ?>"><?= e($testText) ?></textarea>
  <div class="page-actions"><button type="submit" class="btn"><?= te('security.patterns.test.run') ?></button></div>
</form>
<?php if ($testResult !== null): ?>
  <p>
    <?php if ($testResult['classes'] === []): ?>
      <?= te('security.patterns.test.none') ?>
    <?php else: ?>
      <?= te('security.patterns.test.found') ?>
      <?php foreach ($testResult['classes'] as $c => $n): ?>
        <span class="security-badge security-sev-warn"><?= e($className((string)$c)) ?>: <?= (int)$n ?></span>
      <?php endforeach; ?>
    <?php endif; ?>
  </p>
  <?php if ($testResult['masked_counts'] !== []): ?>
    <p class="muted"><?= te('security.patterns.test.masked') ?></p>
    <pre class="security-pre"><?= e((string)$testResult['masked']) ?></pre>
  <?php endif; ?>
<?php endif; ?>

<h2 class="security-h2"><?= te('security.patterns.packs') ?></h2>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th><?= te('security.patterns.col.pack') ?></th>
        <th><?= te('security.patterns.col.source') ?></th>
        <th><?= te('security.patterns.col.rules') ?></th>
        <th><?= te('security.patterns.col.state') ?></th>
        <th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($packs as $p): ?>
      <tr>
        <td><strong><?= e((string)$p['name']) ?></strong> <code><?= e((string)$p['id']) ?></code><br><span class="muted"><?= e((string)$p['description']) ?></span></td>
        <td><?= te('security.patterns.source.' . (string)$p['source']) ?> <span class="muted"><?= e((string)$p['file']) ?></span></td>
        <td><?= (int)$p['rules'] ?><?php if ((int)$p['errors'] > 0): ?> <span class="security-badge security-sev-alert"><?= (int)$p['errors'] ?> <?= te('security.patterns.broken') ?></span><?php endif; ?></td>
        <td><span class="security-badge <?= $p['enabled'] ? 'security-posture-ok' : 'security-posture-attention' ?>"><?= te($p['enabled'] ? 'security.patterns.on' : 'security.patterns.off') ?></span></td>
        <td>
          <form method="post" action="<?= e($path) ?>">
            <input type="hidden" name="action" value="toggle_pack">
            <input type="hidden" name="pack" value="<?= e((string)$p['id']) ?>">
            <button type="submit" class="btn btn-small"><?= te($p['enabled'] ? 'security.patterns.disable' : 'security.patterns.enable') ?></button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php if ($errors !== []): ?>
<h2 class="security-h2"><?= te('security.patterns.errors') ?></h2>
<ul>
  <?php foreach ($errors as $er): ?>
    <li><code><?= e($er['pack'] . ($er['id'] !== '' ? '.' . $er['id'] : '')) ?></code>: <?= e($er['error']) ?></li>
  <?php endforeach; ?>
</ul>
<?php endif; ?>

<h2 class="security-h2"><?= te('security.patterns.custom.title') ?></h2>
<p class="muted"><?= te('security.patterns.custom.hint') ?></p>
<?php $rows = array_merge(
    array_map(static fn ($r) => ['kind' => 'regex'] + (array)$r, (array)$custom['patterns']),
    array_map(static fn ($r) => ['kind' => 'terms'] + (array)$r, (array)$custom['terms'])
); ?>
<?php if ($rows === []): ?>
  <p class="muted"><?= te('security.patterns.custom.empty') ?></p>
<?php else: ?>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th>ID</th>
        <th><?= te('security.patterns.col.class') ?></th>
        <th><?= te('security.patterns.col.rule') ?></th>
        <th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><code><?= e((string)($r['id'] ?? '')) ?></code></td>
        <td><?= e($className((string)($r['class'] ?? ''))) ?></td>
        <td class="muted">
          <?php if ($r['kind'] === 'terms'): ?>
            <?= te('security.patterns.kind.terms') ?>: <?= e(implode(', ', array_slice((array)($r['words'] ?? []), 0, 12))) ?>
          <?php else: ?>
            <code><?= e((string)($r['regex'] ?? '')) ?></code>
            <?php if (($r['weight'] ?? '') === 'weak'): ?> · <?= te('security.patterns.weak') ?><?php endif; ?>
          <?php endif; ?>
        </td>
        <td>
          <form method="post" action="<?= e($path) ?>">
            <input type="hidden" name="action" value="delete_rule">
            <input type="hidden" name="id" value="<?= e((string)($r['id'] ?? '')) ?>">
            <button type="submit" class="btn btn-small"><?= te('security.patterns.delete') ?></button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<h3 class="security-h2"><?= te('security.patterns.add.regex') ?></h3>
<form method="post" action="<?= e($path) ?>" class="security-form">
  <input type="hidden" name="action" value="save_rule">
  <input type="hidden" name="kind" value="regex">
  <label>ID <input type="text" name="id" required maxlength="48" pattern="[A-Za-z0-9][A-Za-z0-9_.\-]*"></label>
  <label><?= te('security.patterns.col.class') ?>
    <select name="class">
      <?php foreach ($classes as $c): ?><option value="<?= e($c) ?>"><?= e($className($c)) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label><?= te('security.patterns.field.regex') ?> <input type="text" name="regex" required maxlength="600" class="security-wide"></label>
  <label><?= te('security.patterns.field.flags') ?> <input type="text" name="flags" maxlength="3" size="4" placeholder="i"></label>
  <label><?= te('security.patterns.field.mask') ?> <input type="text" name="mask" maxlength="24" size="10" placeholder="[id]"></label>
  <label><?= te('security.patterns.field.weight') ?>
    <select name="weight"><option value="strong"><?= te('security.patterns.strong') ?></option><option value="weak"><?= te('security.patterns.weak') ?></option></select>
  </label>
  <label><?= te('security.patterns.field.validator') ?>
    <select name="validator"><option value="">—</option><option value="luhn">Luhn</option></select>
  </label>
  <div class="page-actions"><button type="submit" class="btn"><?= te('security.patterns.save') ?></button></div>
</form>

<h3 class="security-h2"><?= te('security.patterns.add.terms') ?></h3>
<form method="post" action="<?= e($path) ?>" class="security-form">
  <input type="hidden" name="action" value="save_rule">
  <input type="hidden" name="kind" value="terms">
  <label>ID <input type="text" name="id" required maxlength="48" pattern="[A-Za-z0-9][A-Za-z0-9_.\-]*"></label>
  <label><?= te('security.patterns.col.class') ?>
    <select name="class">
      <?php foreach ($classes as $c): ?><option value="<?= e($c) ?>"><?= e($className($c)) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label><?= te('security.patterns.field.words') ?> <textarea name="words" rows="4" required class="security-wide"></textarea></label>
  <label><?= te('security.patterns.field.flags') ?> <input type="text" name="flags" maxlength="3" size="4" value="i"></label>
  <label><?= te('security.patterns.field.mask') ?> <input type="text" name="mask" maxlength="24" size="10" placeholder="[term]"></label>
  <div class="page-actions"><button type="submit" class="btn"><?= te('security.patterns.save') ?></button></div>
</form>
