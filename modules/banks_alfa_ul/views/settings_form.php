<?php
declare(strict_types=1);
/** @var array<string,string> $cfg */
/** @var array<string,array{path?:string,readable?:bool,bytes?:int}> $mtls */
/** @var array<string,mixed> $csr */
/** @var array{ip?:string} $egress */
$mtls = is_array($mtls ?? null) ? $mtls : [];
$csr = is_array($csr ?? null) ? $csr : [];
$egressIp = trim((string)(($egress['ip'] ?? '')));
?>
<?= BanksUi::settingsFormOpen('alfa_ul', true) ?>
  <fieldset>
    <legend><?= e(BanksConfig::providerLabel('alfa_ul')) ?></legend>
    <?= BanksConfig::portalLinksHtml('alfa_ul') ?>
    <p class="muted"><?= te('banks_alfa_ul.settings.sandbox_hint') ?></p>
    <p class="muted"><?= te('banks_alfa_ul.settings.tls_email_hint') ?></p>
    <label class="check">
      <input type="checkbox" name="alfa_ul_sandbox" value="1"<?= ($cfg['alfa_ul_sandbox'] ?? '0') === '1' ? ' checked' : '' ?>>
      <?= te('banks_alfa_ul.settings.sandbox') ?>
    </label>
    <label><?= te('banks.settings.client_id') ?>
      <input name="alfa_ul_client_id" value="<?= e((string)($cfg['alfa_ul_client_id'] ?? '')) ?>">
    </label>
    <label><?= te('banks.settings.client_secret') ?>
      <input type="password" name="alfa_ul_client_secret" value="" autocomplete="new-password">
      <span class="muted"><?= e(BanksUi::secretKeepLabel($cfg, 'alfa_ul_client_secret')) ?></span>
    </label>
    <label><?= te('banks_alfa_ul.settings.api_key') ?>
      <input type="password" name="alfa_ul_api_key" value="" autocomplete="new-password">
      <span class="muted"><?= e(BanksUi::secretKeepLabel($cfg, 'alfa_ul_api_key')) ?> — <?= te('banks_alfa_ul.settings.api_key_hint') ?></span>
    </label>
    <p class="muted"><?= te('banks_alfa_ul.settings.api_key_issue') ?></p>
    <label><?= te('banks.settings.egress_ip') ?>
      <input type="text" readonly class="banks-redirect-uri" value="<?= e($egressIp !== '' ? $egressIp : '—') ?>" onclick="this.select()" title="<?= te('banks.settings.egress_ip_copy') ?>">
      <span class="muted"><?= te('banks.settings.egress_ip_hint') ?></span>
    </label>
    <label><?= te('banks.settings.scope') ?>
      <input name="alfa_ul_scope" value="<?= e((string)($cfg['alfa_ul_scope'] ?? 'openid customer transactions profile email')) ?>">
      <span class="muted"><?= te('banks_alfa_ul.settings.scope_hint') ?></span>
    </label>
    <?= BanksUi::redirectFieldHtml('alfa_ul', $cfg) ?>
    <p class="muted"><?= te('banks.settings.mtls_hint') ?></p>
    <?= BanksUi::mtlsFileFieldsHtml('alfa_ul', $mtls) ?>
    <label><?= te('banks.settings.mtls_pass') ?>
      <input type="password" name="alfa_ul_mtls_pass" value="" autocomplete="new-password">
      <span class="muted"><?= e(BanksUi::secretKeepLabel($cfg, 'alfa_ul_mtls_pass')) ?></span>
    </label>
    <div class="page-actions" style="margin-top:0.5rem">
      <button type="submit" class="btn-secondary" formaction="/banks/settings/probe" formmethod="post" name="provider" value="alfa_ul">
        <?= te('banks.probe.button') ?>
      </button>
      <span class="muted"><?= te('banks.probe.button_hint') ?></span>
    </div>
  </fieldset>
<?= BanksUi::settingsFormClose() ?>

  <fieldset class="banks-csr-box">
    <legend><?= te('banks_alfa_ul.csr.title') ?></legend>
    <p class="muted"><?= te('banks_alfa_ul.csr.hint') ?></p>
    <p class="muted"><?= te('banks_alfa_ul.csr.portal') ?>:
      <a href="https://developers.alfabank.ru/selfservice/prod/accounts" target="_blank" rel="noopener">selfservice/prod</a>
      · <a href="https://developers.alfabank.ru/products/alfa-api/documentation/articles/selfservice/articles/tls/tls" target="_blank" rel="noopener"><?= te('banks_alfa_ul.csr.tls_docs') ?></a>
    </p>
    <?php if (!empty($csr['readable'])): ?>
      <?php if (empty($csr['innle_ok'])): ?>
        <div class="flash flash-warn"><?= te('banks_alfa_ul.csr.innle_bad') ?></div>
      <?php else: ?>
      <p>
        <?= te('banks_alfa_ul.csr.ready') ?>:
        <a class="btn-secondary" href="/banks/settings/csr?action=download"><?= te('banks_alfa_ul.csr.download') ?></a>
        <span class="muted">(<?= (int)($csr['bytes'] ?? 0) ?> <?= te('banks.settings.mtls_bytes') ?>)</span>
      </p>
      <?php endif; ?>
      <?php if (trim((string)($csr['subject'] ?? '')) !== ''): ?>
        <p class="muted"><code><?= e((string)$csr['subject']) ?></code></p>
      <?php endif; ?>
    <?php else: ?>
      <p class="muted"><?= te('banks_alfa_ul.csr.missing') ?></p>
    <?php endif; ?>
  </fieldset>

<form method="post" action="/banks/settings/csr" class="form-grid form-wide banks-csr-form">
  <input type="hidden" name="provider" value="alfa_ul">
  <fieldset>
    <legend><?= te('banks_alfa_ul.csr.generate_legend') ?></legend>
    <p class="muted"><?= te('banks_alfa_ul.csr.generate_hint') ?></p>
    <label><?= te('banks_alfa_ul.csr.org') ?>
      <input name="organization" required value="" placeholder="OOO Example">
    </label>
    <label><?= te('banks_alfa_ul.csr.inn') ?>
      <input name="inn" required pattern="\d{10}|\d{12}" inputmode="numeric" placeholder="7707083893">
    </label>
    <label><?= te('banks_alfa_ul.csr.cn') ?>
      <input name="common_name" value="" placeholder="<?= te('banks_alfa_ul.csr.cn_placeholder') ?>">
    </label>
    <label><?= te('banks_alfa_ul.csr.email') ?>
      <input type="email" name="email" value="" autocomplete="email">
      <span class="muted"><?= te('banks_alfa_ul.csr.email_hint') ?></span>
    </label>
    <?php if (!empty($mtls['key']['readable'])): ?>
    <label class="check">
      <input type="checkbox" name="force" value="1">
      <?= te('banks_alfa_ul.csr.force') ?>
    </label>
    <?php endif; ?>
    <div class="page-actions">
      <button type="submit" class="btn-primary"><?= te('banks_alfa_ul.csr.generate') ?></button>
    </div>
  </fieldset>
</form>
