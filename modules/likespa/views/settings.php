<?php
declare(strict_types=1);
/** @var string $message */
/** @var string $error */
/** @var array<string,string> $cfg */
/** @var array{flyer_enabled:int,flyer_discount:int,promo_position_ids:list<int>,promo_discounts:array<int,int|string>,discount_types?:array<int,int|string>} $flyerPromo */
/** @var array<int,string> $statusOptions */
/** @var array<int,string> $procedureTypeOptions */
/** @var list<array{user_id:int,uid:string,updated_at:int,name:string}> $staffDebtsBraceletUsers */
/** @var array<int,true> $staffDebtsExcludeIds */
/** @var int $freeTicketThreshold */
/** @var string $legacyApiKeyPlain */
/** @var bool $legacyApiKeyJustGenerated */
/** @var string $legacyApiKeyMasked */
/** @var string $legacyApiBase */
$legacyApiKeyPlain = (string)($legacyApiKeyPlain ?? '');
$legacyApiKeyJustGenerated = !empty($legacyApiKeyJustGenerated);
$legacyApiKeyMasked = (string)($legacyApiKeyMasked ?? '');
$legacyApiBase = rtrim((string)($legacyApiBase ?? ''), '/');
$legacyApiKeySet = ($cfg['legacy_api_key_set'] ?? '0') === '1' || $legacyApiKeyJustGenerated;
$c = static function (string $key, string $fallback = '') use ($cfg): string {
    return (string)($cfg[$key] ?? $fallback);
};
$on = static function (string $key) use ($c): bool {
    return $c($key, '0') === '1';
};
$selectedPositions = array_fill_keys($flyerPromo['promo_position_ids'] ?? [], true);
$promoDiscounts = is_array($flyerPromo['promo_discounts'] ?? null) ? $flyerPromo['promo_discounts'] : [];
$discountTypes = is_array($flyerPromo['discount_types'] ?? null) ? $flyerPromo['discount_types'] : [];
?>
<section class="page-head">
  <p class="lede"><?= te('likespa.settings.lede') ?></p>
  <p class="muted"><?= te('likespa.settings.ini_hint') ?></p>
  <p class="muted"><?= te('likespa.settings.system_hint') ?></p>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<form method="post" class="form-grid likespa-settings">
  <fieldset>
    <legend><?= te('likespa.settings.sec.features') ?></legend>
    <label class="check"><input type="checkbox" name="term_scans_enabled" value="1"<?= $on('term_scans_enabled') ? ' checked' : '' ?>> <?= te('likespa.settings.term_scans_enabled') ?></label>
    <label class="check"><input type="checkbox" name="promo_enabled" value="1"<?= $on('promo_enabled') ? ' checked' : '' ?>> <?= te('likespa.settings.promo_enabled') ?></label>
    <label class="check"><input type="checkbox" name="dops_enabled" value="1"<?= $on('dops_enabled') ? ' checked' : '' ?>> <?= te('likespa.settings.dops_enabled') ?></label>
    <label class="check"><input type="checkbox" name="restores_enabled" value="1"<?= $on('restores_enabled') ? ' checked' : '' ?>> <?= te('likespa.settings.restores_enabled') ?></label>
    <label class="check"><input type="checkbox" name="employee_settle_enabled" value="1"<?= $on('employee_settle_enabled') ? ' checked' : '' ?>> <?= te('likespa.settings.employee_settle_enabled') ?></label>
    <label class="check"><input type="checkbox" name="staff_debts_enabled" value="1"<?= $on('staff_debts_enabled') ? ' checked' : '' ?>> <?= te('likespa.settings.staff_debts_enabled') ?></label>
  </fieldset>

  <fieldset>
    <legend><?= te('likespa.settings.sec.legacy_api') ?></legend>
    <p class="muted"><?= te('likespa.settings.legacy_api_hint') ?></p>
    <label class="check"><input type="checkbox" name="legacy_api_enabled" value="1"<?= $on('legacy_api_enabled') ? ' checked' : '' ?>> <?= te('likespa.settings.legacy_api_enabled') ?></label>
    <label><?= te('likespa.settings.legacy_api_termy_category') ?>
      <input type="number" name="legacy_api_termy_category" min="1" step="1"
             value="<?= (int)$c('legacy_api_termy_category', '16') ?>">
    </label>

    <div class="likespa-legacy-api-key">
      <p class="muted"><?= te('likespa.settings.legacy_api_key') ?></p>
      <?php if ($legacyApiKeySet): ?>
        <p>
          <?= te('likespa.settings.legacy_api_key.status_ok') ?>
          <?php if ($legacyApiKeyMasked !== ''): ?>
            <code><?= e($legacyApiKeyMasked) ?></code>
          <?php endif; ?>
          <?php if ($legacyApiKeyPlain !== ''): ?>
            <button type="button" class="btn-secondary" data-copy-text="<?= e($legacyApiKeyPlain) ?>"><?= te('likespa.settings.legacy_api_key.btn_copy') ?></button>
          <?php endif; ?>
        </p>
        <?php if ($legacyApiKeyJustGenerated && $legacyApiKeyPlain !== ''): ?>
          <p class="flash flash-ok">
            <?= te('likespa.settings.legacy_api_key.generated_once') ?>
            <code class="likespa-legacy-api-key-plain"><?= e($legacyApiKeyPlain) ?></code>
          </p>
        <?php endif; ?>
      <?php else: ?>
        <p class="muted"><?= te('likespa.settings.legacy_api_key_empty') ?></p>
      <?php endif; ?>
      <p class="muted"><?= te('likespa.settings.legacy_api_key.save_note') ?></p>
      <label><?= te('likespa.settings.legacy_api_key.manual') ?>
        <input type="password" name="legacy_api_key" value="" autocomplete="new-password">
        <span class="muted"><?= te('likespa.settings.legacy_api_key_hint') ?></span>
      </label>
    </div>

    <label><?= te('likespa.settings.legacy_api_allowed_ips') ?>
      <input type="text" name="legacy_api_allowed_ips" value="<?= e($c('legacy_api_allowed_ips')) ?>"
             autocomplete="off" placeholder="203.0.113.10, 10.0.0.0/8">
      <span class="muted"><?= te('likespa.settings.legacy_api_allowed_ips_hint') ?></span>
    </label>
    <label><?= te('likespa.settings.lead_sec_api') ?>
      <input type="number" name="lead_sec_api" min="0" max="7200" step="60"
             value="<?= (int)$c('lead_sec_api', '600') ?>">
      <span class="muted"><?= te('likespa.settings.lead_sec_api_hint') ?></span>
    </label>
    <label><?= te('likespa.settings.lead_sec_termy') ?>
      <input type="number" name="lead_sec_termy" min="0" max="7200" step="60"
             value="<?= (int)$c('lead_sec_termy', '1200') ?>">
      <span class="muted"><?= te('likespa.settings.lead_sec_termy_hint') ?></span>
    </label>
    <p><a href="/likespa/legacy-api/status"><?= te('likespa.legacy_api.status_title') ?></a></p>

    <details class="likespa-legacy-api-docs">
      <summary><?= te('likespa.settings.legacy_api_docs.title') ?></summary>
      <p class="muted"><?= te('likespa.settings.legacy_api_docs.lede') ?></p>
      <p><?= te('likespa.settings.legacy_api_docs.auth') ?></p>
      <ul>
        <li><code>X-Likespa-Api-Key: &lt;key&gt;</code></li>
        <li><code>?api_key=&lt;key&gt;</code> <?= te('likespa.settings.legacy_api_docs.or') ?> <code>?key=&lt;key&gt;</code></li>
        <li><?= te('likespa.settings.legacy_api_docs.ip_or') ?></li>
      </ul>
      <p><?= te('likespa.settings.legacy_api_docs.base') ?>
        <?php if ($legacyApiBase !== ''): ?>
          <a href="<?= e($legacyApiBase) ?>/api.php?endpoint=health" target="_blank" rel="noopener"><?= e($legacyApiBase) ?>/api.php</a>
        <?php else: ?>
          <code>/api.php</code>
        <?php endif; ?>
      </p>
      <p class="muted"><?= te('likespa.settings.legacy_api_docs.endpoints') ?></p>
      <pre class="codeblock"><?php
        $base = $legacyApiBase !== '' ? $legacyApiBase : 'https://example.com';
        echo e(
            "# health\n"
            . "curl -sS -H 'X-Likespa-Api-Key: YOUR_KEY' \\\n"
            . "  '" . $base . "/api.php?endpoint=health'\n\n"
            . "# employee by phone (Termy staff bot)\n"
            . "curl -sS -H 'X-Likespa-Api-Key: YOUR_KEY' \\\n"
            . "  '" . $base . "/api.php?endpoint=get_employee_status&phone=79277227504'\n\n"
            . "# same via query param\n"
            . "curl -sS '" . $base . "/api.php?endpoint=get_employee_status&phone=79277227504&api_key=YOUR_KEY'\n\n"
            . "# Termy catalog API\n"
            . "curl -sS -H 'X-Likespa-Api-Key: YOUR_KEY' \\\n"
            . "  '" . $base . "/api_termy.php?endpoint=health'"
        );
      ?></pre>
      <p>
        <a href="/likespa/legacy-api/status"><?= te('likespa.legacy_api.status_title') ?></a>
        ·
        <a href="<?= e(($legacyApiBase !== '' ? $legacyApiBase : '') . '/api.php?endpoint=health') ?>" target="_blank" rel="noopener"><?= te('likespa.settings.legacy_api_docs.link_health') ?></a>
      </p>
    </details>
  </fieldset>

  <fieldset>
    <legend><?= te('likespa.settings.sec.free_ticket') ?></legend>
    <label><?= te('likespa.settings.free_ticket_threshold') ?>
      <input type="number" name="free_ticket_threshold" min="0" step="1"
             value="<?= (int)($freeTicketThreshold ?? 0) ?>">
      <span class="muted"><?= te('likespa.settings.free_ticket_threshold_hint') ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('likespa.settings.sec.terminal_price') ?></legend>
    <?php $priceDec = (int)$c('terminal_price_decimals', '0'); ?>
    <label><?= te('likespa.settings.terminal_price_decimals') ?>
      <select name="terminal_price_decimals">
        <option value="0"<?= $priceDec !== 2 ? ' selected' : '' ?>><?= te('likespa.settings.terminal_price_decimals.0') ?></option>
        <option value="2"<?= $priceDec === 2 ? ' selected' : '' ?>><?= te('likespa.settings.terminal_price_decimals.2') ?></option>
      </select>
      <span class="muted"><?= te('likespa.settings.terminal_price_decimals_hint') ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('likespa.settings.sec.flyer') ?></legend>
    <label class="check"><input type="checkbox" name="flyer_enabled" value="1"<?= !empty($flyerPromo['flyer_enabled']) ? ' checked' : '' ?>> <?= te('likespa.settings.flyer_enabled') ?></label>
    <label><?= te('likespa.settings.flyer_discount') ?>
      <input type="number" name="flyer_discount" min="0" max="100" value="<?= (int)($flyerPromo['flyer_discount'] ?? 0) ?>">
      <span class="muted"><?= te('likespa.settings.flyer_discount_hint') ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('likespa.settings.sec.promo_discounts') ?></legend>
    <p class="muted"><?= te('likespa.settings.promo_positions_hint') ?></p>
    <?php if ($statusOptions === []): ?>
      <p class="muted"><?= te('likespa.settings.promo_positions_empty') ?></p>
    <?php else: ?>
      <div class="check-grid check-grid-tall likespa-promo-positions">
        <?php foreach ($statusOptions as $sid => $sname): ?>
          <label class="check">
            <input type="checkbox" name="promo_position_ids[]" value="<?= (int)$sid ?>"<?= !empty($selectedPositions[(int)$sid]) ? ' checked' : '' ?>>
            <?= e($sname) ?> <span class="muted">#<?= (int)$sid ?></span>
          </label>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <p class="muted"><?= te('likespa.settings.promo_discounts_hint') ?></p>
    <?php if ($procedureTypeOptions === []): ?>
      <p class="muted"><?= te('likespa.settings.promo_discounts_empty') ?></p>
    <?php else: ?>
      <div class="table-wrap likespa-promo-discounts">
        <table class="data">
          <thead>
            <tr>
              <th><?= te('likespa.settings.promo_discounts.col.type') ?></th>
              <th><?= te('likespa.settings.promo_discounts.col.pct') ?></th>
              <th><?= te('likespa.settings.promo_discounts.col.state') ?></th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($procedureTypeOptions as $tid => $tlabel):
              $val = $promoDiscounts[(int)$tid] ?? '';
              $onType = $val !== '' && (int)$val > 0;
              ?>
            <tr>
              <td><?= e($tlabel) ?> <span class="muted">#<?= (int)$tid ?></span></td>
              <td>
                <input type="number" name="promo_discounts[<?= (int)$tid ?>]" min="0" max="100" step="1"
                       value="<?= $onType ? e((string)(int)$val) : '' ?>"
                       placeholder="%" class="likespa-promo-discount-input">
              </td>
              <td class="<?= $onType ? 'likespa-promo-on' : 'muted' ?>">
                <?= $onType ? te('likespa.settings.promo_discounts.on') : te('likespa.settings.promo_discounts.off') ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </fieldset>

  <fieldset>
    <legend><?= te('likespa.settings.sec.discount_types') ?></legend>
    <p class="muted"><?= te('likespa.settings.discount_types_hint') ?></p>
    <?php if ($procedureTypeOptions === []): ?>
      <p class="muted"><?= te('likespa.settings.promo_discounts_empty') ?></p>
    <?php else: ?>
      <div class="table-wrap likespa-promo-discounts">
        <table class="data">
          <thead>
            <tr>
              <th><?= te('likespa.settings.promo_discounts.col.type') ?></th>
              <th><?= te('likespa.settings.discount_types.col.pct') ?></th>
              <th><?= te('likespa.settings.promo_discounts.col.state') ?></th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($procedureTypeOptions as $tid => $tlabel):
              $val = $discountTypes[(int)$tid] ?? '';
              $onType = $val !== '' && (int)$val > 0;
              ?>
            <tr>
              <td><?= e($tlabel) ?> <span class="muted">#<?= (int)$tid ?></span></td>
              <td>
                <input type="number" name="discount_types[<?= (int)$tid ?>]" min="0" max="100" step="1"
                       value="<?= $onType ? e((string)(int)$val) : '' ?>"
                       placeholder="%" class="likespa-promo-discount-input">
              </td>
              <td class="<?= $onType ? 'likespa-promo-on' : 'muted' ?>">
                <?= $onType ? te('likespa.settings.promo_discounts.on') : te('likespa.settings.promo_discounts.off') ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </fieldset>

  <fieldset>
    <legend><?= te('likespa.settings.sec.promo') ?></legend>
    <p class="muted"><?= te('likespa.settings.promo_calendar_hint') ?></p>
    <label><?= te('likespa.settings.promo_price_col') ?>
      <input type="number" name="promo_price_col" min="1" value="<?= e($c('promo_price_col', '4')) ?>">
      <span class="muted"><?= te('likespa.settings.promo_price_col_hint') ?></span>
    </label>
    <label><?= te('likespa.settings.promo_script_ids') ?>
      <input type="text" name="promo_script_ids" value="<?= e($c('promo_script_ids', '4,20')) ?>" placeholder="4,20">
      <span class="muted"><?= te('likespa.settings.ids_hint') ?></span>
    </label>
    <label class="check"><input type="checkbox" name="promo_term_scan_conversion" value="1"<?= $on('promo_term_scan_conversion') ? ' checked' : '' ?>> <?= te('likespa.settings.promo_term_scan_conversion') ?></label>
    <label><?= te('likespa.settings.promo_term_scan_proc_window_hours') ?>
      <input type="number" name="promo_term_scan_proc_window_hours" min="1" max="24" value="<?= e($c('promo_term_scan_proc_window_hours', '4')) ?>">
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('likespa.settings.sec.dops') ?></legend>
    <label><?= te('likespa.settings.dops_procedure_type') ?>
      <input type="number" name="dops_procedure_type" min="0" value="<?= e($c('dops_procedure_type', '44')) ?>">
      <span class="muted"><?= te('likespa.settings.dops_procedure_type_hint') ?></span>
    </label>
    <label><?= te('likespa.settings.dops_position_ids') ?>
      <input type="text" name="dops_position_ids" value="<?= e($c('dops_position_ids', '1')) ?>" placeholder="1">
      <span class="muted"><?= te('likespa.settings.dops_position_ids_hint') ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('likespa.settings.sec.restores') ?></legend>
    <label><?= te('likespa.settings.restores_lookback_days') ?>
      <input type="number" name="restores_lookback_days" min="0" max="30" value="<?= e($c('restores_lookback_days', '4')) ?>">
      <span class="muted"><?= te('likespa.settings.restores_lookback_days_hint') ?></span>
    </label>
  </fieldset>

  <fieldset>
    <legend><?= te('likespa.settings.sec.employee_settle') ?></legend>
    <p class="muted"><?= te('likespa.settings.employee_settle_hint') ?></p>
  </fieldset>

  <fieldset>
    <legend><?= te('likespa.settings.sec.staff_debts') ?></legend>
    <p class="muted"><?= te('likespa.settings.staff_debts_hint') ?></p>
    <label><?= te('likespa.settings.staff_debts_news_id') ?>
      <input type="number" name="staff_debts_news_id" min="0" step="1" value="<?= e($c('staff_debts_news_id', '0')) ?>">
      <span class="muted"><?= te('likespa.settings.staff_debts_news_id_hint') ?></span>
    </label>
    <label><?= te('likespa.settings.staff_debts_comment_user_id') ?>
      <input type="number" name="staff_debts_comment_user_id" min="0" step="1" value="<?= e($c('staff_debts_comment_user_id', '0')) ?>">
      <span class="muted"><?= te('likespa.settings.staff_debts_comment_user_id_hint') ?></span>
    </label>
    <label><?= te('likespa.settings.staff_debts_daily_at') ?>
      <input type="text" name="staff_debts_daily_at" pattern="\d{1,2}:\d{2}" placeholder="08:00" value="<?= e($c('staff_debts_daily_at', '08:00')) ?>">
      <span class="muted"><?= te('likespa.settings.staff_debts_daily_at_hint') ?></span>
    </label>
    <label class="check"><input type="checkbox" name="staff_debts_bot_warn_enabled" value="1"<?= $on('staff_debts_bot_warn_enabled') ? ' checked' : '' ?>> <?= te('likespa.settings.staff_debts_bot_warn_enabled') ?></label>
    <p class="muted"><?= te('likespa.settings.staff_debts_bot_warn_hint') ?></p>
    <label><?= te('likespa.settings.staff_debts_bot_warn_text') ?>
      <textarea name="staff_debts_bot_warn_text" rows="4" cols="60"><?= e($c('staff_debts_bot_warn_text', '')) ?></textarea>
      <span class="muted"><?= te('likespa.settings.staff_debts_bot_warn_text_hint') ?></span>
    </label>
    <p class="muted"><?= te('likespa.settings.staff_debts_exclude_hint') ?></p>
    <?php
    /** @var list<array{user_id:int,uid:string,updated_at:int,name:string}> $staffDebtsBraceletUsers */
    /** @var array<int,true> $staffDebtsExcludeIds */
    $braceletUsers = is_array($staffDebtsBraceletUsers ?? null) ? $staffDebtsBraceletUsers : [];
    $excludeIds = is_array($staffDebtsExcludeIds ?? null) ? $staffDebtsExcludeIds : [];
    ?>
    <?php if ($braceletUsers === []): ?>
      <p class="muted"><?= te('likespa.settings.staff_debts_exclude_empty') ?></p>
    <?php else: ?>
      <div class="check-grid check-grid-tall likespa-staff-debts-exclude">
        <?php foreach ($braceletUsers as $bu): ?>
          <?php
            $uidUser = (int)($bu['user_id'] ?? 0);
            if ($uidUser < 1) {
                continue;
            }
            $uname = trim((string)($bu['name'] ?? ''));
            if ($uname === '') {
                $uname = '#' . $uidUser;
            }
          ?>
          <label class="check">
            <input type="checkbox" name="staff_debts_exclude_user_ids[]" value="<?= $uidUser ?>"<?= !empty($excludeIds[$uidUser]) ? ' checked' : '' ?>>
            <?= e($uname) ?> <span class="muted">#<?= $uidUser ?></span>
          </label>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php if ($on('staff_debts_enabled')): ?>
      <p><a href="/likespa/staff-debts"><?= te('likespa.settings.staff_debts_run_link') ?></a></p>
    <?php endif; ?>
  </fieldset>

  <div class="page-actions">
    <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
  </div>
</form>

<form method="post" class="actions likespa-legacy-api-key-gen" style="margin-top:.75rem"
      onsubmit="return <?= $legacyApiKeySet ? 'confirm(' . tj('likespa.settings.legacy_api_key.confirm_regen') . ')' : 'true' ?>;">
  <input type="hidden" name="action" value="legacy_api_key_generate">
  <button class="btn-secondary" type="submit">
    <?= te($legacyApiKeySet ? 'likespa.settings.legacy_api_key.btn_regen' : 'likespa.settings.legacy_api_key.btn_generate') ?>
  </button>
</form>

<script>
(function () {
  var copied = <?= json_encode(t('likespa.settings.legacy_api_key.copied'), JSON_UNESCAPED_UNICODE) ?>;
  var promptLabel = <?= json_encode(t('likespa.settings.legacy_api_key.copy_prompt'), JSON_UNESCAPED_UNICODE) ?>;
  document.querySelectorAll('[data-copy-text]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var text = btn.getAttribute('data-copy-text') || '';
      if (!text) return;
      var label = btn.textContent;
      function done() {
        btn.textContent = copied;
        setTimeout(function () { btn.textContent = label; }, 1600);
      }
      function fallback() {
        window.prompt(promptLabel, text);
      }
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done).catch(fallback);
      } else {
        fallback();
      }
    });
  });
})();
</script>
