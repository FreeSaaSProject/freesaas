<?php
declare(strict_types=1);
/** @var string $provider */
/** @var string $providerLabel */
/** @var array<string,mixed> $snap */
/** @var string $activeStep */
/** @var array<string,string> $cfg */
/** @var array{ip?:string,usable?:bool,blocker?:string} $egress */
/** @var bool $canConnect */
/** @var string $message */
/** @var string $error */
$steps = is_array($snap['steps'] ?? null) ? $snap['steps'] : [];
$activeStep = (string)$activeStep;
$egressOk = !empty($egress['usable']);
$nav = static function (string $provider, string $stepId, bool $isActive, array $step): void {
    $cls = 'banks-wizard-step';
    if ($isActive) {
        $cls .= ' is-active';
    }
    if (!empty($step['skipped'])) {
        $cls .= ' is-skipped';
    } elseif (!empty($step['complete'])) {
        $cls .= ' is-done';
    }
    $href = '/banks/setup/' . rawurlencode($provider) . '?step=' . rawurlencode($stepId);
    ?>
    <a class="<?= e($cls) ?>" href="<?= e($href) ?>">
      <?= (int)($step['index'] ?? 0) ?>. <?= e((string)($step['title'] ?? $stepId)) ?>
    </a>
    <?php
};
$activeMeta = null;
foreach ($steps as $s) {
    if ((string)($s['id'] ?? '') === $activeStep) {
        $activeMeta = $s;
        break;
    }
}
if ($activeMeta === null && $steps !== []) {
    $activeMeta = $steps[0];
    $activeStep = (string)$activeMeta['id'];
}
$panel = (string)($activeMeta['panel'] ?? 'intro');
$pluginHtml = '';
if (!in_array($panel, ['egress', 'connect', 'intro', 'oauth'], true)) {
    $panelPayload = EventBus::emit('banks.setup.panel', [
        'provider' => $provider,
        'panel' => $panel,
        'step_id' => $activeStep,
        'cfg' => $cfg,
        'egress' => $egress,
        'mtls' => is_array($mtls ?? null) ? $mtls : [],
        'csr' => is_array($csr ?? null) ? $csr : [],
        'html' => '',
        'handled' => false,
    ]);
    if (!empty($panelPayload['handled'])) {
        $pluginHtml = (string)($panelPayload['html'] ?? '');
    }
}
?>
<section class="page-head">
  <h1><?= e(t('banks.setup.title', ['bank' => $providerLabel])) ?></h1>
  <p class="muted"><?= te('banks.setup.lede') ?></p>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<?php if (!$egressOk): ?>
  <div class="flash flash-warn"><?= e((string)($egress['blocker'] ?? t('banks.setup.blocker_local_ip', ['ip' => '—']))) ?></div>
<?php endif; ?>

<nav class="banks-wizard-steps" aria-label="<?= te('banks.setup.tabs_aria') ?>">
  <?php foreach ($steps as $s):
    $nav($provider, (string)$s['id'], (string)$s['id'] === $activeStep, $s);
  endforeach; ?>
</nav>

<?php if ($activeMeta !== null): ?>
<section class="banks-wizard-panel">
  <h2><?= e((string)$activeMeta['title']) ?></h2>
  <p class="muted"><?= e((string)$activeMeta['hint']) ?></p>
  <?php if (!empty($activeMeta['links']) && is_array($activeMeta['links'])): ?>
    <ul class="banks-wizard-links">
      <?php foreach ($activeMeta['links'] as $lnk): ?>
        <li><a href="<?= e((string)($lnk['href'] ?? '#')) ?>" target="_blank" rel="noopener"><?= e((string)($lnk['label'] ?? '')) ?></a></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
  <?php if (trim((string)($activeMeta['ask_user'] ?? '')) !== ''): ?>
    <p class="banks-wizard-ask"><strong><?= te('banks.setup.ask_label') ?>:</strong> <?= e((string)$activeMeta['ask_user']) ?></p>
  <?php endif; ?>

  <?php if ($panel === 'egress'): ?>
    <label><?= te('banks.settings.egress_ip') ?>
      <input type="text" readonly class="banks-redirect-uri" value="<?= e((string)($egress['ip'] ?? '—')) ?>" onclick="this.select()">
    </label>
    <p class="muted"><?= te('banks.setup.egress_white_note') ?></p>
    <?php if ($egressOk): ?>
      <form method="post" class="page-actions">
        <input type="hidden" name="step_id" value="egress">
        <button type="submit" name="wizard_action" value="done" class="btn-primary"><?= te('banks.setup.mark_done') ?></button>
      </form>
    <?php endif; ?>

  <?php elseif ($panel === 'connect'): ?>
    <?php if (!$egressOk): ?>
      <p class="flash flash-warn"><?= te('banks.setup.connect_blocked_ip') ?></p>
    <?php elseif (!empty($canConnect) && BanksConfig::providerConfigured($provider)): ?>
      <p><a class="btn-primary" href="/banks/oauth/<?= e($provider) ?>/start"><?= te('banks.list.connect') ?></a></p>
    <?php else: ?>
      <p class="muted"><?= te('banks.err.not_configured') ?></p>
    <?php endif; ?>
    <form method="post" class="page-actions">
      <input type="hidden" name="step_id" value="<?= e($activeStep) ?>">
      <button type="submit" name="wizard_action" value="done" class="btn-secondary"><?= te('banks.setup.mark_done') ?></button>
    </form>

  <?php elseif ($pluginHtml !== ''): ?>
    <?= $pluginHtml ?>

  <?php elseif ($panel === 'oauth'): ?>
    <?= BanksUi::wizardSaveOpen($activeStep === 'oauth' ? 'oauth' : $activeStep) ?>
      <?= BanksUi::oauthCredsFieldsHtml($provider, $cfg) ?>
      <?= BanksUi::registryExtraFieldsHtml($provider, $cfg) ?>
    <?= BanksUi::wizardSaveClose() ?>

  <?php else: /* intro */ ?>
    <form method="post" class="page-actions">
      <input type="hidden" name="step_id" value="<?= e($activeStep) ?>">
      <button type="submit" name="wizard_action" value="done" class="btn-primary"><?= te('banks.setup.next') ?></button>
    </form>
  <?php endif; ?>

  <form method="post" class="banks-wizard-skip">
    <input type="hidden" name="step_id" value="<?= e($activeStep) ?>">
    <button type="submit" name="wizard_action" value="skip" class="btn-link"><?= te('banks.setup.skip') ?></button>
  </form>
</section>
<?php endif; ?>

<p class="page-actions"><a class="btn-secondary" href="/banks"><?= te('banks.setup.back_hub') ?></a></p>
