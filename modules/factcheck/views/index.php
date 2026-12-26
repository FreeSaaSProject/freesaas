<?php
declare(strict_types=1);
/** @var list<array{id:int,dt:int,items:list<array<string,mixed>>}> $rows @var bool $one @var string $text @var string $error */
?>
<section class="page-head"><p class="lede"><?= te('factcheck.lede') ?></p></section>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<form method="post" class="form-grid">
  <input type="hidden" name="action" value="check">
  <label><?= te('factcheck.field.text') ?><textarea name="text" rows="4" maxlength="8000" required><?= e($text) ?></textarea></label>
  <div class="page-actions"><button class="btn-primary" type="submit"><?= te('factcheck.btn.check') ?></button></div>
</form>

<h2><?= te('factcheck.history') ?></h2>
<?php if ($rows === []): ?><p class="muted"><?= te('factcheck.empty') ?></p><?php endif; ?>
<?php foreach ($rows as $r): ?>
  <section class="factcheck-row">
    <div class="factcheck-head">
      <a href="/factcheck?id=<?= (int)$r['id'] ?>"><?= e(date('d.m.Y H:i', $r['dt'])) ?></a>
      <form method="post" class="inline" onsubmit="return confirm(<?= e(tj('factcheck.delete_confirm')) ?>)">
        <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
        <button class="btn-ghost btn-sm" type="submit"><?= te('core.common.delete') ?></button>
      </form>
    </div>
    <?= FactCheck::html($r['items']) ?>
  </section>
<?php endforeach; ?>
