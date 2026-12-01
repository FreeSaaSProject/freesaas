<?php
declare(strict_types=1);
/** @var string $message */
/** @var string $error */
/** @var list<array<string,mixed>> $channels */
/** @var bool $maxSsl */
/** @var string $clientTelegramUsername */
/** @var string $clientMaxBotUrl */
/** @var array<string,array<string,mixed>> $telegramWebhooks */
/** @var array<string,array<string,mixed>> $telegramMe */
$clientTelegramUsername = $clientTelegramUsername ?? '';
$clientMaxBotUrl = $clientMaxBotUrl ?? '';
$telegramWebhooks = is_array($telegramWebhooks ?? null) ? $telegramWebhooks : [];
$telegramMe = is_array($telegramMe ?? null) ? $telegramMe : [];
?>
<section class="page-head">
  <p class="lede"><?= te('bots.settings.lede') ?></p>
  <p class="muted"><?= te('bots.settings.ini_hint') ?></p>
  <p>
    <a href="/bots/sends"><?= te('bots.menu.sends') ?></a>
    ·
    <a href="/bots/plugins"><?= te('bots.menu.plugins') ?></a>
    <?php if (ModuleManager::isEnabled('client_portal') && Auth::can('client_portal.manage')): ?>
      ·
      <a href="/client-portal/status"><?= te('client_portal.menu.status') ?></a>
    <?php endif; ?>
  </p>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<?php $testResult = is_array($testResult ?? null) ? $testResult : null; ?>
<?php if ($testResult !== null): ?>
  <section class="card" id="bots-test-result">
    <h3><?= te('bots.test.result_title', ['bot' => (string)$testResult['title']]) ?></h3>
    <div class="flash <?= !empty($testResult['ok']) ? 'flash-ok' : 'flash-warn' ?>">
      <?php foreach ((array)$testResult['lines'] as $line): ?>
        <div><?= e((string)$line) ?></div>
      <?php endforeach; ?>
    </div>
    <p class="muted"><?= te('bots.test.response') ?></p>
    <pre style="white-space:pre-wrap;word-break:break-all"><?= e((string)json_encode($testResult['response'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
  </section>
<?php endif; ?>

<form method="post" class="form-grid">
  <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
  <input type="hidden" name="action" value="save">
  <fieldset>
    <legend><?= te('bots.settings.sec.channels') ?></legend>
    <?php foreach ($channels as $ch): ?>
      <?php
        $id = (string)$ch['id'];
        $audience = (string)$ch['audience'];
        $platform = (string)$ch['platform'];
        $audLabel = t('bots.settings.audience.' . $audience);
        $platLabel = t('bots.settings.platform.' . $platform);
        $wh = ($platform === 'telegram' && isset($telegramWebhooks[$audience]) && is_array($telegramWebhooks[$audience]))
            ? $telegramWebhooks[$audience]
            : null;
        $me = ($platform === 'telegram' && isset($telegramMe[$audience]) && is_array($telegramMe[$audience]))
            ? $telegramMe[$audience]
            : null;
      ?>
      <h3><?= e($audLabel . ' / ' . $platLabel) ?></h3>
      <label><?= te('bots.settings.token') ?>
        <input name="<?= e($id) ?>_token" value="<?= e((string)$ch['token_masked']) ?>" autocomplete="off" placeholder="<?= !empty($ch['has_token']) ? '••••' : '' ?>">
      </label>
      <label><?= te('bots.settings.secret') ?>
        <input name="<?= e($id) ?>_webhook_secret" value="<?= !empty($ch['has_secret']) ? '••••••••' : '' ?>" autocomplete="off">
      </label>
      <p class="muted"><?= te('bots.settings.secret_hint') ?></p>
      <p class="muted"><?= te('bots.settings.webhook') ?>: <code><?= e((string)$ch['webhook_path']) ?></code></p>
      <?php if ($me !== null && !empty($me['ok']) && (string)($me['username'] ?? '') !== ''): ?>
        <p class="muted">@<?= e((string)$me['username']) ?></p>
      <?php endif; ?>
      <?php if ($wh !== null): ?>
        <?php
          $whUrl = trim((string)($wh['url'] ?? ''));
          $whErr = trim((string)($wh['last_error_message'] ?? ''));
          $pending = (int)($wh['pending_update_count'] ?? 0);
          $subscribed = $whUrl !== '';
        ?>
        <p>
          <?php if ($subscribed && $whErr === ''): ?>
            <span class="flash flash-ok" style="display:inline;padding:0.15rem 0.5rem"><?= te('bots.settings.webhook_status.ok') ?></span>
          <?php elseif ($subscribed && $whErr !== ''): ?>
            <span class="flash flash-warn" style="display:inline;padding:0.15rem 0.5rem"><?= te('bots.settings.webhook_status.error') ?></span>
            — <?= e($whErr) ?>
          <?php else: ?>
            <span class="flash flash-warn" style="display:inline;padding:0.15rem 0.5rem"><?= te('bots.settings.webhook_status.none') ?></span>
          <?php endif; ?>
          <?php if ($pending > 0): ?>
            · <?= te('bots.settings.webhook_pending', ['n' => (string)$pending]) ?>
          <?php endif; ?>
        </p>
        <?php if ($whUrl !== ''): ?>
          <p class="muted"><code><?= e($whUrl) ?></code></p>
        <?php endif; ?>
      <?php endif; ?>
      <?php if (!empty($ch['has_token'])): ?>
        <p>
          <button
            class="btn"
            type="submit"
            form="bots-subscribe-<?= e($id) ?>"
            <?= Auth::can('bots.manage') ? '' : ' disabled' ?>
          ><?= te('bots.settings.subscribe_btn') ?></button>
          <button class="btn" type="submit" form="bots-test-conn-<?= e($id) ?>"<?= Auth::can('bots.manage') ? '' : ' disabled' ?>><?= te('bots.test.conn_btn') ?></button>
          <button class="btn" type="submit" form="bots-test-send-<?= e($id) ?>"<?= Auth::can('bots.manage') ? '' : ' disabled' ?>><?= te('bots.test.send_btn') ?></button>
        </p>
      <?php endif; ?>
    <?php endforeach; ?>
  </fieldset>
  <fieldset>
    <legend><?= te('bots.settings.sec.public_links') ?></legend>
    <p class="muted"><?= te('bots.settings.public_links_hint') ?></p>
    <label><?= te('bots.settings.client_telegram_username') ?>
      <input name="client_telegram_username" value="<?= e($clientTelegramUsername) ?>" autocomplete="off" placeholder="likespabot">
    </label>
    <label><?= te('bots.settings.client_max_bot_url') ?>
      <input name="client_max_bot_url" value="<?= e($clientMaxBotUrl) ?>" autocomplete="off" placeholder="https://max.ru/…">
    </label>
  </fieldset>
  <label class="check">
    <input type="checkbox" name="max_ssl_insecure" value="1"<?= $maxSsl ? ' checked' : '' ?>>
    <?= te('bots.settings.max_ssl_insecure') ?>
  </label>
  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
  </div>
</form>

<?php
$registryBots = is_array($registryBots ?? null) ? $registryBots : [];
$purposeCatalog = is_array($purposeCatalog ?? null) ? $purposeCatalog : [];
?>
<section class="card">
  <h2><?= te('bots.registry.sec') ?></h2>
  <p class="muted"><?= te('bots.registry.hint') ?></p>
  <?php if ($registryBots === []): ?>
    <p class="muted"><?= te('bots.registry.none') ?></p>
  <?php else: ?>
    <table class="table">
      <thead>
        <tr>
          <th><?= te('bots.registry.code') ?></th>
          <th><?= te('bots.registry.platform') ?></th>
          <th><?= te('bots.registry.audience') ?></th>
          <th><?= te('bots.registry.title') ?></th>
          <th><?= te('bots.registry.purposes') ?></th>
          <th><?= te('bots.settings.token') ?></th>
          <th><?= te('bots.settings.webhook') ?></th>
          <th></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($registryBots as $b): ?>
        <?php $fid = 'bots-reg-' . e((string)$b['code'] . '-' . (string)$b['platform']); ?>
        <tr>
          <td><code><?= e((string)$b['code']) ?></code></td>
          <td><?= e(t('bots.settings.platform.' . (string)$b['platform'])) ?></td>
          <td><?= e(t('bots.settings.audience.' . (string)$b['audience'])) ?></td>
          <td><?= e((string)$b['title']) ?></td>
          <td><?= e(implode(', ', (array)$b['purposes'])) ?></td>
          <td><?= !empty($b['has_token']) ? e((string)$b['token_masked']) : '—' ?></td>
          <td><code><?= e((string)$b['webhook_path']) ?></code></td>
          <td>
            <form method="post" style="display:block;margin-bottom:0.4rem">
              <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
              <input type="hidden" name="action" value="bot_token">
              <input type="hidden" name="code" value="<?= e((string)$b['code']) ?>">
              <input type="hidden" name="platform" value="<?= e((string)$b['platform']) ?>">
              <input name="token" required autocomplete="off" placeholder="<?= te('bots.registry.token_new') ?>" style="width:14rem">
              <button class="btn" type="submit"><?= te('bots.registry.token_replace_btn') ?></button>
            </form>
            <?php if (!empty($b['has_token'])): ?>
              <?php foreach (['test_connection' => 'bots.test.conn_btn', 'test_send' => 'bots.test.send_btn'] as $testAction => $testLabel): ?>
                <form method="post" style="display:inline">
                  <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
                  <input type="hidden" name="action" value="<?= e($testAction) ?>">
                  <input type="hidden" name="code" value="<?= e((string)$b['code']) ?>">
                  <input type="hidden" name="platform" value="<?= e((string)$b['platform']) ?>">
                  <button class="btn" type="submit"><?= te($testLabel) ?></button>
                </form>
              <?php endforeach; ?>
              <form method="post" style="display:inline">
                <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
                <input type="hidden" name="action" value="subscribe_webhook">
                <input type="hidden" name="code" value="<?= e((string)$b['code']) ?>">
                <input type="hidden" name="platform" value="<?= e((string)$b['platform']) ?>">
                <button class="btn" type="submit"><?= te('bots.settings.subscribe_btn') ?></button>
              </form>
            <?php endif; ?>
            <form method="post" style="display:inline" onsubmit="return confirm(<?= e(json_encode(t('bots.registry.delete_confirm'), JSON_UNESCAPED_UNICODE)) ?>)">
              <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
              <input type="hidden" name="action" value="bot_delete">
              <input type="hidden" name="code" value="<?= e((string)$b['code']) ?>">
              <input type="hidden" name="platform" value="<?= e((string)$b['platform']) ?>">
              <button class="btn" type="submit"><?= te('core.common.delete') ?></button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
  <form method="post" class="form-grid">
    <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
    <input type="hidden" name="action" value="bot_save">
    <h3><?= te('bots.registry.add') ?></h3>
    <label><?= te('bots.registry.code') ?>
      <input name="code" required maxlength="16" pattern="[a-z0-9][a-z0-9\-]{0,15}" placeholder="ai-employees" autocomplete="off">
    </label>
    <label><?= te('bots.registry.platform') ?>
      <select name="platform">
        <?php foreach (BotsConfig::PLATFORMS as $p): ?>
          <option value="<?= e($p) ?>"><?= e(t('bots.settings.platform.' . $p)) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('bots.registry.audience') ?>
      <select name="audience">
        <?php foreach (BotsConfig::AUDIENCES as $a): ?>
          <option value="<?= e($a) ?>"><?= e(t('bots.settings.audience.' . $a)) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('bots.registry.title') ?>
      <input name="title" maxlength="80" autocomplete="off">
    </label>
    <label><?= te('bots.settings.token') ?>
      <input name="token" autocomplete="off">
    </label>
    <label><?= te('bots.registry.purposes') ?>
      <input name="purposes" list="bots-purposes" autocomplete="off" placeholder="ai_employees">
      <datalist id="bots-purposes">
        <?php foreach ($purposeCatalog as $pid => $meta): ?>
          <option value="<?= e((string)$pid) ?>"><?= e($meta['label'] !== '' ? t((string)$meta['label']) : (string)$pid) ?></option>
        <?php endforeach; ?>
      </datalist>
    </label>
    <p class="muted"><?= te('bots.registry.purposes_hint') ?></p>
    <div class="page-actions">
      <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    </div>
  </form>
</section>

<?php foreach ($channels as $ch): ?>
  <?php if (empty($ch['has_token'])) {
      continue;
  } ?>
  <form id="bots-subscribe-<?= e((string)$ch['id']) ?>" method="post" style="display:none">
    <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
    <input type="hidden" name="action" value="subscribe_webhook">
    <input type="hidden" name="audience" value="<?= e((string)$ch['audience']) ?>">
    <input type="hidden" name="platform" value="<?= e((string)$ch['platform']) ?>">
  </form>
  <?php foreach (['conn' => 'test_connection', 'send' => 'test_send'] as $suffix => $testAction): ?>
    <form id="bots-test-<?= e($suffix) ?>-<?= e((string)$ch['id']) ?>" method="post" style="display:none">
      <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
      <input type="hidden" name="action" value="<?= e($testAction) ?>">
      <input type="hidden" name="code" value="<?= e((string)$ch['audience']) ?>">
      <input type="hidden" name="platform" value="<?= e((string)$ch['platform']) ?>">
    </form>
  <?php endforeach; ?>
<?php endforeach; ?>
