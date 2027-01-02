<?php
declare(strict_types=1);
/** @var list<array{id:int,name:string,login:string}> $eligible */
/** @var string $error */
/** @var array<string,mixed> $form */
?>
<section class="page-head">
  <h1><?= te('ai_employees.new.title') ?></h1>
  <p class="muted"><?= te('ai_employees.new.lead') ?></p>
</section>

<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<?php if ($eligible === []): ?>
  <p class="muted"><?= te('ai_employees.new.no_users') ?></p>
<?php endif; ?>

<form method="post" action="/ai-employees/new" class="form-grid form-wide">
  <label><?= te('ai_employees.new.user') ?>
    <select name="user_id" required>
      <option value=""><?= te('ai_employees.new.user_pick') ?></option>
      <?php foreach ($eligible as $u): ?>
        <option value="<?= (int)$u['id'] ?>"<?= (string)($form['user_id'] ?? '') === (string)$u['id'] ? ' selected' : '' ?>>
          <?= e(UsersRepository::staffOptionLabel($u)) ?> (<?= e($u['login']) ?>)
        </option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><?= te('ai_employees.field.display_name') ?>
    <input name="display_name" maxlength="191" value="<?= e((string)($form['display_name'] ?? '')) ?>">
  </label>
  <label><?= te('ai_employees.field.role_title') ?>
    <input name="role_title" maxlength="191" value="<?= e((string)($form['role_title'] ?? '')) ?>">
  </label>
  <label><?= te('ai_employees.field.department') ?>
    <input name="department" maxlength="191" value="<?= e((string)($form['department'] ?? '')) ?>">
  </label>
  <label><?= te('ai_employees.field.manager') ?>
    <?php $mgrSel = (string)($form['manager_user_id'] ?? (string)(int)Auth::userId()); ?>
    <select name="manager_user_id">
      <option value="0"><?= te('ai_employees.field.manager_none') ?></option>
      <?php foreach (UsersRepository::staffNamesIncluding([(int)$mgrSel]) as $mid => $mname): ?>
        <option value="<?= (int)$mid ?>"<?= $mgrSel === (string)$mid ? ' selected' : '' ?>><?= e((string)$mname) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><?= te('ai_employees.field.timezone') ?>
    <input name="timezone" maxlength="64" value="<?= e((string)($form['timezone'] ?? 'Europe/Moscow')) ?>">
  </label>
  <label><?= te('ai_employees.field.locale') ?>
    <select name="locale">
      <option value="ru"<?= ($form['locale'] ?? 'ru') === 'ru' ? ' selected' : '' ?>>ru</option>
      <option value="en"<?= ($form['locale'] ?? '') === 'en' ? ' selected' : '' ?>>en</option>
    </select>
  </label>
  <label class="wide"><?= te('ai_employees.field.persona') ?>
    <textarea name="persona_md" rows="6"><?= e((string)($form['persona_md'] ?? '')) ?></textarea>
  </label>
  <label class="wide"><?= te('ai_employees.field.instructions') ?>
    <textarea name="instructions_md" rows="8"><?= e((string)($form['instructions_md'] ?? '')) ?></textarea>
  </label>
  <label class="check">
    <input type="checkbox" name="disclose" value="1"<?= !isset($form['disclose']) || !empty($form['disclose']) ? ' checked' : '' ?>>
    <?= te('ai_employees.field.disclose') ?>
  </label>
  <label class="check">
    <input type="checkbox" name="allow_self_persona_edit" value="1"<?= !empty($form['allow_self_persona_edit']) ? ' checked' : '' ?>>
    <?= te('ai_employees.field.allow_self_persona_edit') ?>
  </label>
  <p class="muted wide"><?= te('ai_employees.new.grant_hint') ?></p>
  <div class="page-actions">
    <button class="btn-primary" type="submit"<?= $eligible === [] ? ' disabled' : '' ?>><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/ai-employees"><?= te('core.common.cancel') ?></a>
  </div>
</form>
