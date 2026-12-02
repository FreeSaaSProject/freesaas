<?php
declare(strict_types=1);
/** @var string $message */
/** @var string $error */
/** @var array<string,mixed> $values */
/** @var int $pending */
/** @var list<array<string,mixed>> $accounts */
/** @var string $settingsTab */
/** @var list<array{id:int,label:string}> $employees */
$values = is_array($values ?? null) ? $values : [];
$accounts = is_array($accounts ?? null) ? $accounts : [];
$employees = is_array($employees ?? null) ? $employees : [];
$enc = (string)($values['smtp_encryption'] ?? 'tls');
$settingsTab = (string)($settingsTab ?? 'smtp');
if (!in_array($settingsTab, ['smtp', 'accounts', 'test'], true)) {
    $settingsTab = 'smtp';
}
$mailTab = 'settings';
require __DIR__ . '/_nav.php';
?>
<section class="page-head">
  <p class="lede"><?= te('mail.settings.lede') ?></p>
  <p class="muted"><?= te('mail.settings.ini_hint') ?></p>
  <div class="mail-pill-row">
    <?= te('mail.health.queue', ['n' => (string)(int)($pending ?? 0)]) ?>
    <?php if (empty($values['configured'])): ?>
      <span class="flash flash-warn" style="display:inline;padding:0.15rem 0.5rem"><?= te('mail.settings.not_configured') ?></span>
    <?php endif; ?>
  </div>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<nav class="type-tabs" role="tablist" aria-label="<?= te('mail.settings.tabs_aria') ?>">
  <a class="type-tab<?= $settingsTab === 'smtp' ? ' is-active' : '' ?>" href="/mail/settings?tab=smtp" <?= $settingsTab === 'smtp' ? 'aria-current="page"' : '' ?>><?= te('mail.settings.tab.smtp') ?></a>
  <a class="type-tab<?= $settingsTab === 'accounts' ? ' is-active' : '' ?>" href="/mail/settings?tab=accounts" <?= $settingsTab === 'accounts' ? 'aria-current="page"' : '' ?>><?= te('mail.settings.tab.accounts') ?></a>
  <a class="type-tab<?= $settingsTab === 'test' ? ' is-active' : '' ?>" href="/mail/settings?tab=test" <?= $settingsTab === 'test' ? 'aria-current="page"' : '' ?>><?= te('mail.settings.tab.test') ?></a>
</nav>

<?php if ($settingsTab === 'smtp'): ?>
<div class="mail-settings-panel">
<form method="post" class="form-grid">
  <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
  <input type="hidden" name="action" value="save">
  <input type="hidden" name="tab" value="smtp">
  <fieldset>
    <legend><?= te('mail.settings.sec.smtp') ?></legend>
    <label><?= te('mail.settings.smtp_host') ?>
      <input name="smtp_host" value="<?= e((string)($values['smtp_host'] ?? '')) ?>" autocomplete="off" placeholder="smtp.example.com">
    </label>
    <label><?= te('mail.settings.smtp_port') ?>
      <input name="smtp_port" type="number" min="1" max="65535" value="<?= e((string)($values['smtp_port'] ?? 587)) ?>" autocomplete="off">
    </label>
    <label><?= te('mail.settings.smtp_encryption') ?>
      <select name="smtp_encryption">
        <?php foreach (MailConfig::ENCRYPTIONS as $opt): ?>
          <option value="<?= e($opt) ?>"<?= $enc === $opt ? ' selected' : '' ?>><?= te('mail.settings.encryption.' . $opt) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('mail.settings.smtp_user') ?>
      <input name="smtp_user" value="<?= e((string)($values['smtp_user'] ?? '')) ?>" autocomplete="off">
    </label>
    <label><?= te('mail.settings.smtp_pass') ?>
      <input name="smtp_pass" type="password" value="<?= e((string)($values['smtp_pass'] ?? '')) ?>" autocomplete="new-password">
    </label>
    <p class="muted"><?= te('mail.settings.pass_hint') ?></p>
  </fieldset>
  <fieldset>
    <legend><?= te('mail.settings.sec.sender') ?></legend>
    <label><?= te('mail.settings.from_email') ?>
      <input name="from_email" type="email" value="<?= e((string)($values['from_email'] ?? '')) ?>" autocomplete="off" placeholder="noreply@example.com">
    </label>
    <label><?= te('mail.settings.from_name') ?>
      <input name="from_name" value="<?= e((string)($values['from_name'] ?? '')) ?>" autocomplete="off">
    </label>
    <label><?= te('mail.settings.reply_to') ?>
      <input name="reply_to" type="email" value="<?= e((string)($values['reply_to'] ?? '')) ?>" autocomplete="off">
    </label>
  </fieldset>
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
  </div>
</form>
</div>
<?php endif; ?>

<?php if ($settingsTab === 'test'): ?>
<div class="mail-settings-panel">
<form method="post" class="form-grid">
  <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
  <input type="hidden" name="action" value="test">
  <input type="hidden" name="tab" value="test">
  <fieldset>
    <legend><?= te('mail.settings.sec.test') ?></legend>
    <p class="muted"><?= te('mail.settings.test_hint') ?></p>
    <label><?= te('mail.settings.test_to') ?>
      <input name="to" type="email" required autocomplete="off" placeholder="you@example.com">
    </label>
    <label><?= te('mail.settings.test_subject') ?>
      <input name="subject" autocomplete="off">
    </label>
    <label><?= te('mail.settings.test_text') ?>
      <textarea name="text" rows="4"></textarea>
    </label>
  </fieldset>
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('mail.settings.test_btn') ?></button>
  </div>
</form>
</div>
<?php endif; ?>

<?php if ($settingsTab === 'accounts'): ?>
<div class="mail-settings-panel">
  <p class="muted"><?= te('mail.settings.accounts_hint') ?></p>

  <form method="post" class="page-actions">
    <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
    <input type="hidden" name="action" value="imap_poll">
    <input type="hidden" name="tab" value="accounts">
    <button class="btn" type="submit"><?= te('mail.settings.imap_poll_btn') ?></button>
  </form>

  <?php if ($accounts === []): ?>
    <p class="muted"><?= te('mail.settings.accounts_empty') ?></p>
  <?php else: ?>
    <?php foreach ($accounts as $acc): ?>
      <section class="mail-account-card">
        <form method="post" class="form-grid">
          <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
          <input type="hidden" name="action" value="account_save">
          <input type="hidden" name="tab" value="accounts">
          <input type="hidden" name="account_id" value="<?= (int)$acc['id'] ?>">
          <label><?= te('mail.settings.account.name') ?>
            <input name="name" value="<?= e((string)$acc['name']) ?>">
          </label>
          <label><?= te('mail.settings.account.employee_id') ?>
            <select name="employee_id">
              <option value="0"><?= te('mail.settings.account.employee_shared') ?></option>
              <?php foreach ($employees as $opt): ?>
                <option value="<?= (int)$opt['id'] ?>"<?= (int)$acc['employee_id'] === (int)$opt['id'] ? ' selected' : '' ?>><?= e((string)$opt['label']) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label><?= te('mail.settings.account.from_email') ?>
            <input name="from_email" type="email" value="<?= e((string)$acc['from_email']) ?>">
          </label>
          <label><?= te('mail.settings.account.from_name') ?>
            <input name="from_name" value="<?= e((string)$acc['from_name']) ?>">
          </label>
          <label><?= te('mail.settings.account.imap_host') ?>
            <input name="imap_host" value="<?= e((string)$acc['imap_host']) ?>">
          </label>
          <label><?= te('mail.settings.account.imap_port') ?>
            <input name="imap_port" type="number" min="1" max="65535" value="<?= (int)$acc['imap_port'] ?>">
          </label>
          <label><?= te('mail.settings.account.imap_encryption') ?>
            <select name="imap_encryption">
              <?php foreach (['ssl', 'tls', 'none'] as $opt): ?>
                <option value="<?= e($opt) ?>"<?= (string)$acc['imap_encryption'] === $opt ? ' selected' : '' ?>><?= te('mail.settings.encryption.' . ($opt === 'none' ? 'none' : $opt)) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label><?= te('mail.settings.account.imap_user') ?>
            <input name="imap_user" value="<?= e((string)$acc['imap_user']) ?>" autocomplete="off">
          </label>
          <label><?= te('mail.settings.account.imap_pass') ?>
            <input name="imap_pass" type="password" value="<?= e((string)$acc['imap_pass_masked']) ?>" autocomplete="new-password">
          </label>
          <label><?= te('mail.settings.account.imap_folder') ?>
            <input name="imap_folder" value="<?= e((string)$acc['imap_folder']) ?>">
          </label>
          <label><input type="checkbox" name="enabled" value="1"<?= !empty($acc['enabled']) ? ' checked' : '' ?>> <?= te('mail.settings.account.enabled') ?></label>
          <p class="muted"><?= te('mail.settings.account.last_poll') ?>:
            <?= (int)$acc['last_poll_at'] > 0 ? e(date('Y-m-d H:i', (int)$acc['last_poll_at'])) : '—' ?>
            <?php if ((string)$acc['last_error'] !== ''): ?>
              · <?= te('mail.settings.account.last_error') ?>: <?= e((string)$acc['last_error']) ?>
            <?php endif; ?>
          </p>
          <div class="mail-account-actions page-actions">
            <button class="btn-primary" type="submit"><?= te('mail.settings.account.save') ?></button>
          </div>
        </form>
        <form method="post" class="inline-form" onsubmit="return confirm(<?= json_encode(t('mail.settings.account.confirm_delete'), JSON_UNESCAPED_UNICODE) ?>)">
          <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
          <input type="hidden" name="action" value="account_delete">
          <input type="hidden" name="tab" value="accounts">
          <input type="hidden" name="account_id" value="<?= (int)$acc['id'] ?>">
          <button class="btn-danger" type="submit"><?= te('mail.settings.account.delete') ?></button>
        </form>
      </section>
    <?php endforeach; ?>
  <?php endif; ?>

  <details class="mail-add-account">
    <summary class="btn"><?= te('mail.settings.account.add') ?></summary>
    <form method="post" class="form-grid">
      <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
      <input type="hidden" name="action" value="account_save">
      <input type="hidden" name="tab" value="accounts">
      <input type="hidden" name="account_id" value="0">
      <label><?= te('mail.settings.account.name') ?>
        <input name="name" required>
      </label>
      <label><?= te('mail.settings.account.employee_id') ?>
        <select name="employee_id">
          <option value="0"><?= te('mail.settings.account.employee_shared') ?></option>
          <?php foreach ($employees as $opt): ?>
            <option value="<?= (int)$opt['id'] ?>"><?= e((string)$opt['label']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label><?= te('mail.settings.account.from_email') ?>
        <input name="from_email" type="email">
      </label>
      <label><?= te('mail.settings.account.from_name') ?>
        <input name="from_name">
      </label>
      <label><?= te('mail.settings.account.imap_host') ?>
        <input name="imap_host">
      </label>
      <label><?= te('mail.settings.account.imap_port') ?>
        <input name="imap_port" type="number" min="1" max="65535" value="993">
      </label>
      <label><?= te('mail.settings.account.imap_encryption') ?>
        <select name="imap_encryption">
          <option value="ssl" selected><?= te('mail.settings.encryption.ssl') ?></option>
          <option value="tls"><?= te('mail.settings.encryption.tls') ?></option>
          <option value="none"><?= te('mail.settings.encryption.none') ?></option>
        </select>
      </label>
      <label><?= te('mail.settings.account.imap_user') ?>
        <input name="imap_user" autocomplete="off">
      </label>
      <label><?= te('mail.settings.account.imap_pass') ?>
        <input name="imap_pass" type="password" autocomplete="new-password">
      </label>
      <label><?= te('mail.settings.account.imap_folder') ?>
        <input name="imap_folder" value="INBOX">
      </label>
      <label><input type="checkbox" name="enabled" value="1" checked> <?= te('mail.settings.account.enabled') ?></label>
      <div class="page-actions">
        <button class="btn-primary" type="submit"><?= te('mail.settings.account.add') ?></button>
      </div>
    </form>
  </details>
</div>
<?php endif; ?>
