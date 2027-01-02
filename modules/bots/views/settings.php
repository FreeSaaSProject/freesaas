<?php
declare(strict_types=1);
/** @var string $message */
/** @var string $error */
/** @var string $tab */
/** @var list<array<string,mixed>> $channels */
/** @var list<array<string,mixed>> $registryBots */
/** @var bool $maxSsl */
/** @var bool $maxContactLink */
/** @var string $clientTelegramUsername */
/** @var string $clientMaxBotUrl */
/** @var array<string,array<string,mixed>> $telegramWebhooks */
/** @var array<string,array<string,mixed>> $telegramMe */
$clientTelegramUsername = $clientTelegramUsername ?? '';
$clientMaxBotUrl = $clientMaxBotUrl ?? '';
$telegramWebhooks = is_array($telegramWebhooks ?? null) ? $telegramWebhooks : [];
$telegramMe = is_array($telegramMe ?? null) ? $telegramMe : [];
$registryBots = is_array($registryBots ?? null) ? $registryBots : [];
$purposeCatalog = is_array($purposeCatalog ?? null) ? $purposeCatalog : [];
$testResult = is_array($testResult ?? null) ? $testResult : null;
$maxContactLink = $maxContactLink ?? true;
$tab = in_array((string)($tab ?? ''), ['channels', 'dedicated', 'extra'], true) ? (string)$tab : 'channels';
$canManage = Auth::can('bots.manage');
$csrf = class_exists('Csrf', false) ? Csrf::field() : '';

/** One-button POST form (CSRF + action + bot address + tab). */
$actionForm = static function (string $action, string $code, string $platform, string $label, string $class, string $formTab, string $confirm = '') use ($csrf, $canManage): string {
    return '<form method="post"' . ($confirm !== '' ? ' onsubmit="return confirm(' . e((string)json_encode($confirm, JSON_UNESCAPED_UNICODE)) . ')"' : '') . '>'
        . $csrf
        . '<input type="hidden" name="action" value="' . e($action) . '">'
        . '<input type="hidden" name="tab" value="' . e($formTab) . '">'
        . '<input type="hidden" name="code" value="' . e($code) . '">'
        . '<input type="hidden" name="platform" value="' . e($platform) . '">'
        . '<button class="' . e($class) . '" type="submit"' . ($canManage ? '' : ' disabled') . '>' . e($label) . '</button>'
        . '</form>';
};

$tabItems = [
    'channels' => ['label' => t('bots.tab.channels'), 'count' => count($channels)],
    'dedicated' => ['label' => t('bots.tab.dedicated'), 'count' => count($registryBots)],
    'extra' => ['label' => t('bots.tab.extra'), 'count' => null],
];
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
<?php if ($testResult !== null): ?>
  <section class="bots-card bots-result" id="bots-test-result">
    <h3 class="bots-card-title"><?= te('bots.test.result_title', ['bot' => (string)$testResult['title']]) ?></h3>
    <div class="flash <?= !empty($testResult['ok']) ? 'flash-ok' : 'flash-warn' ?>">
      <?php foreach ((array)$testResult['lines'] as $line): ?>
        <div><?= e((string)$line) ?></div>
      <?php endforeach; ?>
    </div>
    <details class="bots-details">
      <summary><?= te('bots.test.response') ?></summary>
      <pre><?= e((string)json_encode($testResult['response'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
    </details>
  </section>
<?php endif; ?>

<nav class="bots-tabs" role="tablist" aria-label="<?= e(t('bots.tabs_aria')) ?>">
  <?php foreach ($tabItems as $tid => $item): ?>
    <a class="bots-tab<?= $tid === $tab ? ' is-active' : '' ?>"
       role="tab"
       aria-selected="<?= $tid === $tab ? 'true' : 'false' ?>"
       href="/bots/settings?tab=<?= e($tid) ?>"><?= e($item['label']) ?><?php if ($item['count'] !== null): ?> <span class="bots-tab-count"><?= (int)$item['count'] ?></span><?php endif; ?></a>
  <?php endforeach; ?>
</nav>

<?php if ($tab === 'channels'): ?>
  <p class="muted"><?= te('bots.channels.hint') ?></p>
  <form method="post">
    <?= $csrf ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="tab" value="channels">
    <div class="bots-grid">
      <?php foreach ($channels as $ch): ?>
        <?php
          $id = (string)$ch['id'];
          $audience = (string)$ch['audience'];
          $platform = (string)$ch['platform'];
          $wh = ($platform === 'telegram' && isset($telegramWebhooks[$audience]) && is_array($telegramWebhooks[$audience]))
              ? $telegramWebhooks[$audience]
              : null;
          $me = ($platform === 'telegram' && isset($telegramMe[$audience]) && is_array($telegramMe[$audience]))
              ? $telegramMe[$audience]
              : null;
          $whUrl = $wh !== null ? trim((string)($wh['url'] ?? '')) : '';
          $whErr = $wh !== null ? trim((string)($wh['last_error_message'] ?? '')) : '';
          $pending = $wh !== null ? (int)($wh['pending_update_count'] ?? 0) : 0;
        ?>
        <section class="bots-card">
          <div class="bots-card-head">
            <h3 class="bots-card-title"><?= e(t('bots.settings.audience.' . $audience)) ?></h3>
            <span class="pill"><?= e(t('bots.settings.platform.' . $platform)) ?></span>
            <?php if (!empty($ch['has_token'])): ?>
              <span class="pill ok"><?= te('bots.card.token_set') ?></span>
            <?php else: ?>
              <span class="pill bots-pill-warn"><?= te('bots.card.token_missing') ?></span>
            <?php endif; ?>
            <?php if ($wh !== null): ?>
              <?php if ($whUrl !== '' && $whErr === ''): ?>
                <span class="pill ok"><?= te('bots.settings.webhook_status.ok') ?></span>
              <?php elseif ($whUrl !== ''): ?>
                <span class="pill off"><?= te('bots.settings.webhook_status.error') ?></span>
              <?php else: ?>
                <span class="pill bots-pill-warn"><?= te('bots.settings.webhook_status.none') ?></span>
              <?php endif; ?>
            <?php endif; ?>
          </div>
          <?php if ($me !== null && !empty($me['ok']) && (string)($me['username'] ?? '') !== ''): ?>
            <p class="bots-card-sub">@<?= e((string)$me['username']) ?></p>
          <?php endif; ?>
          <label class="bots-field"><?= te('bots.settings.token') ?>
            <input name="<?= e($id) ?>_token" value="<?= e((string)$ch['token_masked']) ?>" autocomplete="off" placeholder="<?= !empty($ch['has_token']) ? '••••' : '' ?>">
          </label>
          <label class="bots-field"><?= te('bots.settings.secret') ?>
            <input name="<?= e($id) ?>_webhook_secret" value="<?= !empty($ch['has_secret']) ? '••••••••' : '' ?>" autocomplete="off">
          </label>
          <p class="muted"><?= te('bots.settings.secret_hint') ?></p>
          <div class="bots-meta">
            <span class="muted"><?= te('bots.settings.webhook') ?>: <code><?= e((string)$ch['webhook_path']) ?></code></span>
            <?php if ($whUrl !== ''): ?><span class="muted"><code><?= e($whUrl) ?></code></span><?php endif; ?>
            <?php if ($whErr !== ''): ?><span class="bad-text"><?= e($whErr) ?></span><?php endif; ?>
            <?php if ($pending > 0): ?><span class="muted"><?= te('bots.settings.webhook_pending', ['n' => (string)$pending]) ?></span><?php endif; ?>
          </div>
          <?php if (!empty($ch['has_token'])): ?>
            <div class="bots-actions">
              <button class="btn-secondary btn-sm" type="submit" form="bots-subscribe-<?= e($id) ?>"<?= $canManage ? '' : ' disabled' ?>><?= te('bots.settings.subscribe_btn') ?></button>
              <button class="btn-secondary btn-sm" type="submit" form="bots-test-conn-<?= e($id) ?>"<?= $canManage ? '' : ' disabled' ?>><?= te('bots.test.conn_btn') ?></button>
              <button class="btn-secondary btn-sm" type="submit" form="bots-test-send-<?= e($id) ?>"<?= $canManage ? '' : ' disabled' ?>><?= te('bots.test.send_btn') ?></button>
            </div>
          <?php endif; ?>
        </section>
      <?php endforeach; ?>
    </div>
    <div class="page-actions">
      <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    </div>
  </form>

  <?php foreach ($channels as $ch): ?>
    <?php if (empty($ch['has_token'])) {
        continue;
    } ?>
    <form id="bots-subscribe-<?= e((string)$ch['id']) ?>" method="post" style="display:none">
      <?= $csrf ?>
      <input type="hidden" name="action" value="subscribe_webhook">
      <input type="hidden" name="tab" value="channels">
      <input type="hidden" name="audience" value="<?= e((string)$ch['audience']) ?>">
      <input type="hidden" name="platform" value="<?= e((string)$ch['platform']) ?>">
    </form>
    <?php foreach (['conn' => 'test_connection', 'send' => 'test_send'] as $suffix => $testAction): ?>
      <form id="bots-test-<?= e($suffix) ?>-<?= e((string)$ch['id']) ?>" method="post" style="display:none">
        <?= $csrf ?>
        <input type="hidden" name="action" value="<?= e($testAction) ?>">
        <input type="hidden" name="tab" value="channels">
        <input type="hidden" name="code" value="<?= e((string)$ch['audience']) ?>">
        <input type="hidden" name="platform" value="<?= e((string)$ch['platform']) ?>">
      </form>
    <?php endforeach; ?>
  <?php endforeach; ?>

<?php elseif ($tab === 'dedicated'): ?>
  <p class="muted"><?= te('bots.registry.hint') ?></p>
  <?php if ($registryBots === []): ?>
    <p class="muted"><?= te('bots.registry.none') ?></p>
  <?php else: ?>
    <div class="bots-grid">
      <?php foreach ($registryBots as $b): ?>
        <?php
          $bCode = (string)$b['code'];
          $bPlatform = (string)$b['platform'];
          $bPurposes = array_values(array_filter(array_map('strval', (array)$b['purposes']), static fn (string $p): bool => $p !== ''));
        ?>
        <section class="bots-card">
          <div class="bots-card-head">
            <h3 class="bots-card-title"><?= e((string)$b['title'] !== '' ? (string)$b['title'] : $bCode) ?></h3>
            <span class="pill"><?= e(t('bots.settings.platform.' . $bPlatform)) ?></span>
            <?php if (!empty($b['has_token'])): ?>
              <span class="pill ok"><?= te('bots.card.token_set') ?></span>
            <?php else: ?>
              <span class="pill bots-pill-warn"><?= te('bots.card.token_missing') ?></span>
            <?php endif; ?>
          </div>
          <p class="bots-card-sub"><code><?= e($bCode) ?></code> · <?= e(t('bots.settings.audience.' . (string)$b['audience'])) ?></p>
          <div class="bots-chips">
            <?php if ($bPurposes === []): ?>
              <span class="pill"><?= te('bots.card.purposes_all') ?></span>
            <?php else: ?>
              <?php foreach ($bPurposes as $pid): ?>
                <span class="pill ok"><?= e($pid) ?></span>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
          <div class="bots-meta">
            <?php if (!empty($b['has_token'])): ?>
              <span class="muted"><?= te('bots.settings.token') ?>: <code><?= e((string)$b['token_masked']) ?></code></span>
            <?php endif; ?>
            <span class="muted"><?= te('bots.settings.webhook') ?>: <code><?= e((string)$b['webhook_path']) ?></code></span>
          </div>
          <div class="bots-actions">
            <?php if (!empty($b['has_token'])): ?>
              <?= $actionForm('subscribe_webhook', $bCode, $bPlatform, t('bots.settings.subscribe_btn'), 'btn-secondary btn-sm', 'dedicated') ?>
              <?= $actionForm('test_connection', $bCode, $bPlatform, t('bots.test.conn_btn'), 'btn-secondary btn-sm', 'dedicated') ?>
              <?= $actionForm('test_send', $bCode, $bPlatform, t('bots.test.send_btn'), 'btn-secondary btn-sm', 'dedicated') ?>
            <?php endif; ?>
            <?= $actionForm('bot_delete', $bCode, $bPlatform, t('core.common.delete'), 'btn-danger btn-sm', 'dedicated', t('bots.registry.delete_confirm')) ?>
          </div>
          <details class="bots-details"<?= empty($b['has_token']) ? ' open' : '' ?>>
            <summary><?= te('bots.registry.token_replace_btn') ?></summary>
            <form method="post">
              <?= $csrf ?>
              <input type="hidden" name="action" value="bot_token">
              <input type="hidden" name="tab" value="dedicated">
              <input type="hidden" name="code" value="<?= e($bCode) ?>">
              <input type="hidden" name="platform" value="<?= e($bPlatform) ?>">
              <div class="bots-form-row">
                <input name="token" required autocomplete="off" placeholder="<?= te('bots.registry.token_new') ?>">
                <button class="btn-primary btn-sm" type="submit"<?= $canManage ? '' : ' disabled' ?>><?= te('bots.registry.token_replace_btn') ?></button>
              </div>
            </form>
          </details>
          <details class="bots-details">
            <summary><?= te('bots.registry.edit') ?></summary>
            <form method="post">
              <?= $csrf ?>
              <input type="hidden" name="action" value="bot_save">
              <input type="hidden" name="tab" value="dedicated">
              <input type="hidden" name="code" value="<?= e($bCode) ?>">
              <input type="hidden" name="platform" value="<?= e($bPlatform) ?>">
              <input type="hidden" name="audience" value="<?= e((string)$b['audience']) ?>">
              <label class="bots-field"><?= te('bots.registry.title') ?>
                <input name="title" maxlength="80" value="<?= e((string)$b['title']) ?>" autocomplete="off">
              </label>
              <label class="bots-field"><?= te('bots.registry.purposes') ?>
                <input name="purposes" list="bots-purposes" value="<?= e(implode(', ', $bPurposes)) ?>" autocomplete="off" placeholder="ai_employees">
              </label>
              <div class="bots-actions">
                <button class="btn-primary btn-sm" type="submit"<?= $canManage ? '' : ' disabled' ?>><?= te('core.common.save') ?></button>
              </div>
            </form>
          </details>
        </section>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <datalist id="bots-purposes">
    <?php foreach ($purposeCatalog as $pid => $meta): ?>
      <option value="<?= e((string)$pid) ?>"><?= e($meta['label'] !== '' ? t((string)$meta['label']) : (string)$pid) ?></option>
    <?php endforeach; ?>
  </datalist>

  <details class="bots-card bots-add"<?= $registryBots === [] ? ' open' : '' ?>>
    <summary class="bots-card-title">＋ <?= te('bots.registry.add') ?></summary>
    <form method="post">
      <?= $csrf ?>
      <input type="hidden" name="action" value="bot_save">
      <input type="hidden" name="tab" value="dedicated">
      <label class="bots-field"><?= te('bots.registry.code') ?>
        <input name="code" required maxlength="16" pattern="[a-z0-9][a-z0-9\-]{0,15}" placeholder="ai-employees" autocomplete="off">
      </label>
      <label class="bots-field"><?= te('bots.registry.platform') ?>
        <select name="platform">
          <?php foreach (BotsConfig::PLATFORMS as $p): ?>
            <option value="<?= e($p) ?>"><?= e(t('bots.settings.platform.' . $p)) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="bots-field"><?= te('bots.registry.audience') ?>
        <select name="audience">
          <?php foreach (BotsConfig::AUDIENCES as $a): ?>
            <option value="<?= e($a) ?>"><?= e(t('bots.settings.audience.' . $a)) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="bots-field"><?= te('bots.registry.title') ?>
        <input name="title" maxlength="80" autocomplete="off">
      </label>
      <label class="bots-field"><?= te('bots.settings.token') ?>
        <input name="token" autocomplete="off">
      </label>
      <label class="bots-field"><?= te('bots.registry.purposes') ?>
        <input name="purposes" list="bots-purposes" autocomplete="off" placeholder="ai_employees">
      </label>
      <p class="muted"><?= te('bots.registry.purposes_hint') ?></p>
      <div class="page-actions">
        <button class="btn-primary" type="submit"<?= $canManage ? '' : ' disabled' ?>><?= te('core.common.save') ?></button>
      </div>
    </form>
  </details>

<?php else: ?>
  <form method="post">
    <?= $csrf ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="tab" value="extra">
    <section class="bots-card bots-section">
      <h3><?= te('bots.settings.sec.public_links') ?></h3>
      <p class="muted"><?= te('bots.settings.public_links_hint') ?></p>
      <label class="bots-field"><?= te('bots.settings.client_telegram_username') ?>
        <input name="client_telegram_username" value="<?= e($clientTelegramUsername) ?>" autocomplete="off" placeholder="likespabot">
      </label>
      <label class="bots-field"><?= te('bots.settings.client_max_bot_url') ?>
        <input name="client_max_bot_url" value="<?= e($clientMaxBotUrl) ?>" autocomplete="off" placeholder="https://max.ru/…">
      </label>
    </section>
    <section class="bots-card bots-section">
      <h3><?= te('bots.settings.sec.options') ?></h3>
      <label class="bots-check">
        <input type="checkbox" name="max_contact_link" value="1"<?= $maxContactLink ? ' checked' : '' ?>>
        <span><?= te('bots.settings.max_contact_link') ?><br><span class="muted"><?= te('bots.settings.max_contact_link_hint') ?></span></span>
      </label>
      <label class="bots-check">
        <input type="checkbox" name="max_ssl_insecure" value="1"<?= $maxSsl ? ' checked' : '' ?>>
        <span><?= te('bots.settings.max_ssl_insecure') ?></span>
      </label>
    </section>
    <section class="bots-card bots-section">
      <h3><?= te('bots.settings.sec.messenger') ?></h3>
      <label class="bots-check">
        <input type="checkbox" name="client_auto_create_on_contact" value="1"<?= !empty($clientAutoCreate) ? ' checked' : '' ?>>
        <span><?= te('bots.settings.client_auto_create') ?><br><span class="muted"><?= te('bots.settings.client_auto_create_hint') ?></span></span>
      </label>
      <label class="bots-field"><?= te('bots.settings.messenger_manager') ?>
        <select name="messenger_manager_user_id">
          <option value="0"><?= te('bots.settings.messenger_manager_none') ?></option>
          <?php foreach (($staffOptions ?? []) as $u): ?>
            <option value="<?= (int)$u['id'] ?>"<?= (int)($messengerManagerId ?? 0) === (int)$u['id'] ? ' selected' : '' ?>><?= e(UsersRepository::staffOptionLabel($u)) ?> (#<?= (int)$u['id'] ?>)</option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="bots-field"><?= te('bots.settings.messenger_ai') ?>
        <select name="messenger_ai_employee_id">
          <option value="0"><?= te('bots.settings.messenger_ai_none') ?></option>
          <?php foreach (($aiEmployees ?? []) as $emp): ?>
            <option value="<?= (int)$emp['id'] ?>"<?= (int)($messengerAiId ?? 0) === (int)$emp['id'] ? ' selected' : '' ?>><?= e((string)$emp['label']) ?></option>
          <?php endforeach; ?>
        </select>
        <span class="muted"><?= te('bots.settings.messenger_ai_hint') ?></span>
      </label>
      <label class="bots-field"><?= te('bots.settings.unverified_ttl_days') ?>
        <input type="number" name="unverified_ttl_days" min="1" max="365" value="<?= (int)($unverifiedTtlDays ?? 7) ?>">
      </label>
      <label class="bots-check">
        <input type="checkbox" name="purge_unverified" value="1"<?= !empty($purgeUnverified) ? ' checked' : '' ?>>
        <span><?= te('bots.settings.purge_unverified') ?></span>
      </label>
    </section>
    <div class="page-actions">
      <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    </div>
  </form>

  <?php
  $authLog = is_array($authLog ?? null) ? $authLog : [];
  ?>
  <section class="bots-card bots-section" style="margin-top:1.5rem">
    <h3><?= te('bots.settings.sec.auth_log') ?></h3>
    <p class="muted"><?= te('bots.settings.auth_log_hint') ?></p>
    <?php if ($authLog === []): ?>
      <p class="muted"><?= te('bots.settings.auth_log_empty') ?></p>
    <?php else: ?>
      <div class="table-wrap">
        <table class="data">
          <thead>
            <tr>
              <th><?= te('bots.settings.auth_log.when') ?></th>
              <th><?= te('bots.settings.auth_log.audience') ?></th>
              <th><?= te('bots.settings.auth_log.platform') ?></th>
              <th><?= te('bots.settings.auth_log.outcome') ?></th>
              <th><?= te('bots.settings.auth_log.phone') ?></th>
              <th><?= te('bots.settings.auth_log.chat') ?></th>
              <th><?= te('bots.settings.auth_log.detail') ?></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($authLog as $row): ?>
              <?php
                $ts = (int)($row['created_at'] ?? 0);
                $when = $ts > 0 ? date('Y-m-d H:i:s', $ts) : '—';
              ?>
              <tr>
                <td><?= e($when) ?></td>
                <td><?= e((string)($row['audience'] ?? '')) ?><?php
                  $bc = trim((string)($row['bot_code'] ?? ''));
                  if ($bc !== '' && $bc !== (string)($row['audience'] ?? '')): ?> / <?= e($bc) ?><?php endif; ?></td>
                <td><?= e((string)($row['platform'] ?? '')) ?></td>
                <td><code><?= e((string)($row['outcome'] ?? '')) ?></code></td>
                <td><?= e((string)(($row['phone'] ?? '') !== '' ? $row['phone'] : '—')) ?></td>
                <td><code><?= e((string)(($row['chat_id'] ?? '') !== '' ? $row['chat_id'] : '—')) ?></code></td>
                <td class="muted"><?= e((string)(($row['detail'] ?? '') !== '' ? $row['detail'] : '—')) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
<?php endif; ?>
