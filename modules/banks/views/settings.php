<?php
declare(strict_types=1);
/** @var array<string,string> $cfg */
/** @var array<int,string> $moveTypes */
/** @var list<array{id:string,label:string,configured:bool,connected?:bool}> $providers */
/** @var list<array{id:string,title:string,configured?:bool,connected?:bool}> $tabs */
/** @var string $activeTab */
/** @var string $message */
/** @var string $error */
$activeTab = BanksConfig::resolveSettingsTab((string)($activeTab ?? 'common'));
$tabs = is_array($tabs ?? null) ? $tabs : [['id' => 'common', 'title' => t('banks.settings.tab_common')]];
$secretLabel = static function (string $key) use ($cfg): string {
    return BanksUi::secretKeepLabel($cfg, $key);
};
$hubActive = 'settings';
$canSettings = true;
?>
<section class="page-head">
  <div class="page-head-row">
    <div>
      <h1><?= te('banks.settings.title') ?></h1>
      <p class="muted"><?= te('banks.settings.lede') ?></p>
    </div>
    <div class="page-actions">
      <a class="btn-secondary" href="/banks"><?= te('banks.setup.back_hub') ?></a>
      <?php if ($activeTab !== 'common' && in_array($activeTab, BanksConfig::oauthProviders(), true)): ?>
        <a class="btn-secondary" href="/banks/setup/<?= e(rawurlencode($activeTab)) ?>"><?= te('banks.list.setup_wizard') ?></a>
      <?php endif; ?>
    </div>
  </div>
</section>

<?php require __DIR__ . '/_hub_nav.php'; ?>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<nav class="banks-settings-tabs" role="tablist" aria-label="<?= e(t('banks.settings.tabs_aria')) ?>">
  <?php foreach ($tabs as $tab):
    $id = (string)($tab['id'] ?? '');
    $isActive = $id === $activeTab;
    $href = '/banks/settings?' . http_build_query(['tab' => $id]);
    $mark = '';
    if ($id !== 'common') {
        if (!empty($tab['connected'])) {
            $mark = ' ✓';
        } elseif (!empty($tab['configured'])) {
            $mark = ' ·';
        }
    }
    ?>
    <a class="banks-settings-tab<?= $isActive ? ' is-active' : '' ?>"
       role="tab"
       aria-selected="<?= $isActive ? 'true' : 'false' ?>"
       href="<?= e($href) ?>"><?php
         $tabTitle = (string)($tab['title'] ?? $id);
         $mod = ($id !== 'common' && class_exists('BankProviders', false)) ? BankProviders::moduleId($id) : '';
         if ($mod !== '') {
             echo '<span class="hub-brand">' . ModuleIcons::pluginHtml($mod, $tabTitle, 'sm') . '</span> ';
         }
         echo e($tabTitle);
       ?><?= e($mark) ?></a>
  <?php endforeach; ?>
</nav>

<?php if ($activeTab === 'common'): ?>
<form method="post" class="form-grid form-wide banks-settings-form" action="/banks/settings?tab=common">
  <input type="hidden" name="banks_settings_tab" value="common">
  <fieldset>
    <legend><?= te('banks.settings.common') ?></legend>
    <p class="muted"><?= te('banks.settings.status_hint') ?></p>
    <p class="banks-provider-status">
      <?php foreach ($providers as $p):
        $configured = !empty($p['configured']);
        $connected = !empty($p['connected']);
        $warn = !$configured && !$connected;
        if ($configured && $connected) {
            $status = t('banks.settings.status_ready_connected');
        } elseif ($configured) {
            $status = t('banks.settings.status_keys_only');
        } elseif ($connected) {
            $status = t('banks.settings.status_connected_no_keys');
        } else {
            $status = t('banks.settings.not_ready');
        }
        ?>
        <a class="bank-chip<?= $warn ? ' bank-chip-warn' : '' ?>" href="/banks/settings?tab=<?= e(urlencode((string)$p['id'])) ?>">
          <?php
            $mod = class_exists('BankProviders', false) ? BankProviders::moduleId((string)$p['id']) : '';
            if ($mod !== '') {
                echo '<span class="hub-brand">' . ModuleIcons::pluginHtml($mod, (string)$p['label'], 'sm') . '</span> ';
            }
          ?>
          <?= e((string)$p['label']) ?>: <?= e($status) ?>
        </a>
      <?php endforeach; ?>
    </p>
    <label><?= te('banks.settings.default_move_type_id') ?>
      <select name="default_move_type_id">
        <option value="0">—</option>
        <?php foreach ($moveTypes as $tid => $tname): ?>
          <option value="<?= (int)$tid ?>"<?= (int)($cfg['default_move_type_id'] ?? 0) === (int)$tid ? ' selected' : '' ?>><?= e($tname) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('banks.settings.file_skip_purpose_regex') ?>
      <input type="text" name="file_skip_purpose_regex" value="<?= e((string)($cfg['file_skip_purpose_regex'] ?? '')) ?>" placeholder="<?= te('banks.settings.file_skip_purpose_regex_ph') ?>" autocomplete="off">
      <span class="muted"><?= te('banks.settings.file_skip_purpose_regex_hint') ?></span>
    </label>
    <label><?= te('banks.settings.classify_rules_json') ?>
      <textarea name="classify_rules_json" rows="8" class="mono" placeholder="<?= te('banks.settings.classify_rules_ph') ?>"><?= e((string)($cfg['classify_rules_json'] ?? '')) ?></textarea>
      <span class="muted"><?= te('banks.settings.classify_rules_hint') ?></span>
    </label>
    <label class="check">
      <input type="checkbox" name="auto_sync_enabled" value="1"<?= ($cfg['auto_sync_enabled'] ?? '1') === '1' ? ' checked' : '' ?>>
      <?= te('banks.settings.auto_sync_enabled') ?>
    </label>
    <p class="muted"><?= te('banks.settings.auto_sync_hint') ?></p>
    <label><?= te('banks.settings.auto_sync_lookback_days') ?>
      <input type="number" name="auto_sync_lookback_days" min="1" max="90" value="<?= e((string)($cfg['auto_sync_lookback_days'] ?? '2')) ?>">
    </label>
    <label><?= te('banks.settings.worker_token') ?>
      <input type="password" name="worker_token" value="" autocomplete="new-password">
      <span class="muted"><?= e($secretLabel('worker_token')) ?></span>
    </label>
  </fieldset>
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <a class="btn-secondary" href="/banks"><?= te('core.common.cancel') ?></a>
  </div>
</form>
<?php else:
    $formPayload = EventBus::emit('banks.settings.form', [
        'provider' => $activeTab,
        'cfg' => $cfg,
        'html' => '',
        'handled' => false,
    ]);
    if (!empty($formPayload['handled']) && trim((string)($formPayload['html'] ?? '')) !== '') {
        echo (string)$formPayload['html'];
    } else {
        ?>
<?= BanksUi::settingsFormOpen($activeTab) ?>
  <fieldset>
    <legend><?= e(BanksConfig::providerLabel($activeTab)) ?></legend>
    <?= BanksConfig::portalLinksHtml($activeTab) ?>
    <?= BanksUi::oauthCredsFieldsHtml($activeTab, $cfg) ?>
    <?= BanksUi::registryExtraFieldsHtml($activeTab, $cfg) ?>
  </fieldset>
<?= BanksUi::settingsFormClose() ?>
        <?php
    }
endif;
?>
