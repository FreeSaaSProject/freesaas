<?php
declare(strict_types=1);
/** @var array<string,mixed> $row */
/** @var list<array<string,mixed>> $stages */
/** @var list<array<string,mixed>> $contacts */
/** @var list<array<string,mixed>> $companyCandidates */
/** @var list<array<string,mixed>> $timeline */
$dealId = (int)$row['id'];
$currentStage = (int)$row['stage_id'];
$passed = true;
?>
<section class="page-head">
  <div class="page-head-row">
    <div>
      <h1><?= e((string)$row['title']) ?></h1>
      <?php if ((int)$row['company_id'] > 0): ?>
        <div class="muted"><a href="/crm/companies/<?= (int)$row['company_id'] ?>"><?= e((string)($row['company_name'] ?? '')) ?></a></div>
      <?php endif; ?>
    </div>
    <?php if ($canEdit || !empty($channelActions)): ?>
    <div class="page-actions">
      <?php if (!empty($deskChannelStrip) && !empty($channelActions)): ?>
        <?php foreach ($channelActions as $act): ?>
          <a class="btn-sm crm-channel-<?= e((string)($act['kind'] ?? 'link')) ?>" href="<?= e((string)($act['href'] ?? '#')) ?>"<?= !empty($act['external']) ? ' target="_blank" rel="noopener"' : '' ?>><?= e((string)($act['label'] ?? '')) ?></a>
        <?php endforeach; ?>
      <?php endif; ?>
      <?php if ($canEdit): ?>
      <a class="btn-secondary" href="/crm/deals/<?= $dealId ?>/edit"><?= te('core.common.edit') ?></a>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
</section>
<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<?php if ($stages): ?>
<form method="post" class="crm-stagebar" aria-label="<?= te('crm.col.stage') ?>">
  <input type="hidden" name="action" value="move_stage">
  <?php foreach ($stages as $s):
      $sid = (int)$s['id'];
      $isCurrent = $sid === $currentStage;
      $cls = 'crm-stagebar-step crm-sem-' . strtolower((string)$s['semantic']);
      if ($isCurrent) {
          $cls .= ' is-current';
          $passed = false;
      } elseif ($passed) {
          $cls .= ' is-passed';
      }
  ?>
    <button type="submit" name="stage_id" value="<?= $sid ?>" class="<?= e($cls) ?>"
      <?= (!$canEdit || $isCurrent) ? 'disabled' : '' ?>
      title="<?= e((string)$s['name']) ?>"><?= e((string)$s['name']) ?></button>
  <?php endforeach; ?>
</form>
<?php endif; ?>

<div class="crm-card-grid">
  <aside class="crm-card-side">
    <section class="crm-panel">
      <h2><?= te('crm.card.about') ?></h2>
      <dl class="crm-dl">
        <dt><?= te('crm.col.amount') ?></dt>
        <dd class="crm-num"><?= e(CrmUi::money((float)$row['amount'], (string)$row['currency'])) ?></dd>
        <dt><?= te('crm.col.pipeline') ?></dt>
        <dd><?= e((string)($row['pipeline_name'] ?? '')) ?></dd>
        <dt><?= te('crm.col.responsible') ?></dt>
        <dd><?= $row['responsible_name'] !== '' ? e((string)$row['responsible_name']) : '<span class="muted">—</span>' ?></dd>
        <dt><?= te('crm.col.source') ?></dt>
        <dd><?= (string)$row['source'] !== '' ? e((string)$row['source']) : '<span class="muted">—</span>' ?></dd>
        <?php foreach ($cfDefs as $f):
            $v = (string)($cfValues[(int)$f['id']] ?? '');
            if ($v === '') {
                continue;
            }
        ?>
          <dt><?= e((string)$f['name']) ?></dt>
          <dd><?= e_nl(CrmCustomFieldsRepository::displayValue($f, $v)) ?></dd>
        <?php endforeach; ?>
        <dt><?= te('crm.col.created') ?></dt>
        <dd class="muted"><?= e(I18n::formatDate((int)$row['created_at'], 'datetime')) ?></dd>
        <?php if ((int)$row['closed_at'] > 0): ?>
          <dt><?= te('crm.col.closed') ?></dt>
          <dd class="muted"><?= e(I18n::formatDate((int)$row['closed_at'], 'datetime')) ?></dd>
        <?php endif; ?>
      </dl>
      <?php if (trim((string)($row['notes'] ?? '')) !== ''): ?>
        <div class="crm-description"><?= e_nl((string)$row['notes']) ?></div>
      <?php endif; ?>
    </section>

    <section class="crm-panel">
      <h2><?= te('crm.card.contacts') ?></h2>
      <ul class="crm-contacts">
      <?php foreach ($contacts as $c): $cid = (int)$c['client_id']; ?>
        <li>
          <div>
            <a href="/clients/<?= $cid ?>"><?= e((string)($c['name'] ?? ('#' . $cid))) ?></a>
            <?php if (!empty($c['is_primary'])): ?><span class="pill" title="<?= te('crm.contact.primary') ?>">★</span><?php endif; ?>
            <?php if ((string)($c['role'] ?? '') !== ''): ?><span class="muted"><?= e((string)$c['role']) ?></span><?php endif; ?>
          </div>
          <?php require __DIR__ . '/_contact_meta.php'; ?>
          <?php if ($canEdit): ?>
          <div class="crm-inline-actions">
            <?php if (empty($c['is_primary'])): ?>
            <form method="post"><input type="hidden" name="action" value="set_primary_contact">
              <input type="hidden" name="client_id" value="<?= $cid ?>">
              <button class="btn-sm" type="submit"><?= te('crm.contact.make_primary') ?></button></form>
            <?php endif; ?>
            <form method="post"><input type="hidden" name="action" value="remove_contact">
              <input type="hidden" name="client_id" value="<?= $cid ?>">
              <button class="btn-sm" type="submit"><?= te('crm.contact.remove') ?></button></form>
          </div>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
      <?php if (!$contacts): ?><li class="muted"><?= te('crm.profile.none') ?></li><?php endif; ?>
      </ul>
      <?php if ($canEdit): ?>
        <?php if ($companyCandidates): ?>
        <form method="post" class="crm-inline-form">
          <input type="hidden" name="action" value="add_contact">
          <select name="client_id" aria-label="<?= te('crm.contact.from_company') ?>">
            <?php foreach ($companyCandidates as $cc): ?>
              <option value="<?= (int)$cc['client_id'] ?>"><?= e((string)($cc['name'] ?? ('#' . $cc['client_id']))) ?><?= (string)($cc['role'] ?? '') !== '' ? ' — ' . e((string)$cc['role']) : '' ?></option>
            <?php endforeach; ?>
          </select>
          <button class="btn-sm" type="submit"><?= te('crm.contact.add') ?></button>
        </form>
        <?php endif; ?>
        <details class="crm-add-contact">
          <summary><?= te('crm.contact.add_by_phone') ?></summary>
          <form method="post" class="form-grid">
            <input type="hidden" name="action" value="add_contact">
            <?php require __DIR__ . '/_contact_fields.php'; ?>
            <?php if ((int)$row['company_id'] > 0): ?>
            <label><?= te('crm.contact.role') ?><input name="role" maxlength="64" placeholder="<?= te('crm.contact.role_hint') ?>"></label>
            <label class="check"><input type="checkbox" name="link_company" value="1" checked> <?= te('crm.contact.link_company') ?></label>
            <?php endif; ?>
            <button class="btn-primary" type="submit"><?= te('crm.contact.add') ?></button>
          </form>
        </details>
      <?php endif; ?>
    </section>
    <?php if (!empty($dealProductsOn)):
        $dpTotal = 0.0;
        foreach ($dealProducts as $dp) {
            $dpTotal += (float)$dp['amount'];
        }
        $catalogOn = !empty($productsCatalogOn);
        $productsFilled = $dealProducts !== [];
        $prodTag = $productsFilled ? 'section' : 'details';
    ?>
    <<?= $prodTag ?> class="crm-panel crm-deal-products<?= $productsFilled ? '' : ' crm-panel-fold' ?>" data-crm-deal-products<?= $productsFilled ? '' : '' ?>>
      <?php if ($productsFilled): ?>
      <h2><?= te('crm.products.title') ?></h2>
      <?php else: ?>
      <summary class="crm-panel-fold-sum"><span class="crm-panel-fold-title"><?= te('crm.products.title') ?></span><span class="muted"><?= te('crm.panel.folded_empty') ?></span></summary>
      <?php endif; ?>
      <?php if ($dealProducts): ?>
      <div class="crm-selected-items">
        <?php foreach ($dealProducts as $dp):
            $lineId = (int)$dp['id'];
            $qtyStr = rtrim(rtrim(number_format((float)$dp['qty'], 3, '.', ''), '0'), '.');
        ?>
          <div class="crm-selected-row">
            <span class="crm-selected-name">
              <?= e((string)$dp['title']) ?>
              <?php if ((string)$dp['sku'] !== ''): ?><span class="muted">· <?= e((string)$dp['sku']) ?></span><?php endif; ?>
            </span>
            <?php if ($canEdit): ?>
            <form method="post" class="crm-selected-edit">
              <input type="hidden" name="action" value="update_product">
              <input type="hidden" name="line_id" value="<?= $lineId ?>">
              <label class="crm-selected-qty"><?= te('crm.products.col.qty') ?>
                <input name="qty" type="number" step="0.001" min="0.001" value="<?= e($qtyStr) ?>">
              </label>
              <label class="crm-selected-price"><?= te('crm.products.col.price') ?>
                <input name="price" type="number" step="0.01" min="0" value="<?= e(number_format((float)$dp['price'], 2, '.', '')) ?>">
              </label>
              <span class="crm-num crm-selected-amount"><?= e(CrmUi::money((float)$dp['amount'], (string)$row['currency'])) ?></span>
              <button class="btn-sm" type="submit"><?= te('core.common.save') ?></button>
            </form>
            <form method="post" class="crm-selected-remove-form">
              <input type="hidden" name="action" value="remove_product">
              <input type="hidden" name="line_id" value="<?= $lineId ?>">
              <button class="btn-sm crm-selected-remove" type="submit" title="<?= te('core.common.delete') ?>">×</button>
            </form>
            <?php else: ?>
            <span class="muted"><?= e($qtyStr) ?> × <?= e(CrmUi::money((float)$dp['price'], (string)$row['currency'])) ?></span>
            <span class="crm-num"><?= e(CrmUi::money((float)$dp['amount'], (string)$row['currency'])) ?></span>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
      <p class="crm-products-total"><strong><?= te('crm.products.total') ?>:</strong>
        <span class="crm-num"><?= e(CrmUi::money($dpTotal, (string)$row['currency'])) ?></span></p>
      <?php else: ?>
        <p class="muted"><?= te('crm.products.empty') ?></p>
      <?php endif; ?>
      <?php if ($canEdit): ?>
        <?php if ($catalogOn): ?>
        <label class="crm-product-search-label"><?= te('crm.products.search') ?>
          <input type="search" id="crm-product-q" autocomplete="off"
                 placeholder="<?= te('crm.products.search_ph') ?>"
                 data-crm-product-search>
        </label>
        <div id="crm-product-suggest" class="crm-suggest" hidden></div>
        <form method="post" id="crm-product-add-catalog" class="crm-product-add-hidden" hidden>
          <input type="hidden" name="action" value="add_product">
          <input type="hidden" name="product_id" id="crm-product-add-id" value="0">
          <input type="hidden" name="qty" value="1">
        </form>
        <?php endif; ?>
        <details class="crm-add-contact"<?= ($dealProducts || $catalogOn) ? '' : ' open' ?>>
          <summary><?= $catalogOn ? te('crm.products.add_manual') : te('crm.products.add') ?></summary>
          <form method="post" class="form-grid">
            <input type="hidden" name="action" value="add_product">
            <label class="crm-span-2"><?= te('crm.products.col.title') ?>
              <input name="title" maxlength="255" placeholder="<?= te('crm.products.title_hint') ?>"<?= $catalogOn ? '' : ' required' ?>>
            </label>
            <label><?= te('crm.products.col.sku') ?>
              <input name="sku" maxlength="64">
            </label>
            <label><?= te('crm.products.col.qty') ?>
              <input name="qty" type="number" step="0.001" min="0.001" value="1">
            </label>
            <label><?= te('crm.products.col.price') ?>
              <input name="price" type="number" step="0.01" min="0">
            </label>
            <button class="btn-primary" type="submit"><?= te('crm.products.add_submit') ?></button>
          </form>
        </details>
      <?php endif; ?>
    </<?= $prodTag ?>>
    <?php endif; ?>
    <?php if (!empty($deskActivities)):
        $actsFilled = $activities !== [];
        $actTag = $actsFilled ? 'section' : 'details';
    ?>
    <<?= $actTag ?> class="crm-panel<?= $actsFilled ? '' : ' crm-panel-fold' ?>">
      <?php if ($actsFilled): ?>
      <h2><?= te('crm.activity.title') ?></h2>
      <?php else: ?>
      <summary class="crm-panel-fold-sum"><span class="crm-panel-fold-title"><?= te('crm.activity.title') ?></span><span class="muted"><?= te('crm.panel.folded_empty') ?></span></summary>
      <?php endif; ?>
      <ul class="crm-tickets">
      <?php
        $todayStart = (int)mktime(0, 0, 0);
        foreach ($activities as $act):
          $due = (int)$act['due_at'];
          $done = (int)$act['done_at'] > 0;
          $overdue = !$done && $due > 0 && $due < $todayStart;
      ?>
        <li class="<?= $done ? 'is-done' : '' ?>">
          <div class="crm-ticket-head">
            <strong><?= e((string)$act['title']) ?></strong>
            <span class="crm-stage-pill"><?= te('crm.activity.kind.' . (string)$act['kind']) ?></span>
            <?php if ($overdue): ?><span class="crm-act-badge is-overdue"><?= te('crm.desk.overdue') ?></span><?php endif; ?>
          </div>
          <div class="muted crm-ticket-meta">
            <?php if ($due > 0): ?><span><?= e(I18n::formatDate($due, 'datetime')) ?></span><?php endif; ?>
          </div>
          <?php if ($canEdit && !$done): ?>
          <div class="crm-inline-actions">
            <form method="post"><input type="hidden" name="action" value="complete_activity">
              <input type="hidden" name="activity_id" value="<?= (int)$act['id'] ?>">
              <button class="btn-sm" type="submit"><?= te('crm.activity.complete') ?></button></form>
            <form method="post"><input type="hidden" name="action" value="delete_activity">
              <input type="hidden" name="activity_id" value="<?= (int)$act['id'] ?>">
              <button class="btn-sm" type="submit"><?= te('core.common.delete') ?></button></form>
          </div>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
      <?php if (!$activities): ?><li class="muted"><?= te('crm.activity.empty') ?></li><?php endif; ?>
      </ul>
      <?php if ($canEdit): ?>
      <details class="crm-add-contact"<?= $activitiesOpen ? '' : ' open' ?>>
        <summary><?= te('crm.activity.new') ?></summary>
        <form method="post" class="form-grid">
          <input type="hidden" name="action" value="add_activity">
          <label><?= te('crm.activity.kind_label') ?>
            <select name="kind">
              <?php foreach (CrmActivitiesRepository::KINDS as $k): ?>
                <option value="<?= e($k) ?>"><?= te('crm.activity.kind.' . $k) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label><?= te('crm.activity.due') ?>
            <input type="datetime-local" name="due_at" required value="<?= e(date('Y-m-d\TH:i')) ?>">
          </label>
          <label class="crm-span-2"><?= te('crm.activity.title_field') ?>
            <input name="title" placeholder="<?= te('crm.activity.title_hint') ?>">
          </label>
          <label><?= te('crm.col.responsible') ?>
            <select name="responsible_user_id">
              <?php foreach ($staff as $uid => $uname): ?>
                <option value="<?= (int)$uid ?>"<?= (int)$row['responsible_user_id'] === (int)$uid ? ' selected' : '' ?>><?= e((string)$uname) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <button class="btn-primary" type="submit"><?= te('crm.activity.create') ?></button>
        </form>
      </details>
      <?php endif; ?>
    </<?= $actTag ?>>
    <?php endif; ?>
  </aside>

  <main class="crm-card-main">
    <?php if (!empty($convertOptions)): ?>
    <section class="crm-panel crm-convert">
      <h2><?= te('crm.convert.title') ?></h2>
      <form method="post" class="crm-inline-form">
        <input type="hidden" name="action" value="convert_lead">
        <select name="stage_id" aria-label="<?= te('crm.convert.target') ?>">
          <?php foreach ($convertOptions as $csid => $clabel): ?>
            <option value="<?= (int)$csid ?>"><?= e($clabel) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="btn-primary" type="submit"><?= te('crm.convert.button') ?></button>
      </form>
      <p class="muted"><?= te('crm.convert.hint') ?></p>
    </section>
    <?php endif; ?>
    <?php /* Soft sections: docs, projects, … — after money/actions, before tickets. */ ?>
    <?= (string)($extraHtml ?? '') ?>
    <?php if ($ticketsAvailable):
        $ticketsFilled = $tickets !== [];
        $ticketsTag = $ticketsFilled ? 'section' : 'details';
    ?>
    <<?= $ticketsTag ?> class="crm-panel<?= $ticketsFilled ? '' : ' crm-panel-fold' ?>">
      <?php if ($ticketsFilled): ?>
      <h2><?= te('crm.tickets.title') ?></h2>
      <?php else: ?>
      <summary class="crm-panel-fold-sum"><span class="crm-panel-fold-title"><?= te('crm.tickets.title') ?></span><span class="muted"><?= te('crm.panel.folded_empty') ?></span></summary>
      <?php endif; ?>
      <ul class="crm-tickets">
      <?php foreach ($tickets as $tk): ?>
        <li class="<?= !empty($tk['done']) ? 'is-done' : '' ?>">
          <div class="crm-ticket-head">
            <a href="<?= e((string)$tk['url']) ?>"><?= e((string)$tk['name']) ?></a>
            <?php $sc = (string)$tk['status_color']; ?>
            <span class="crm-stage-pill"<?= preg_match('/^#[0-9a-f]{3,8}$/i', $sc) ? ' style="border-color:' . e($sc) . '"' : '' ?>><?= e((string)$tk['status_name']) ?></span>
          </div>
          <div class="muted crm-ticket-meta">
            <?php if ((int)$tk['deadline'] > 0): ?>
              <span class="<?= !empty($tk['overdue']) ? 'crm-overdue' : '' ?>"><?= te('crm.tickets.deadline') ?>: <?= e(I18n::formatDate((int)$tk['deadline'])) ?></span>
            <?php endif; ?>
            <?php if ($tk['users_resp_names']): ?><span>· <?= e(implode(', ', $tk['users_resp_names'])) ?></span><?php endif; ?>
            <?php if ((int)$tk['comment_count'] > 0): ?><span>· <?= te('crm.tickets.comments', ['n' => (string)(int)$tk['comment_count']]) ?></span><?php endif; ?>
          </div>
          <?php if ($canEdit): ?>
          <form method="post" class="crm-inline-actions">
            <input type="hidden" name="action" value="unlink_ticket">
            <input type="hidden" name="ticket_id" value="<?= (int)$tk['id'] ?>">
            <button class="btn-sm" type="submit"><?= te('crm.tickets.unlink') ?></button>
          </form>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
      <?php if (!$tickets): ?><li class="muted"><?= te('crm.tickets.empty') ?></li><?php endif; ?>
      </ul>
      <?php if ($canEdit): ?>
      <details class="crm-add-contact"<?= $ticketsFilled ? '' : ' open' ?>>
        <summary><?= te('crm.tickets.new') ?></summary>
        <form method="post" class="form-grid">
          <input type="hidden" name="action" value="add_ticket">
          <label class="crm-span-2"><?= te('crm.tickets.name') ?>
            <input name="name" required placeholder="<?= te('crm.tickets.name_hint') ?>">
          </label>
          <label><?= te('crm.tickets.deadline') ?>
            <input name="deadline" type="date" required value="<?= e(date('Y-m-d')) ?>">
          </label>
          <label><?= te('crm.tickets.resp') ?>
            <select name="users_resp[]" multiple size="3">
              <?php foreach ($staff as $uid => $uname): ?>
                <option value="<?= (int)$uid ?>"<?= (int)$row['responsible_user_id'] === (int)$uid ? ' selected' : '' ?>><?= e((string)$uname) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label class="crm-span-2"><?= te('crm.tickets.body') ?>
            <textarea name="body" rows="3"></textarea>
          </label>
          <button class="btn-primary" type="submit"><?= te('crm.tickets.create') ?></button>
        </form>
        <form method="post" class="crm-inline-form">
          <input type="hidden" name="action" value="link_ticket">
          <input name="ticket_id" inputmode="numeric" required placeholder="<?= te('crm.tickets.link_hint') ?>" aria-label="<?= te('crm.tickets.link_hint') ?>">
          <button class="btn-sm" type="submit"><?= te('crm.tickets.link') ?></button>
        </form>
      </details>
      <?php endif; ?>
    </<?= $ticketsTag ?>>
    <?php endif; ?>
    <?php if ($pollsAvailable):
        $pollsFilled = $polls !== [];
        $pollTag = $pollsFilled ? 'section' : 'details';
    ?>
    <<?= $pollTag ?> class="crm-panel<?= $pollsFilled ? '' : ' crm-panel-fold' ?>">
      <?php if ($pollsFilled): ?>
      <h2><?= te('crm.polls.title') ?></h2>
      <?php else: ?>
      <summary class="crm-panel-fold-sum"><span class="crm-panel-fold-title"><?= te('crm.polls.title') ?></span><span class="muted"><?= te('crm.panel.folded_empty') ?></span></summary>
      <?php endif; ?>
      <ul class="crm-tickets">
      <?php foreach ($polls as $pl): $st = (string)$pl['state']; ?>
        <li class="<?= $st === 'completed' ? 'is-complete' : '' ?>">
          <div class="crm-ticket-head">
            <strong><?= e((string)$pl['poll_name']) ?></strong>
            <span class="crm-stage-pill crm-poll-<?= e($st) ?>"><?= $st === 'completed' ? te('crm.polls.state_completed')
                : ($st === 'started' ? te('crm.polls.state_started')
                : ($st === 'expired' ? te('crm.polls.state_expired') : te('crm.polls.state_open'))) ?></span>
          </div>
          <div class="muted crm-ticket-meta">
            <span><?= e((string)$pl['client_name']) ?></span>
            <?php if ((int)$pl['completed_at'] > 0): ?>
              <span>· <?= te('crm.polls.completed_at') ?> <?= e(I18n::formatDate(max((int)$pl['completed_at'], (int)$pl['recompleted_at']), 'datetime')) ?></span>
            <?php elseif ((int)$pl['expire_at'] > 0): ?>
              <span>· <?= te('crm.polls.until') ?> <?= e(I18n::formatDate((int)$pl['expire_at'])) ?></span>
            <?php endif; ?>
          </div>
          <?php if ((string)$pl['url'] !== '' && $st !== 'expired'): ?>
            <input class="crm-copy-url" readonly value="<?= e((string)$pl['url']) ?>" aria-label="<?= te('crm.polls.link') ?>" onclick="this.select()">
          <?php endif; ?>
          <?php if ($pl['answers']): ?>
          <details>
            <summary><?= te('crm.polls.answers', ['n' => (string)count($pl['answers'])]) ?></summary>
            <dl class="crm-dl crm-answers">
              <?php foreach ($pl['answers'] as $ans): ?>
                <dt><?= e((string)$ans['question']) ?></dt>
                <dd><?= e((string)$ans['answer']) ?><?php if ((string)$ans['text'] !== ''): ?><?= (string)$ans['answer'] !== '' ? '<br>' : '' ?><?= e_nl((string)$ans['text']) ?><?php endif; ?></dd>
              <?php endforeach; ?>
            </dl>
          </details>
          <?php endif; ?>
          <?php if ($canEdit): ?>
          <div class="crm-inline-actions">
            <form method="post"><input type="hidden" name="action" value="refill_poll">
              <input type="hidden" name="invite_id" value="<?= (int)$pl['id'] ?>">
              <button class="btn-sm" type="submit"><?= te('crm.polls.refill') ?></button></form>
            <form method="post"><input type="hidden" name="action" value="unlink_poll">
              <input type="hidden" name="invite_id" value="<?= (int)$pl['id'] ?>">
              <button class="btn-sm" type="submit"><?= te('crm.polls.unlink') ?></button></form>
          </div>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
      <?php if (!$polls): ?><li class="muted"><?= te('crm.polls.empty') ?></li><?php endif; ?>
      </ul>
      <?php if ($canEdit): ?>
        <?php if (!$pollOptions): ?>
          <p class="muted"><?= te('crm.polls.no_polls') ?> <a href="/polls/new"><?= te('crm.polls.create_poll') ?></a></p>
        <?php elseif (!$contacts): ?>
          <p class="muted"><?= te('crm.polls.need_contact') ?></p>
        <?php else: ?>
        <details class="crm-add-contact"<?= $polls ? '' : ' open' ?>>
          <summary><?= te('crm.polls.send') ?></summary>
          <form method="post" class="form-grid">
            <input type="hidden" name="action" value="send_poll">
            <label><?= te('crm.polls.poll') ?>
              <select name="poll_id" required>
                <?php foreach ($pollOptions as $pid => $pname): ?>
                  <option value="<?= (int)$pid ?>"><?= e((string)$pname) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label><?= te('crm.polls.respondent') ?>
              <select name="client_id">
                <?php foreach ($contacts as $c): ?>
                  <option value="<?= (int)$c['client_id'] ?>"<?= !empty($c['is_primary']) ? ' selected' : '' ?>><?= e((string)($c['name'] ?? ('#' . $c['client_id']))) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label class="crm-span-2"><?= te('crm.polls.intro') ?>
              <textarea name="text" rows="3" placeholder="<?= te('crm.polls.intro_hint') ?>"></textarea>
            </label>
            <label><?= te('crm.polls.expire_days') ?>
              <input name="expire_days" type="number" min="1" max="365" value="14">
            </label>
            <button class="btn-primary" type="submit"><?= te('crm.polls.send_submit') ?></button>
          </form>
        </details>
        <?php endif; ?>
      <?php endif; ?>
    </<?= $pollTag ?>>
    <?php endif; ?>
    <?php if ($canEdit): ?>
    <section class="crm-panel">
      <form method="post" class="crm-note-form">
        <input type="hidden" name="action" value="add_note">
        <textarea name="body" rows="3" required placeholder="<?= te('crm.notes.placeholder') ?>"></textarea>
        <button class="btn-primary" type="submit"><?= te('crm.notes.add') ?></button>
      </form>
    </section>
    <?php endif; ?>
    <section class="crm-panel">
      <h2><?= te('crm.timeline.title') ?></h2>
      <ol class="crm-timeline">
      <?php foreach ($timeline as $it): $type = (string)($it['type'] ?? ''); ?>
        <li class="crm-tl-item crm-tl-<?= e($type) ?>">
          <div class="crm-tl-head">
            <span class="crm-tl-kind"><?= $type === 'note' ? te('crm.timeline.kind_note')
                : ($type === 'stage' ? te('crm.timeline.kind_stage')
                : ($type === 'ticket' ? te('crm.timeline.kind_ticket')
                : ($type === 'poll' ? te('crm.timeline.kind_poll') : e((string)($it['kind_label'] ?? ''))))) ?></span>
            <span class="muted"><?= e(I18n::formatDate((int)($it['at'] ?? 0), 'datetime')) ?></span>
            <?php if ((string)($it['author_name'] ?? '') !== ''): ?><span class="muted">· <?= e((string)$it['author_name']) ?></span><?php endif; ?>
          </div>
          <div class="crm-tl-body">
            <?php if ($type === 'note'): ?>
              <?= e_nl((string)$it['body']) ?>
            <?php elseif ($type === 'stage'): ?>
              <?= e((string)($it['from_name'] !== '' ? $it['from_name'] : '—')) ?> → <strong><?= e((string)($it['to_name'] ?? '—')) ?></strong>
            <?php elseif ($type === 'ticket' && isset($it['ticket'])): $tk = $it['ticket']; ?>
              <a href="<?= e((string)$tk['url']) ?>"><?= e((string)$tk['name']) ?></a>
              <span class="muted">· <?= e((string)$tk['status_name']) ?><?php if ((int)$tk['deadline'] > 0): ?> · <?= e(I18n::formatDate((int)$tk['deadline'])) ?><?php endif; ?></span>
            <?php elseif ($type === 'poll' && isset($it['poll'])): $pl = $it['poll']; ?>
              <?= e((string)$pl['poll_name']) ?> — <?= e((string)$pl['client_name']) ?>
              <span class="muted">· <?= (int)$pl['completed_at'] > 0 ? te('crm.polls.state_completed') : te('crm.polls.state_sent') ?></span>
            <?php elseif (isset($it['html'])): ?>
              <?= safe_html((string)$it['html']) ?>
            <?php else: ?>
              <?= e((string)($it['text'] ?? '')) ?>
            <?php endif; ?>
          </div>
        </li>
      <?php endforeach; ?>
      <?php if (!$timeline): ?><li class="muted"><?= te('crm.timeline.empty') ?></li><?php endif; ?>
      </ol>
    </section>
  </main>
</div>
