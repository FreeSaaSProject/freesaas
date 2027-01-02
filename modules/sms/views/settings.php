<?php
declare(strict_types=1);
/** @var array<string,mixed> $cfg */
/** @var array<string,array<string,mixed>> $providers */
/** @var string $message */
/** @var string $error */
$aggregators = is_array($cfg['aggregators'] ?? null) ? $cfg['aggregators'] : [];
?>
<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<form method="post" class="form-grid" autocomplete="off">
  <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
  <label><?= te('sms.settings.provider') ?>
    <select name="provider">
      <option value=""></option>
      <?php foreach ($providers as $id => $p): ?>
        <option value="<?= e((string)$id) ?>"<?= ($cfg['provider'] ?? '') === $id ? ' selected' : '' ?>><?= e(t((string)$p['label_key'])) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><?= te('sms.settings.sender') ?>
    <input type="text" name="sender" value="<?= e((string)($cfg['sender'] ?? '')) ?>" maxlength="11" autocomplete="off">
  </label>
  <?php if ($aggregators === []): ?>
    <p class="muted"><?= te('sms.settings.no_plugins') ?></p>
  <?php endif; ?>
  <?php foreach ($aggregators as $agg): ?>
    <fieldset>
      <legend><?php
        $smsMod = (string)($agg['module'] ?? '');
        if ($smsMod !== '') {
            echo '<span class="hub-brand">' . ModuleIcons::pluginHtml($smsMod, t((string)$agg['label_key']), 'sm') . '</span> ';
        }
        echo e(t((string)$agg['label_key']));
      ?></legend>
      <?php if ((string)($agg['hint_key'] ?? '') !== ''): ?>
        <p class="muted"><?= te((string)$agg['hint_key']) ?></p>
      <?php endif; ?>
      <?php foreach ($agg['fields'] as $field): ?>
        <?php
          $fid = (string)$agg['id'];
          $fkey = (string)$field['key'];
          $secret = !empty($field['secret']);
          $set = !empty($field['set']);
        ?>
        <label><?= te((string)$field['label_key']) ?>
          <?php if ($secret): ?>
            <input type="password" name="cred[<?= e($fid) ?>][<?= e($fkey) ?>]" value="" maxlength="<?= (int)$field['max'] ?>" autocomplete="new-password" placeholder="<?= $set ? te('sms.settings.secret_keep') : '' ?>">
          <?php else: ?>
            <input type="text" name="cred[<?= e($fid) ?>][<?= e($fkey) ?>]" value="<?= e((string)($field['value'] ?? '')) ?>" maxlength="<?= (int)$field['max'] ?>" autocomplete="off">
          <?php endif; ?>
        </label>
        <?php if ($secret && $set): ?>
          <label class="check"><input type="checkbox" name="clear[<?= e($fid) ?>][<?= e($fkey) ?>]" value="1"> <?= te('sms.settings.clear') ?></label>
        <?php endif; ?>
      <?php endforeach; ?>
    </fieldset>
  <?php endforeach; ?>
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
  </div>
</form>
