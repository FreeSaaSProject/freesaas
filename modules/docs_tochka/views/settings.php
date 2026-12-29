<?php
declare(strict_types=1);
/** @var array{customer_code:string,account_id:string,connection_id:int,invoice_jwt_set:bool} $cfg */
/** @var list<array<string,string>> $accounts */
/** @var list<array{id:int,label:string}> $connections */
/** @var string $message */
/** @var string $error */
$suggested = $cfg['account_id'] !== '' ? $cfg['account_id'] : DocsTochkaSetup::suggestedAccount($accounts);
$selectName = 'account_choice';
?>
<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" class="form-grid form-wide">
  <fieldset>
    <legend><?= te('docs_tochka.settings.sec_api') ?></legend>
    <p class="form-hint"><?= te('docs_tochka.settings.hint') ?></p>
    <?php if ($accounts !== []): ?>
      <?php require __DIR__ . '/_account_select.php'; ?>
    <?php else: ?>
      <p class="muted"><?= te('docs_tochka.wizard.account.empty') ?></p>
    <?php endif; ?>
    <label><?= te('docs_tochka.settings.connection_id') ?>
      <select name="connection_id">
        <option value="0"><?= te('docs_tochka.settings.connection_auto') ?></option>
        <?php foreach ($connections as $c): ?>
          <option value="<?= (int)$c['id'] ?>"<?= (int)$c['id'] === (int)$cfg['connection_id'] ? ' selected' : '' ?>><?= e($c['label']) ?> #<?= (int)$c['id'] ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <p class="form-hint"><?= te('docs_tochka.settings.connection_hint') ?></p>
  </fieldset>
  <details class="docs-tochka-more"<?= $accounts === [] || $cfg['invoice_jwt_set'] ? ' open' : '' ?>>
    <summary><?= te('docs_tochka.settings.advanced') ?></summary>
    <div class="form-grid">
      <label><?= te('docs_tochka.settings.customer_code') ?>
        <input name="customer_code" value="<?= e($cfg['customer_code']) ?>" maxlength="64" autocomplete="off">
      </label>
      <label><?= te('docs_tochka.settings.account_id') ?>
        <input name="account_id" value="<?= e($cfg['account_id']) ?>" maxlength="128" autocomplete="off">
      </label>
      <label><?= te('docs_tochka.settings.invoice_jwt') ?>
        <input type="password" name="invoice_jwt" value="" autocomplete="new-password"
               placeholder="<?= $cfg['invoice_jwt_set'] ? te('docs_tochka.settings.jwt_set') : te('docs_tochka.settings.jwt_empty') ?>">
      </label>
      <p class="form-hint"><?= te('docs_tochka.settings.jwt_hint') ?></p>
      <?php if ($cfg['invoice_jwt_set']): ?>
        <label class="check">
          <input type="checkbox" name="invoice_jwt_clear" value="1">
          <?= te('docs_tochka.settings.jwt_clear') ?>
        </label>
      <?php endif; ?>
    </div>
  </details>
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/docs-tochka/status"><?= te('docs_tochka.menu.status') ?></a>
  </div>
</form>
