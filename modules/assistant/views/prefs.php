<?php
declare(strict_types=1);
/** @var string $message */
/** @var string $error */
/** @var bool|null $egress_all null = separate chats are not available */
/** @var bool|null $own_data null = nothing to open */
/** @var array<string,string> $own_modules */
/** @var bool $fab_off */
/** @var list<string> $bot_auto_ops */
/** @var list<string> $hidden_paths */
/** @var bool $can_see_oauth_base */
/** @var string $app_base_url */
/** @var string $oauth_base */
/** @var string $mcp_url */
$message = (string)($message ?? '');
$error = (string)($error ?? '');
$fab_off = !empty($fab_off);
$bot_auto_ops = is_array($bot_auto_ops ?? null) ? $bot_auto_ops : [];
$hidden_paths = is_array($hidden_paths ?? null) ? $hidden_paths : [];
$can_see_oauth_base = !empty($can_see_oauth_base);
$app_base_url = (string)($app_base_url ?? '');
$oauth_base = (string)($oauth_base ?? '');
$mcp_url = (string)($mcp_url ?? '');
?>
<section class="page-head">
  <p class="lede"><?= te('assistant.prefs.lede') ?></p>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" class="form-grid">
  <?php if ($own_data !== null): ?>
  <fieldset>
    <legend><?= te('assistant.prefs.sec.own') ?></legend>
    <input type="hidden" name="own_data" value="0">
    <label class="check">
      <input type="checkbox" name="own_data" value="1"<?= $own_data ? ' checked' : '' ?>>
      <?= te('assistant.prefs.own', ['modules' => implode(', ', $own_modules)]) ?>
    </label>
    <p class="muted"><?= te('assistant.prefs.own_hint') ?></p>
  </fieldset>
  <?php endif; ?>

  <?php if ($egress_all !== null): ?>
  <fieldset>
    <legend><?= te('assistant.chats.title') ?></legend>
    <input type="hidden" name="egress_all" value="0">
    <label class="check">
      <input type="checkbox" name="egress_all" value="1"<?= $egress_all ? ' checked' : '' ?>>
      <?= te('assistant.chats.settings.egress') ?>
    </label>
    <p class="muted"><?= te('assistant.chats.settings.egress_hint') ?></p>
  </fieldset>
  <?php endif; ?>

  <fieldset>
    <legend><?= te('assistant.prefs.sec.bot') ?></legend>
    <?php if ($bot_auto_ops === []): ?>
      <p class="muted"><?= te('assistant.prefs.bot_auto_ops_empty') ?></p>
    <?php else: ?>
      <p class="muted"><?= te('assistant.prefs.bot_auto_ops_hint') ?></p>
      <ul class="assistant-prefs-hidden">
        <?php foreach ($bot_auto_ops as $opId): ?>
          <li>
            <label class="check">
              <input type="checkbox" name="revoke_ops[]" value="<?= e($opId) ?>">
              <?= e(AssistantHarness::humanOpTitle($opId)) ?>
              <span class="muted"><?= te('assistant.prefs.bot_auto_ops_revoke') ?></span>
            </label>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </fieldset>

  <fieldset>
    <legend><?= te('assistant.prefs.sec.fab') ?></legend>
    <label class="check">
      <input type="checkbox" name="fab_off" value="1"<?= $fab_off ? ' checked' : '' ?>>
      <?= te('assistant.prefs.fab_off') ?>
    </label>
    <p class="muted"><?= te('assistant.prefs.fab_off_hint') ?></p>
  </fieldset>

  <fieldset>
    <legend><?= te('assistant.prefs.sec.hidden') ?></legend>
    <?php if ($hidden_paths === []): ?>
      <p class="muted"><?= te('assistant.prefs.hidden_empty') ?></p>
    <?php else: ?>
      <p class="muted"><?= te('assistant.prefs.hidden_hint') ?></p>
      <ul class="assistant-prefs-hidden">
        <?php foreach ($hidden_paths as $p): ?>
          <li>
            <label class="check">
              <input type="checkbox" name="unhide[]" value="<?= e($p) ?>">
              <code><?= e($p) ?></code>
              <span class="muted"><?= te('assistant.prefs.unhide') ?></span>
            </label>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </fieldset>

  <?php if ($can_see_oauth_base): ?>
  <fieldset>
    <legend><?= te('assistant.prefs.sec.oauth') ?></legend>
    <p class="muted"><?= te('assistant.prefs.base_url_hint') ?></p>
    <p>
      <a href="<?= e(NavContext::withReturn('/settings')) ?>"><?= te('assistant.prefs.base_url_link') ?></a>
      <?php if ($app_base_url !== ''): ?>
        — <code><?= e($app_base_url) ?></code>
      <?php else: ?>
        — <span class="muted"><?= te('assistant.prefs.base_url_empty') ?></span>
      <?php endif; ?>
    </p>
    <?php if ($oauth_base !== ''): ?>
      <p class="muted"><?= te('assistant.prefs.oauth_effective', ['base' => $oauth_base]) ?></p>
    <?php endif; ?>
    <?php if ($mcp_url !== ''): ?>
      <p class="muted"><?= te('assistant.prefs.mcp_effective') ?> <code><?= e($mcp_url) ?></code></p>
    <?php endif; ?>
  </fieldset>
  <?php endif; ?>

  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <a class="btn" href="/assistant"><?= e(AssistantConfig::displayName()) ?></a>
  </div>
</form>
