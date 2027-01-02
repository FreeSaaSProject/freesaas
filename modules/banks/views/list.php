<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var list<array{id:string,label:string,configured:bool,connection_id:int,setup_status?:string,setup_step?:string}> $providers */
/** @var bool $canConnect */
/** @var bool $canSync */
/** @var bool $canSettings */
/** @var list<array<string,mixed>> $fileLinks */
/** @var array<int,string> $ledgerAccounts */
/** @var list<array<string,mixed>> $hubPanels */
/** @var bool $autoSyncOn */
/** @var array{job_id:string,enabled:int,last_status:string,last_message:string,last_finished_at:int,every:?int}|null $cronStatus */
/** @var string $hubActive */
/** @var string $message */
/** @var string $error */
$autoSyncOn = !empty($autoSyncOn);
$cronStatus = is_array($cronStatus ?? null) ? $cronStatus : null;
$hubActive = in_array((string)($hubActive ?? ''), ['connections', 'import'], true)
    ? (string)$hubActive
    : 'connections';
$anyConfigured = false;
foreach ($providers as $p) {
    if (!empty($p['configured'])) {
        $anyConfigured = true;
        break;
    }
}
$hasConnections = $items !== [];
$showSetupNeeded = !$anyConfigured && !$hasConnections && $hubActive === 'connections';
?>
<section class="page-head">
  <div class="page-head-row">
    <div>
      <h1><?= te('banks.list.title') ?></h1>
      <p class="muted banks-cron-status">
        <?= te('banks.list.cron_status') ?>:
        <?php if (!$autoSyncOn): ?>
          <?= te('banks.list.cron_off') ?>
          <?php if (!empty($canSettings)): ?>
            · <a href="/banks/settings"><?= te('banks.hub.open_common_settings') ?></a>
          <?php endif; ?>
        <?php elseif ($cronStatus === null || (int)($cronStatus['last_finished_at'] ?? 0) < 1): ?>
          <?= te('banks.list.cron_never') ?>
          <?php if ($cronStatus !== null && (int)($cronStatus['every'] ?? 0) > 0): ?>
            · <?= e(t('banks.list.cron_every', ['n' => (int)$cronStatus['every']])) ?>
          <?php endif; ?>
        <?php else: ?>
          <?= e(t('banks.list.cron_last', [
              'when' => date('d.m.Y H:i', (int)$cronStatus['last_finished_at']),
              'status' => (string)($cronStatus['last_status'] !== '' ? $cronStatus['last_status'] : '—'),
          ])) ?>
          <?php if ((string)($cronStatus['last_message'] ?? '') !== ''): ?>
            · <?= e((string)$cronStatus['last_message']) ?>
          <?php endif; ?>
        <?php endif; ?>
      </p>
    </div>
    <div class="page-actions">
      <?php if (!empty($canSettings)): ?>
        <a class="btn-secondary" href="/banks/settings"><?= te('banks.hub.tab.settings') ?></a>
      <?php endif; ?>
    </div>
  </div>
</section>

<?php require __DIR__ . '/_hub_nav.php'; ?>

<?php if ($message !== ''): ?>
  <div class="flash flash-ok"><?= e($message) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
  <div class="flash flash-warn"><?= e($error) ?></div>
<?php endif; ?>

<div class="banks-hub-panel<?= $hubActive === 'connections' ? ' is-active' : '' ?>"
     data-hub-panel="connections"<?= $hubActive === 'connections' ? '' : ' hidden' ?>>

<?php if ($showSetupNeeded): ?>
  <div class="flash flash-warn">
    <?= te('banks.list.setup_needed') ?>
  </div>
<?php endif; ?>

<?php if (!$canConnect): ?>
  <div class="flash flash-warn"><?= te('banks.list.no_connect_perm') ?></div>
<?php endif; ?>

<p class="muted"><?= te('banks.list.sync_model') ?></p>

<section class="banks-connect-panel">
  <h2><?= te('banks.hub.sec.connections') ?></h2>
  <div class="table-wrap"><table class="data">
  <thead><tr>
    <th>ID</th>
    <th><?= te('banks.list.col.provider') ?></th>
    <th><?= te('banks.list.col.status') ?></th>
    <th><?= te('banks.list.col.party') ?></th>
    <th><?= te('banks.list.col.sync_role') ?></th>
    <th><?= te('banks.list.col.updated') ?></th>
    <th></th>
  </tr></thead>
  <tbody>
  <?php foreach ($items as $r): ?>
  <tr>
    <td class="muted"><?= (int)$r['id'] ?></td>
    <td><?php
      $prov = (string)$r['provider'];
      $mod = class_exists('BankProviders', false) ? BankProviders::moduleId($prov) : '';
      if ($mod !== '') {
          echo '<span class="hub-brand">' . ModuleIcons::pluginHtml($mod, BanksConfig::providerLabel($prov), 'sm') . '</span> ';
      }
      echo e(BanksConfig::providerLabel($prov));
    ?></td>
    <td><?= e(t('banks.status.' . (string)$r['status'])) ?></td>
    <td><?= e((string)(($r['label'] ?? '') !== '' ? $r['label'] : ($r['external_party'] ?? ''))) ?></td>
    <td>
      <?php if (!empty($r['in_auto_sync'])): ?>
        <span class="bank-chip"><?= te('banks.list.role_auto_sync') ?></span>
        <span class="muted">· <?= e(t('banks.list.syncing_n', ['n' => (int)($r['syncing_count'] ?? 0)])) ?></span>
      <?php elseif ((int)($r['linked_count'] ?? 0) > 0): ?>
        <span class="muted"><?= te('banks.list.role_linked_only') ?></span>
      <?php else: ?>
        <span class="muted"><?= te('banks.list.role_idle') ?></span>
      <?php endif; ?>
    </td>
    <td class="muted"><?= (int)$r['dt_update'] > 0 ? e(date('d.m.Y H:i', (int)$r['dt_update'])) : '—' ?></td>
    <td><a href="/banks/connections/<?= (int)$r['id'] ?>"><?= te('banks.list.open') ?></a></td>
  </tr>
  <?php endforeach; ?>
  <?php if (!$items): ?>
  <tr><td colspan="7" class="muted"><?= te('banks.list.empty') ?></td></tr>
  <?php endif; ?>
  </tbody></table></div>
</section>

<section class="banks-connect-panel">
  <h2><?= te('banks.list.connect_heading') ?></h2>
  <div class="banks-connect-grid">
    <?php foreach ($providers as $p):
      $connId = (int)($p['connection_id'] ?? 0);
      $configured = !empty($p['configured']);
      $setupStatus = (string)($p['setup_status'] ?? 'not_started');
      $setupHref = '/banks/setup/' . rawurlencode((string)$p['id']);
      $nConn = (int)($p['connections_count'] ?? 0);
      ?>
      <div class="banks-connect-card<?= $connId > 0 ? ' is-connected' : '' ?>">
        <div class="banks-connect-card-title"><?php
          $mod = class_exists('BankProviders', false) ? BankProviders::moduleId((string)$p['id']) : '';
          if ($mod !== '') {
              echo '<span class="hub-brand">' . ModuleIcons::pluginHtml($mod, (string)$p['label'], 'sm') . '</span> ';
          }
          echo e((string)$p['label']);
        ?></div>
        <?php if (empty($p['verified'])): ?>
          <p class="banks-unverified-chip" title="<?= te('banks.list.unverified_hint') ?>"><?= te('banks.list.unverified') ?></p>
        <?php endif; ?>
        <?= BanksConfig::portalLinksHtml((string)$p['id']) ?>
        <p class="muted banks-setup-chip"><?= e(t('banks.list.setup_status', ['status' => $setupStatus])) ?></p>
        <?php if ($nConn > 0): ?>
          <p class="muted banks-setup-chip"><?= e(t('banks.list.connections_n', ['n' => $nConn])) ?></p>
        <?php endif; ?>
        <div class="banks-connect-actions">
          <?php if (!empty($canSettings)): ?>
            <?php if ($configured || $connId > 0 || $setupStatus === 'ready' || $setupStatus === 'connected'): ?>
              <a class="btn-secondary" href="/banks/settings?tab=<?= e(urlencode((string)$p['id'])) ?>">
                <?= te('banks.list.open_settings') ?>
              </a>
            <?php endif; ?>
            <a class="btn-secondary" href="<?= e($setupHref) ?>">
              <?= $setupStatus === 'not_started' || $setupStatus === 'in_progress'
                  ? te('banks.list.setup_continue')
                  : te('banks.list.setup_wizard') ?>
            </a>
          <?php endif; ?>
          <?php if ($connId > 0): ?>
            <a class="btn-primary" href="/banks/connections/<?= $connId ?>">
              <?= te('banks.list.open') ?>
            </a>
            <?php if ($configured && $canConnect): ?>
              <a class="btn-secondary" href="/banks/oauth/<?= e((string)$p['id']) ?>/start"
                 title="<?= te('banks.list.reconnect_hint') ?>">
                <?= te('banks.list.reconnect') ?>
              </a>
            <?php endif; ?>
          <?php elseif ($configured && $canConnect): ?>
            <a class="btn-primary" href="/banks/oauth/<?= e((string)$p['id']) ?>/start">
              <?= te('banks.list.connect') ?>
            </a>
          <?php elseif (empty($canSettings)): ?>
            <span class="btn-secondary banks-connect-disabled" title="<?= te('banks.err.not_configured') ?>">
              <?= te('banks.err.not_configured') ?>
            </span>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</section>

<?php if (!empty($canSettings) && !empty($hubPanels) && is_array($hubPanels)): ?>
  <?php foreach ($hubPanels as $panel):
    if (!is_array($panel)) {
        continue;
    }
    $cards = is_array($panel['cards'] ?? null) ? $panel['cards'] : [];
    if ($cards === []) {
        continue;
    }
    ?>
<section class="banks-connect-panel">
  <h2><?= e((string)($panel['title'] ?? '')) ?></h2>
  <?php if ((string)($panel['lede'] ?? '') !== ''): ?>
    <p class="muted"><?= e((string)$panel['lede']) ?></p>
  <?php endif; ?>
  <div class="banks-connect-grid">
    <?php foreach ($cards as $card):
      if (!is_array($card)) {
          continue;
      }
      $env = (string)($card['env'] ?? '');
      $settingsHref = (string)($card['settings_href'] ?? '');
      $connectHref = (string)($card['connect_href'] ?? '');
      ?>
      <div class="banks-connect-card">
        <div class="banks-connect-card-title"><?= e((string)($card['label'] ?? '')) ?></div>
        <p class="muted">
          <?php if ($env !== ''): ?><span class="bank-chip"><?= e($env) ?></span> · <?php endif; ?>
          <?= e((string)($card['status'] ?? '')) ?>
        </p>
        <div class="banks-connect-actions">
          <?php if ($settingsHref !== ''): ?>
            <a class="btn-secondary" href="<?= e($settingsHref) ?>"><?= te('banks.list.open_settings') ?></a>
          <?php endif; ?>
          <?php if (!empty($canConnect) && $connectHref !== ''): ?>
            <a class="btn-primary" href="<?= e($connectHref) ?>"><?= te('banks.list.connect') ?></a>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</section>
  <?php endforeach; ?>
<?php endif; ?>

</div><!-- /connections panel -->

<div class="banks-hub-panel<?= $hubActive === 'import' ? ' is-active' : '' ?>"
     data-hub-panel="import"<?= $hubActive === 'import' ? '' : ' hidden' ?>>

<?php if (!empty($canConnect) || !empty($canSync)): ?>
<section class="banks-connect-panel banks-file-import-panel">
  <h2><?= te('banks.import.hub_title') ?></h2>
  <p class="muted"><?= te('banks.import.hub_hint') ?></p>

  <?php if (!empty($canConnect)): ?>
  <h3 class="banks-file-subhead"><?= te('banks.import.bind_heading') ?></h3>
  <form class="banks-sync-form banks-import-form" method="post" action="/banks/file-link">
    <input type="hidden" name="action" value="bind">
    <label><?= te('banks.import.format') ?>
      <select name="provider" required>
        <?php foreach (BankStatementFormats::options() as $opt): ?>
          <option value="<?= e((string)$opt['id']) ?>"><?= e((string)$opt['label']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('banks.import.account') ?>
      <select name="account_id" required>
        <option value="">—</option>
        <?php foreach (($ledgerAccounts ?? []) as $aid => $aname): ?>
          <option value="<?= (int)$aid ?>"><?= e((string)$aname) ?> (#<?= (int)$aid ?>)</option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('banks.import.account_number') ?>
      <input type="text" name="account_number" placeholder="<?= te('banks.import.account_number_ph') ?>" autocomplete="off">
    </label>
    <button type="submit" class="btn-primary"><?= te('banks.import.bind_submit') ?></button>
  </form>
  <?php endif; ?>

  <?php if (!empty($fileLinks) && is_array($fileLinks)): ?>
    <h3 class="banks-file-subhead"><?= te('banks.import.linked_heading') ?></h3>
    <div class="table-wrap"><table class="data banks-file-links-table">
      <thead><tr>
        <th><?= te('banks.list.col.provider') ?></th>
        <th><?= te('banks.import.account') ?></th>
        <th><?= te('banks.import.account_number') ?></th>
        <th><?= te('banks.list.col.updated') ?></th>
        <th></th>
      </tr></thead>
      <tbody>
      <?php foreach ($fileLinks as $fl):
        $flAid = (int)($fl['account_id'] ?? 0);
        $flName = (string)(($ledgerAccounts[$flAid] ?? '') !== '' ? $ledgerAccounts[$flAid] : ('#' . $flAid));
        ?>
        <tr>
          <td><?= e(BanksConfig::providerLabel((string)($fl['provider'] ?? ''))) ?></td>
          <td>
            <a href="<?= e(ListQuery::url('/ledger/moves', ['account_id' => (string)$flAid], [])) ?>">
              <?= e($flName) ?>
            </a>
          </td>
          <td class="muted"><?= e(trim((string)($fl['account_number'] ?? '')) !== ''
              ? (string)$fl['account_number']
              : (string)($fl['external_account_id'] ?? '—')) ?></td>
          <td class="muted"><?= (int)($fl['last_sync_at'] ?? 0) > 0
              ? e(date('d.m.Y H:i', (int)$fl['last_sync_at']))
              : '—' ?></td>
          <td class="banks-file-link-actions">
            <?php if (!empty($canSync)): ?>
            <form class="banks-import-form banks-import-form--inline" method="post" action="/banks/import-file" enctype="multipart/form-data">
              <input type="hidden" name="account_id" value="<?= $flAid ?>">
              <label class="btn-secondary banks-file-pick">
                <span><?= te('banks.import.choose_file') ?></span>
                <input type="file" name="statement" accept="<?= e(BankStatementFormats::acceptAttr()) ?>" required class="visually-hidden" onchange="this.form.requestSubmit()">
              </label>
            </form>
            <form method="post" action="/banks/relink-orphans" class="banks-import-form--inline"
                  title="<?= te('banks.relink.hint') ?>">
              <input type="hidden" name="account_id" value="<?= $flAid ?>">
              <input type="hidden" name="provider" value="<?= e((string)($fl['provider'] ?? 'card_csv')) ?>">
              <input type="hidden" name="day_slack" value="3">
              <button type="submit" class="btn-secondary"><?= te('banks.relink.submit') ?></button>
            </form>
            <?php endif; ?>
            <?php if (!empty($canConnect)): ?>
            <form method="post" action="/banks/file-link" onsubmit="return confirm(<?= tj('banks.import.unbind_confirm') ?>);">
              <input type="hidden" name="action" value="unbind">
              <input type="hidden" name="link_id" value="<?= (int)($fl['id'] ?? 0) ?>">
              <button type="submit" class="btn-secondary"><?= te('banks.import.unbind') ?></button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php else: ?>
    <p class="muted"><?= te('banks.import.no_links') ?></p>
  <?php endif; ?>
</section>
<?php else: ?>
  <div class="flash flash-warn"><?= te('banks.list.no_connect_perm') ?></div>
<?php endif; ?>

</div><!-- /import panel -->
