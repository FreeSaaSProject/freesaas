<?php
declare(strict_types=1);
/** @var string $message */
/** @var string $error */
/** @var int $pending */
/** @var list<array<string,mixed>> $accounts */
/** @var list<array{id:int,label:string}> $employees */
/** @var array<int,string> $employeeNames */
/** @var bool $configured */
/** @var bool $legacyIni */
$accounts = is_array($accounts ?? null) ? $accounts : [];
$employees = is_array($employees ?? null) ? $employees : [];
$employeeNames = is_array($employeeNames ?? null) ? $employeeNames : [];
$configured = !empty($configured);
$legacyIni = !empty($legacyIni);
$mailTab = 'settings';
require __DIR__ . '/_nav.php';

$providersUi = MailProviders::forUi();
$storage = is_array($storage ?? null) ? $storage : MailStorage::report();
$openAdd = !empty($openAdd) || (string)($_GET['add'] ?? '') === '1';
$openProvider = trim((string)($_GET['provider'] ?? ''));
?>
<section class="page-head">
  <p class="lede"><?= te('mail.settings.lede') ?></p>
  <div class="mail-pill-row">
    <?= te('mail.health.queue', ['n' => (string)(int)($pending ?? 0)]) ?>
    <?php if (!$configured): ?>
      <span class="flash flash-warn" style="display:inline;padding:0.15rem 0.5rem"><?= te('mail.settings.not_configured') ?></span>
    <?php endif; ?>
  </div>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<?php if ($legacyIni): ?>
  <div class="flash flash-warn"><?= te('mail.settings.legacy_ini_hint') ?></div>
<?php endif; ?>

<div class="mail-settings-panel"
     data-mail-accounts
     data-providers="<?= e(json_encode($providersUi, JSON_UNESCAPED_UNICODE)) ?>"
     data-title-add="<?= te('mail.settings.account.add') ?>"
     data-title-edit="<?= te('mail.settings.account.edit') ?>"
     data-open-add="<?= $openAdd ? '1' : '0' ?>"
     data-open-provider="<?= e($openProvider) ?>">
  <p class="muted"><?= te('mail.settings.accounts_hint') ?></p>
  <p class="muted"><?= te('mail.storage.summary', [
      'mail' => e((string)$storage['label']),
      'free' => ($storage['free_bytes'] !== null ? e(MailStorage::formatBytes((int)$storage['free_bytes'])) : '—'),
  ]) ?></p>

  <div class="page-actions mail-accounts-toolbar">
    <form method="post">
      <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
      <input type="hidden" name="action" value="imap_poll">
      <button class="btn" type="submit"><?= te('mail.settings.imap_poll_btn') ?></button>
    </form>
  </div>

  <h3 class="mail-section-title"><?= te('mail.provider.pick') ?></h3>
  <div class="mail-provider-grid" role="list">
    <?php foreach ($providersUi as $p): ?>
      <button type="button" class="mail-provider-card mail-provider-<?= e((string)$p['id']) ?>" data-mail-provider="<?= e((string)$p['id']) ?>" role="listitem">
        <span class="mail-provider-icon" aria-hidden="true"><?= e((string)$p['icon']) ?></span>
        <span class="mail-provider-label"><?= e((string)$p['label']) ?></span>
        <span class="mail-provider-hint muted"><?= e((string)$p['hint']) ?></span>
      </button>
    <?php endforeach; ?>
  </div>

  <h3 class="mail-section-title"><?= te('mail.settings.accounts_list') ?></h3>
  <?php if ($accounts === []): ?>
    <p class="muted"><?= te('mail.settings.accounts_empty') ?></p>
  <?php else: ?>
    <div class="table-wrap">
      <table class="data">
        <thead>
          <tr>
            <th><?= te('mail.settings.account.name') ?></th>
            <th><?= te('mail.settings.account.from_email') ?></th>
            <th><?= te('mail.filter.employee') ?></th>
            <th><?= te('mail.settings.account.last_poll') ?></th>
            <th></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($accounts as $acc):
            $eid = (int)$acc['employee_id'];
            $owner = $eid < 1
                ? t('mail.filter.shared')
                : (string)(($employeeNames[$eid] ?? '') !== '' ? $employeeNames[$eid] : ('#' . $eid));
            $editPayload = [
                'id' => (int)$acc['id'],
                'name' => (string)$acc['name'],
                'employee_id' => $eid,
                'from_email' => (string)$acc['from_email'],
                'from_name' => (string)$acc['from_name'],
                'imap_host' => (string)$acc['imap_host'],
                'imap_port' => (int)$acc['imap_port'],
                'imap_encryption' => (string)$acc['imap_encryption'],
                'imap_user' => (string)$acc['imap_user'],
                'imap_pass_masked' => (string)$acc['imap_pass_masked'],
                'imap_folder' => (string)$acc['imap_folder'],
                'smtp_host' => (string)($acc['smtp_host'] ?? ''),
                'smtp_port' => (int)($acc['smtp_port'] ?? 587),
                'smtp_encryption' => (string)($acc['smtp_encryption'] ?? 'tls'),
                'smtp_user' => (string)($acc['smtp_user'] ?? ''),
                'smtp_pass_masked' => (string)($acc['smtp_pass_masked'] ?? ''),
                'enabled' => !empty($acc['enabled']) ? 1 : 0,
            ];
        ?>
          <tr class="<?= empty($acc['enabled']) ? 'mail-account-disabled' : '' ?>">
            <td>
              <strong><?= e((string)$acc['name'] !== '' ? (string)$acc['name'] : ('#' . (int)$acc['id'])) ?></strong>
              <?php if (empty($acc['enabled'])): ?><span class="muted"> · <?= te('mail.settings.account.disabled') ?></span><?php endif; ?>
              <div class="muted"><?= e((string)$acc['imap_host']) ?></div>
              <?php if (!empty($acc['has_smtp'])): ?>
                <div class="muted">SMTP: <?= e((string)$acc['smtp_host']) ?></div>
              <?php else: ?>
                <div class="muted"><?= te('mail.settings.account.smtp_missing') ?></div>
              <?php endif; ?>
            </td>
            <td><?= e((string)$acc['from_email'] !== '' ? (string)$acc['from_email'] : (string)$acc['imap_user']) ?></td>
            <td><?= e($owner) ?></td>
            <td>
              <?= (int)$acc['last_poll_at'] > 0 ? e(date('Y-m-d H:i', (int)$acc['last_poll_at'])) : '—' ?>
              <?php if ((string)$acc['last_error'] !== ''): ?>
                <div class="mail-row-error"><?= e((string)$acc['last_error']) ?></div>
              <?php endif; ?>
            </td>
            <td class="mail-account-row-actions">
              <button type="button" class="btn-sm" data-mail-account-edit="<?= e(json_encode($editPayload, JSON_UNESCAPED_UNICODE)) ?>"><?= te('core.common.edit') ?></button>
              <button type="button" class="btn-sm" data-mail-account-test="<?= (int)$acc['id'] ?>"<?= empty($acc['has_smtp']) ? ' disabled' : '' ?>><?= te('mail.settings.tab.test') ?></button>
              <form method="post" class="inline-form" onsubmit="return confirm(<?= json_encode(t('mail.settings.account.confirm_delete'), JSON_UNESCAPED_UNICODE) ?>)">
                <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
                <input type="hidden" name="action" value="account_delete">
                <input type="hidden" name="account_id" value="<?= (int)$acc['id'] ?>">
                <button class="btn-sm btn-danger" type="submit"><?= te('mail.settings.account.delete') ?></button>
              </form>
              <form method="post" class="inline-form">
                <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
                <input type="hidden" name="action" value="imap_poll">
                <input type="hidden" name="account_id" value="<?= (int)$acc['id'] ?>">
                <button class="btn-sm" type="submit"><?= te('mail.settings.imap_poll_one') ?></button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>

  <dialog class="mail-account-dialog" data-mail-account-dialog>
    <form method="post" class="form-grid mail-account-dialog-form" data-mail-account-form>
      <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
      <input type="hidden" name="action" value="account_save">
      <input type="hidden" name="account_id" value="0">
      <input type="hidden" name="provider" value="other">
      <div class="mail-account-dialog-bar">
        <h2 data-mail-account-title><?= te('mail.settings.account.add') ?></h2>
        <button type="button" class="btn-sm" data-mail-dialog-close><?= te('mail.dialog.close') ?></button>
      </div>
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
          <option value="ssl"><?= te('mail.settings.encryption.ssl') ?></option>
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
      <fieldset class="mail-account-smtp-fields">
        <legend><?= te('mail.settings.account.smtp_sec') ?></legend>
        <p class="muted"><?= te('mail.settings.account.smtp_hint') ?></p>
        <label><?= te('mail.settings.account.smtp_host') ?>
          <input name="smtp_host">
        </label>
        <label><?= te('mail.settings.account.smtp_port') ?>
          <input name="smtp_port" type="number" min="1" max="65535" value="587">
        </label>
        <label><?= te('mail.settings.account.smtp_encryption') ?>
          <select name="smtp_encryption">
            <option value="tls"><?= te('mail.settings.encryption.tls') ?></option>
            <option value="ssl"><?= te('mail.settings.encryption.ssl') ?></option>
            <option value="none"><?= te('mail.settings.encryption.none') ?></option>
          </select>
        </label>
        <label><?= te('mail.settings.account.smtp_user') ?>
          <input name="smtp_user" autocomplete="off">
        </label>
        <label><?= te('mail.settings.account.smtp_pass') ?>
          <input name="smtp_pass" type="password" autocomplete="new-password">
        </label>
      </fieldset>
      <label><input type="checkbox" name="enabled" value="1" checked> <?= te('mail.settings.account.enabled') ?></label>
      <div class="page-actions">
        <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
        <button type="button" class="btn" data-mail-dialog-close><?= te('core.common.cancel') ?></button>
      </div>
    </form>
  </dialog>

  <dialog class="mail-account-dialog" data-mail-test-dialog>
    <form method="post" class="form-grid mail-account-dialog-form" data-mail-test-form>
      <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
      <input type="hidden" name="action" value="test">
      <input type="hidden" name="account_id" value="0" data-mail-test-account-id>
      <div class="mail-account-dialog-bar">
        <h2><?= te('mail.settings.sec.test') ?></h2>
        <button type="button" class="btn-sm" data-mail-test-close><?= te('mail.dialog.close') ?></button>
      </div>
      <p class="muted"><?= te('mail.settings.test_hint_account') ?></p>
      <label><?= te('mail.settings.test_to') ?>
        <input name="to" type="email" required autocomplete="off" placeholder="you@example.com">
      </label>
      <label><?= te('mail.settings.test_subject') ?>
        <input name="subject" autocomplete="off">
      </label>
      <label><?= te('mail.settings.test_text') ?>
        <textarea name="text" rows="4"></textarea>
      </label>
      <div class="page-actions">
        <button class="btn-primary" type="submit"><?= te('mail.settings.test_btn') ?></button>
        <button type="button" class="btn" data-mail-test-close><?= te('core.common.cancel') ?></button>
      </div>
    </form>
  </dialog>
</div>
