<?php
declare(strict_types=1);

/**
 * Copyright (C) 2026 Ilya Kleshnin
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

$statuses = ['', 'running', 'done', 'unconfirmed', 'failed', 'canceled'];
$pages = max(1, (int)ceil($total / 50));
?>
<section class="page-head">
  <p class="lede"><?= te('cascades.cas.log_lead') ?></p>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<section class="cascades-card">
  <div class="cascades-card-head">
    <form method="get" action="/cascades" class="filters">
      <input type="hidden" name="view" value="log">
      <select name="status" onchange="this.form.submit()">
        <?php foreach ($statuses as $s): ?>
          <option value="<?= e($s) ?>"<?= $status === $s ? ' selected' : '' ?>><?= te('cascades.run.' . ($s !== '' ? $s : 'all')) ?></option>
        <?php endforeach; ?>
      </select>
    </form>
    <a class="btn-secondary" href="/cascades"><?= te('cascades.cas.list') ?></a>
  </div>
  <div class="table-wrap">
    <table class="data cascades-runs">
      <thead><tr><th><?= te('cascades.col.time') ?></th><th><?= te('cascades.cas.name') ?></th><th><?= te('cascades.dialogs.client') ?></th><th><?= te('cascades.col.result') ?></th><th><?= te('cascades.cas.steps') ?></th></tr></thead>
      <tbody>
      <?php foreach ($runs as $r): $rid = (int)$r['id']; ?>
        <tr>
          <td><?= e(date('d.m.Y H:i', (int)$r['created_at'])) ?>
            <?php if ((int)$r['author_user_id'] > 0): ?><div class="muted"><?= e((string)($staffNames[(int)$r['author_user_id']] ?? '#' . (int)$r['author_user_id'])) ?></div><?php endif; ?>
          </td>
          <td><?= e((string)$r['cascade_name']) ?></td>
          <td>
            <?php if ((int)$r['client_id'] > 0): ?><a href="/clients/<?= (int)$r['client_id'] ?>"><?= e((string)($r['client_name'] ?: '#' . (int)$r['client_id'])) ?></a><br><?php endif; ?>
            <?php if ((string)$r['phone'] !== ''): ?><span class="muted">+<?= e((string)$r['phone']) ?></span><?php endif; ?>
            <?php if ((int)$r['contact_id'] > 0): ?><div><a href="/wahelp/dialogs/<?= (int)$r['contact_id'] ?>"><?= te('cascades.cas.open_dialog') ?></a></div><?php endif; ?>
          </td>
          <td>
            <span class="cascades-pill cascades-run-<?= e((string)$r['status']) ?>"><?= te('cascades.run.' . (string)$r['status']) ?></span>
            <?php if ((string)$r['result'] !== ''): ?><div class="muted"><?= e((string)$r['result']) ?></div><?php endif; ?>
            <?php if ((int)$r['sms_id'] > 0): $smsState = CascadeRunner::smsState((int)$r['sms_id']); if ($smsState !== ''): ?>
              <div class="muted">SMS: <?= te('cascades.sms_state.' . $smsState) ?></div>
            <?php endif; endif; ?>
            <?php if ((string)$r['status'] === 'running'): ?>
              <form method="post" action="/cascades" class="cascades-inline" onsubmit="return confirm(<?= tj('cascades.cas.cancel_confirm') ?>);">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="cancel">
                <input type="hidden" name="run" value="<?= $rid ?>">
                <button class="btn-secondary" type="submit"><?= te('cascades.cas.cancel') ?></button>
              </form>
            <?php endif; ?>
          </td>
          <td>
            <ol class="cascades-chain">
              <?php foreach ($logs[$rid] ?? [] as $l): ?>
                <li>
                  <span class="muted"><?= e(date('H:i', (int)$l['created_at'])) ?></span>
                  <?= e((string)$l['channel']) ?>
                  — <span class="cascades-log-<?= e((string)$l['action']) ?>"><?= te('cascades.log.' . (string)$l['action']) ?></span>
                  <?php if ((string)$l['note'] !== ''): ?><span class="muted">(<?= e((string)$l['note']) ?>)</span><?php endif; ?>
                </li>
              <?php endforeach; ?>
            </ol>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$runs): ?><tr><td colspan="5" class="muted"><?= te('cascades.cas.log_empty') ?></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php if ($pages > 1): ?>
    <nav class="cascades-pager">
      <?php for ($p = 1; $p <= min($pages, 30); $p++): ?>
        <a href="/cascades?view=log&amp;status=<?= e($status) ?>&amp;page=<?= $p ?>"<?= $p === $page ? ' class="is-active"' : '' ?>><?= $p ?></a>
      <?php endfor; ?>
    </nav>
  <?php endif; ?>
</section>
