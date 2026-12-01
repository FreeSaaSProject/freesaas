<?php
declare(strict_types=1);
/** @var array<string,mixed> $item */
/** @var bool $canManage */
/** @var string $mode active|hidden|snoozed */
$item = is_array($item ?? null) ? $item : [];
$mode = (string)($mode ?? 'active');
$canManage = !empty($canManage);
$sev = (string)($item['severity'] ?? 'info');
$action = is_array($item['action'] ?? null) ? $item['action'] : null;
$itemId = (string)($item['id'] ?? '');
$isOk = $sev === 'ok';
?>
<li class="advisor-item advisor-sev-<?= e($sev) ?>" id="adv-<?= e(preg_replace('/[^A-Za-z0-9_-]/', '-', $itemId)) ?>">
  <div class="advisor-item-head">
    <span class="advisor-dot" aria-hidden="true"></span>
    <span class="advisor-sev-label"><?= te('advisor.sev.' . $sev) ?></span>
    <strong class="advisor-item-title"><?= e((string)$item['title']) ?></strong>
  </div>
  <?php if ((string)($item['detail'] ?? '') !== ''): ?>
    <p class="advisor-item-detail"><?= e((string)$item['detail']) ?></p>
  <?php endif; ?>

  <?php if (!$isOk && ((string)$item['why'] !== '' || (string)$item['risk'] !== '')): ?>
    <details class="advisor-why">
      <summary><?= te('advisor.why_risk') ?></summary>
      <?php if ((string)$item['why'] !== ''): ?>
        <p><strong><?= te('advisor.why') ?>:</strong> <?= e((string)$item['why']) ?></p>
      <?php endif; ?>
      <?php if ((string)$item['risk'] !== ''): ?>
        <p><strong><?= te('advisor.risk') ?>:</strong> <?= e((string)$item['risk']) ?></p>
      <?php endif; ?>
    </details>
  <?php endif; ?>

  <?php if ($mode === 'hidden'): ?>
    <?php $h = is_array($item['hidden'] ?? null) ? $item['hidden'] : []; ?>
    <p class="muted advisor-hidden-meta">
      <?= te('advisor.hidden_by', [
          'who' => (string)($h['by_name'] ?? '') !== '' ? (string)$h['by_name'] : '—',
          'when' => I18n::formatDate((int)($h['created_at'] ?? 0), 'datetime'),
      ]) ?>
      <?php if ((string)($h['note'] ?? '') !== ''): ?> · <?= e((string)$h['note']) ?><?php endif; ?>
    </p>
    <?php if ($canManage): ?>
      <form method="post" action="/advisor/state" class="advisor-inline">
        <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
        <input type="hidden" name="action" value="unhide">
        <input type="hidden" name="item_id" value="<?= e($itemId) ?>">
        <button type="submit" class="btn-secondary advisor-btn"><?= te('advisor.btn.unhide') ?></button>
      </form>
    <?php endif; ?>
  <?php elseif ($mode === 'snoozed'): ?>
    <p class="muted"><?= te('advisor.snoozed_until', ['when' => I18n::formatDate((int)($item['snoozed_until'] ?? 0), 'date')]) ?></p>
    <form method="post" action="/advisor/state" class="advisor-inline">
      <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
      <input type="hidden" name="action" value="unsnooze">
      <input type="hidden" name="item_id" value="<?= e($itemId) ?>">
      <button type="submit" class="btn-secondary advisor-btn"><?= te('advisor.btn.unsnooze') ?></button>
    </form>
  <?php elseif (!$isOk): ?>
    <div class="advisor-actions">
      <?php if ((string)$item['href'] !== ''): ?>
        <a class="btn-secondary advisor-btn" href="<?= e((string)$item['href']) ?>"><?= te('advisor.btn.open') ?></a>
      <?php endif; ?>
      <?php if ($action !== null): ?>
        <form method="post" action="<?= e((string)$action['path']) ?>" class="advisor-inline"
              <?php if ((string)$action['confirm'] !== ''): ?>data-advisor-confirm="<?= e((string)$action['confirm']) ?>"<?php endif; ?>>
          <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
          <?php foreach ($action['fields'] as $fk => $fv): ?>
            <input type="hidden" name="<?= e((string)$fk) ?>" value="<?= e((string)$fv) ?>">
          <?php endforeach; ?>
          <button type="submit" class="btn-primary advisor-btn"><?= e((string)$action['label']) ?></button>
        </form>
      <?php endif; ?>
      <form method="post" action="/advisor/state" class="advisor-inline">
        <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
        <input type="hidden" name="action" value="snooze">
        <input type="hidden" name="item_id" value="<?= e($itemId) ?>">
        <button type="submit" class="btn-secondary advisor-btn"><?= te('advisor.btn.snooze', ['days' => (string)AdvisorStateRepository::SNOOZE_DAYS]) ?></button>
      </form>
      <?php if ($canManage && !empty($item['hideable'])): ?>
        <details class="advisor-hide">
          <summary class="btn-secondary advisor-btn"><?= te('advisor.btn.hide') ?></summary>
          <form method="post" action="/advisor/state" class="advisor-hide-form">
            <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
            <input type="hidden" name="action" value="hide">
            <input type="hidden" name="item_id" value="<?= e($itemId) ?>">
            <p class="advisor-hide-risk"><strong><?= te('advisor.risk') ?>:</strong> <?= e((string)$item['risk']) ?></p>
            <label class="advisor-hide-note"><?= te('advisor.hide.note') ?>
              <input type="text" name="note" maxlength="255" autocomplete="off">
            </label>
            <label class="advisor-hide-sure">
              <input type="checkbox" name="confirm" value="1" required data-advisor-sure>
              <?= te('advisor.hide.sure') ?>
            </label>
            <button type="submit" class="btn-primary advisor-btn" data-advisor-hide-submit disabled><?= te('advisor.hide.submit') ?></button>
          </form>
        </details>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</li>
