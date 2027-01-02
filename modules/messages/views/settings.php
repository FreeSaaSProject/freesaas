<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $accounts */
/** @var array<string,mixed>|null $active */
/** @var bool $showAdd */
/** @var array<int,list<array<string,mixed>>> $devicesByAccount */
/** @var list<array<string,mixed>> $connected */
/** @var array<string,array<string,mixed>> $providers */
/** @var list<array{host_id:int,host_name:string,slot:string,label:string}> $slotChoices */
/** @var list<array{host_id:int,host_name:string,slot:string,label:string}> $windowChoices */
/** @var string $issued */
/** @var bool $agentSend */
/** @var bool $shared */
/** @var bool $employeesOn */
/** @var bool $triggers */
/** @var int $triggerEmployee */
/** @var list<array{id:int,label:string,user_id:int}> $employeeOptions */
/** @var bool $clientsOn */
/** @var string $clientsFlash */
/** @var string $error */
/** @var bool $hasSim */
/** @var array<string,mixed> $live */
$active = is_array($active ?? null) ? $active : null;
$showAdd = !empty($showAdd);
$live = is_array($live ?? null) ? $live : [];
$windowChoices = is_array($windowChoices ?? null) ? $windowChoices : [];
$connected = is_array($connected ?? null) ? $connected : [];
$employeesOn = !empty($employeesOn);
$triggers = !empty($triggers);
$triggerEmployee = (int)($triggerEmployee ?? 0);
$employeeOptions = is_array($employeeOptions ?? null) ? $employeeOptions : [];
$triggerLabel = '';
foreach ($employeeOptions as $opt) {
    if ((int)$opt['id'] === $triggerEmployee) {
        $triggerLabel = (string)$opt['label'];
        break;
    }
}
$agentSend = !empty($agentSend);
$shared = !empty($shared);
$clientsOn = !empty($clientsOn);
$clientsFlash = (string)($clientsFlash ?? '');
?>
<section class="page-head"><p class="lede"><?= te('messages.settings.lede') ?></p></section>
<?php if ($shared): ?>
<p class="messages-share-banner" role="status"><?= te('messages.share.banner') ?></p>
<?php endif; ?>
<?php if ($error !== ''): ?><p class="flash-error"><?= e($error) ?></p><?php endif; ?>
<?php if ($clientsFlash !== ''): ?><p class="flash-ok"><?= e($clientsFlash) ?></p><?php endif; ?>
<?php if ($issued !== ''): ?>
  <p class="flash-ok"><?= te('messages.settings.token_once') ?></p>
  <p><code><?= e($issued) ?></code></p>
<?php endif; ?>

<nav class="section-settings-tabs" aria-label="<?= te('messages.settings.title') ?>">
  <?php foreach ($accounts as $account): ?>
    <a href="/messages/settings?account=<?= (int)$account['ID'] ?>"<?= !$showAdd && is_array($active) && (int)$active['ID'] === (int)$account['ID'] ? ' aria-current="page"' : '' ?>><?= e(MessagesUi::accountLabel($account, $accounts)) ?></a>
  <?php endforeach; ?>
  <a href="/messages/settings?tab=add"<?= $showAdd ? ' aria-current="page"' : '' ?>><?= te('messages.settings.add_account') ?></a>
</nav>

<?php if ($showAdd): ?>
  <?php if ($providers === []): ?>
    <p class="muted"><?= te('messages.settings.no_providers') ?></p>
  <?php else: ?>
    <section class="card messages-settings-card">
      <h2><?= te('messages.settings.add_account') ?></h2>
      <form method="post" class="messages-filters">
        <input type="hidden" name="action" value="account_create">
        <div class="messages-provider-marks">
          <?php foreach ($providers as $provider): ?>
            <span class="hub-brand"><?= ModuleIcons::pluginHtml((string)($provider['module'] ?? ''), t((string)$provider['label_key']), 'sm') ?><?= te((string)$provider['label_key']) ?></span>
          <?php endforeach; ?>
        </div>
        <select name="provider">
          <?php foreach ($providers as $provider): ?>
            <option value="<?= e((string)$provider['id']) ?>"><?= te((string)$provider['label_key']) ?></option>
          <?php endforeach; ?>
        </select>
        <input type="text" name="ext_id" required placeholder="<?= te('messages.settings.ext') ?>">
        <input type="text" name="title" placeholder="<?= te('messages.settings.account_title') ?>">
        <button type="submit"><?= te('messages.settings.add_account') ?></button>
      </form>
    </section>
  <?php endif; ?>
  <?php if (!empty($hasSim)): ?>
    <form method="post" class="page-actions">
      <input type="hidden" name="action" value="sync_api">
      <button type="submit"><?= te('messages.settings.sync') ?></button>
    </form>
  <?php endif; ?>
<?php elseif (is_array($active)): ?>
  <?php
    $accountId = (int)$active['ID'];
    $provider = (string)$active['PROVIDER'];
    $mode = MessagesPolicy::mode($active);
    $boundHost = (int)($active['EDGE_HOST_ID'] ?? 0);
    $boundSlot = (string)($active['SLOT'] ?? '');
    $boundRef = $boundHost > 0 && $boundSlot !== '' ? $boundHost . ':' . $boundSlot : '';
    $edge = in_array($provider, ['max', 'telegram', 'whatsapp', 'instagram'], true);
    $liveLabel = '';
    if ($live !== []) {
        if (!empty($live['need_qr']) || !empty($live['need_login'])) {
            $liveLabel = t('messages.settings.live_login');
        } elseif (!empty($live['session_ready'])) {
            $liveLabel = t('messages.settings.live_ready');
        } else {
            $liveLabel = t('messages.settings.live_down');
        }
    }
    $boundLabel = '';
    foreach ($slotChoices as $choice) {
        $ref = (int)$choice['host_id'] . ':' . (string)$choice['slot'];
        if ($boundRef === $ref) {
            $boundLabel = (string)$choice['host_name'] . ' · ' . (string)$choice['label'];
            break;
        }
    }
    if ($boundLabel === '' && $boundRef !== '') {
        $boundLabel = $boundSlot;
    }
    $devices = $devicesByAccount[$accountId] ?? [];
    $activeDevice = null;
    foreach ($devices as $device) {
        if ((int)$device['ENABLED'] === 1 && (int)$device['REVOKED_AT'] === 0) {
            $activeDevice = $device;
            break;
        }
    }
  ?>
  <section class="card messages-settings-card">
    <h2><?= e(MessagesUi::accountLabel($active, $accounts)) ?></h2>
    <p class="muted"><?= e(MessagesUi::channelLabel($provider)) ?><?php if ($liveLabel !== ''): ?> · <?= e($liveLabel) ?><?php endif; ?></p>
    <p class="muted"><?= te('messages.settings.isolation') ?></p>

    <h3><?= te('messages.settings.mode') ?></h3>
    <p><?= te($mode === 'connected' ? 'messages.settings.mode_now_connected' : 'messages.settings.mode_now_all') ?></p>
    <p class="muted"><?= te($mode === 'connected' ? 'messages.settings.mode_connected_hint' : 'messages.settings.mode_all_hint') ?></p>
    <?php if ($mode !== 'connected'): ?>
      <form method="post" class="messages-inline">
        <input type="hidden" name="action" value="account_mode">
        <input type="hidden" name="account_id" value="<?= $accountId ?>">
        <input type="hidden" name="mode" value="connected">
        <input type="hidden" name="keep" value="1">
        <button type="submit"><?= te('messages.settings.mode_keep') ?></button>
      </form>
      <form method="post" class="messages-inline">
        <input type="hidden" name="action" value="account_mode">
        <input type="hidden" name="account_id" value="<?= $accountId ?>">
        <input type="hidden" name="mode" value="connected">
        <input type="hidden" name="keep" value="0">
        <button type="submit"><?= te('messages.settings.mode_clear') ?></button>
      </form>
    <?php else: ?>
      <form method="post" class="messages-inline">
        <input type="hidden" name="action" value="account_mode">
        <input type="hidden" name="account_id" value="<?= $accountId ?>">
        <input type="hidden" name="mode" value="all">
        <button type="submit"><?= te('messages.settings.mode_all') ?></button>
      </form>
    <?php endif; ?>

    <?php if ($edge): ?>
      <h3><?= te('messages.settings.window') ?></h3>
      <?php if (count($windowChoices) <= 1): ?>
        <?php if ($boundLabel !== ''): ?>
          <p><?= e($boundLabel) ?></p>
        <?php elseif ($windowChoices === [] && $slotChoices !== []): ?>
          <p class="muted"><?= te('messages.settings.window_taken') ?></p>
        <?php else: ?>
          <p class="muted"><?= te('messages.settings.window_none') ?></p>
        <?php endif; ?>
      <?php else: ?>
        <form method="post" class="messages-filters">
          <input type="hidden" name="action" value="account_bind">
          <input type="hidden" name="account_id" value="<?= $accountId ?>">
          <select name="slot_ref">
            <option value=""><?= te('messages.settings.slot_auto') ?></option>
            <?php foreach ($windowChoices as $choice): ?>
              <?php $ref = (int)$choice['host_id'] . ':' . (string)$choice['slot']; ?>
              <option value="<?= e($ref) ?>"<?= $boundRef === $ref ? ' selected' : '' ?>>
                <?= e((string)$choice['host_name'] . ' · ' . (string)$choice['label']) ?>
              </option>
            <?php endforeach; ?>
          </select>
          <button type="submit"><?= te('messages.settings.bind') ?></button>
        </form>
      <?php endif; ?>
    <?php endif; ?>

    <h3><?= te('messages.settings.devices') ?></h3>
    <p class="muted"><?= te('messages.settings.device_one') ?></p>
    <?php if (is_array($activeDevice)): ?>
      <p>
        <?= e((string)$activeDevice['LABEL']) ?> · <?= e((string)$activeDevice['TOKEN_PREFIX']) ?>…
        <form method="post" class="messages-inline">
          <input type="hidden" name="action" value="device_revoke">
          <input type="hidden" name="account_id" value="<?= $accountId ?>">
          <input type="hidden" name="device_id" value="<?= (int)$activeDevice['ID'] ?>">
          <button type="submit"><?= te('messages.settings.revoke') ?></button>
        </form>
      </p>
    <?php else: ?>
      <form method="post" class="messages-filters">
        <input type="hidden" name="action" value="device_create">
        <input type="hidden" name="account_id" value="<?= $accountId ?>">
        <input type="text" name="device_id" value="mac" placeholder="<?= te('messages.settings.device_id') ?>">
        <input type="text" name="label" placeholder="<?= te('messages.settings.device_label') ?>">
        <button type="submit"><?= te('messages.settings.issue') ?></button>
      </form>
    <?php endif; ?>

    <?php
      $tdlibLogin = $provider === 'telegram' && $boundRef !== ''
          && in_array((string)($live['detail'] ?? ''), ['phone', 'code', 'password', 'api_missing', 'libtdjson_missing'], true);
    ?>
    <?php if ($tdlibLogin): ?>
      <h3><?= te('messages.settings.login') ?></h3>
      <form method="post" class="messages-filters">
        <input type="hidden" name="action" value="channel_login">
        <input type="hidden" name="account_id" value="<?= $accountId ?>">
        <input type="text" name="phone" placeholder="<?= te('messages.settings.login_phone') ?>" autocomplete="off">
        <input type="text" name="code" placeholder="<?= te('messages.settings.login_code') ?>" autocomplete="off">
        <input type="password" name="password" placeholder="<?= te('messages.settings.login_password') ?>" autocomplete="off">
        <button type="submit"><?= te('messages.settings.login') ?></button>
      </form>
    <?php elseif ($provider === 'telegram' && $boundRef !== '' && (!empty($live['need_qr']) || !empty($live['need_login']))): ?>
      <p class="muted"><?= te('messages.settings.login_qr') ?></p>
    <?php endif; ?>

    <?php if ($mode === 'connected'): ?>
      <h3><?= te('messages.settings.connected') ?></h3>
      <?php if ($connected === []): ?>
        <p class="muted"><?= te('messages.settings.connected_empty') ?></p>
      <?php else: ?>
        <ul class="messages-list">
          <?php foreach ($connected as $chat): ?>
            <li>
              <a href="/messages/chat/<?= (int)$chat['ID'] ?>"><?= e((string)$chat['TITLE']) ?></a>
              <form method="post" class="messages-inline">
                <input type="hidden" name="action" value="chat_disconnect">
                <input type="hidden" name="account_id" value="<?= $accountId ?>">
                <input type="hidden" name="chat_id" value="<?= (int)$chat['ID'] ?>">
                <button type="submit"><?= te('messages.chat.disconnect') ?></button>
              </form>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    <?php endif; ?>
  </section>
<?php endif; ?>

<section class="card messages-settings-card">
  <h2><?= te('messages.settings.share') ?></h2>
  <p><?= te($shared ? 'messages.settings.share_now_on' : 'messages.settings.share_now_off') ?></p>
  <p class="muted"><?= te('messages.settings.share_warn') ?></p>
  <?php if ($shared): ?>
    <form method="post" class="messages-inline">
      <input type="hidden" name="action" value="share">
      <?php if (is_array($active)): ?><input type="hidden" name="account_id" value="<?= (int)$active['ID'] ?>"><?php endif; ?>
      <input type="hidden" name="on" value="0">
      <button type="submit"><?= te('messages.settings.share_disable') ?></button>
    </form>
  <?php else: ?>
    <form method="post" class="messages-inline" onsubmit="return confirm(<?= tj('messages.settings.share_confirm') ?>);">
      <input type="hidden" name="action" value="share">
      <?php if (is_array($active)): ?><input type="hidden" name="account_id" value="<?= (int)$active['ID'] ?>"><?php endif; ?>
      <input type="hidden" name="on" value="1">
      <button type="submit"><?= te('messages.settings.share_enable') ?></button>
    </form>
  <?php endif; ?>
</section>

<?php if ($employeesOn): ?>
<section class="card messages-settings-card">
  <h2><?= te('messages.settings.triggers') ?></h2>
  <?php if (!$shared): ?>
    <p><?= te('messages.settings.triggers_need_share') ?></p>
  <?php else: ?>
    <p><?= te($triggers ? 'messages.settings.triggers_now_on' : 'messages.settings.triggers_now_off') ?></p>
    <p class="muted"><?= te('messages.settings.triggers_hint') ?></p>
    <?php if ($triggers): ?>
      <?php if ($triggerLabel !== ''): ?>
        <p><?= e(t('messages.settings.triggers_employee', ['name' => $triggerLabel])) ?></p>
      <?php endif; ?>
      <form method="post" class="messages-inline">
        <input type="hidden" name="action" value="triggers">
        <?php if (is_array($active)): ?><input type="hidden" name="account_id" value="<?= (int)$active['ID'] ?>"><?php endif; ?>
        <input type="hidden" name="on" value="0">
        <button type="submit"><?= te('messages.settings.triggers_disable') ?></button>
      </form>
    <?php elseif ($employeeOptions === []): ?>
      <p class="muted"><?= te('messages.settings.triggers_none') ?></p>
    <?php else: ?>
      <form method="post" class="messages-inline" onsubmit="return confirm(<?= tj('messages.settings.triggers_confirm') ?>);">
        <input type="hidden" name="action" value="triggers">
        <?php if (is_array($active)): ?><input type="hidden" name="account_id" value="<?= (int)$active['ID'] ?>"><?php endif; ?>
        <input type="hidden" name="on" value="1">
        <label><?= te('messages.settings.triggers_pick') ?>
          <select name="employee_id" required>
            <option value=""><?= te('messages.settings.triggers_pick') ?></option>
            <?php foreach ($employeeOptions as $opt): ?>
              <option value="<?= (int)$opt['id'] ?>"<?= (int)$opt['id'] === $triggerEmployee ? ' selected' : '' ?>><?= e((string)$opt['label']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <button type="submit"><?= te('messages.settings.triggers_enable') ?></button>
      </form>
    <?php endif; ?>
  <?php endif; ?>
</section>
<?php endif; ?>

<section class="card messages-settings-card">
  <h2><?= te('messages.settings.agent_send') ?></h2>
  <p><?= te($agentSend ? 'messages.settings.agent_send_now_on' : 'messages.settings.agent_send_now_off') ?></p>
  <p class="muted"><?= te('messages.settings.agent_send_hint') ?></p>
  <?php if ($agentSend): ?>
    <form method="post" class="messages-inline">
      <input type="hidden" name="action" value="agent_send">
      <?php if (is_array($active)): ?><input type="hidden" name="account_id" value="<?= (int)$active['ID'] ?>"><?php endif; ?>
      <input type="hidden" name="on" value="0">
      <button type="submit"><?= te('messages.settings.agent_send_disable') ?></button>
    </form>
  <?php else: ?>
    <form method="post" class="messages-inline" onsubmit="return confirm(<?= tj('messages.settings.agent_send_confirm') ?>);">
      <input type="hidden" name="action" value="agent_send">
      <?php if (is_array($active)): ?><input type="hidden" name="account_id" value="<?= (int)$active['ID'] ?>"><?php endif; ?>
      <input type="hidden" name="on" value="1">
      <button type="submit"><?= te('messages.settings.agent_send_enable') ?></button>
    </form>
  <?php endif; ?>
</section>

<?php if ($clientsOn): ?>
<section class="card messages-settings-card">
  <h2><?= te('messages.settings.clients') ?></h2>
  <p class="muted"><?= te('messages.settings.clients_lede') ?></p>
  <form method="post" class="messages-inline" onsubmit="return confirm(<?= tj('messages.settings.clients_auto_confirm') ?>);">
    <input type="hidden" name="action" value="clients_auto">
    <?php if (is_array($active)): ?><input type="hidden" name="account_id" value="<?= (int)$active['ID'] ?>"><?php endif; ?>
    <button type="submit"><?= te('messages.settings.clients_auto') ?></button>
  </form>
</section>
<?php endif; ?>

<section class="card messages-settings-card">
  <h2><?= te('messages.settings.reset') ?></h2>
  <p class="muted"><?= te('messages.settings.reset_lede') ?></p>
  <form method="post" class="messages-inline" onsubmit="return confirm(<?= tj('messages.settings.disconnect_all_confirm') ?>);">
    <input type="hidden" name="action" value="chats_disconnect_all">
    <?php if (is_array($active)): ?><input type="hidden" name="account_id" value="<?= (int)$active['ID'] ?>"><?php endif; ?>
    <button type="submit"><?= te('messages.settings.disconnect_all') ?></button>
  </form>
  <form method="post" class="messages-inline" onsubmit="return confirm(<?= tj('messages.settings.contacts_delete_all_confirm') ?>);">
    <input type="hidden" name="action" value="contacts_delete_all">
    <?php if (is_array($active)): ?><input type="hidden" name="account_id" value="<?= (int)$active['ID'] ?>"><?php endif; ?>
    <button type="submit"><?= te('messages.settings.contacts_delete_all') ?></button>
  </form>
</section>
