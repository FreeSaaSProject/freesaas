<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var int $total */
/** @var string $day */
/** @var string $from */
/** @var string $to */
/** @var string $q */
/** @var int $ticketTypeId */
/** @var int $productId */
/** @var list<array{id:int,label:string}> $ticketOptions */
/** @var list<array{id:int,label:string}> $productOptions */
/** @var bool $canEdit */
/** @var string $sort */
/** @var string $dir */
/** @var int $page */
/** @var int $perPage */
/** @var bool $showAll */
/** @var array $filters */
/** @var array|null $bulkFlash */
/** @var int $purgeDays */
$path = '/terminals/onec-map';
$listId = 'terminals_onec_map';
$showAll = !empty($showAll);
$pager = ListQuery::pager((int)$total, (int)$page, (int)$perPage, $path, $filters, $showAll);
$colSpan = 4 + BulkActions::colSpanExtra($listId);
$actionUrl = ListQuery::url($path, $filters, []);
$limitedKeys = class_exists('TicketTypeEnums', false) ? TicketTypeEnums::isLimitedKeys() : [];
$abonKeys = class_exists('TicketTypeEnums', false) ? TicketTypeEnums::isAbonementKeys() : [];
$fmtTs = static function (int $ts): string {
    return $ts > 0 ? date('d.m.Y H:i', $ts) : '—';
};
$fmtLimited = static function (int $code) use ($limitedKeys): string {
    $key = $limitedKeys[$code] ?? '';
    return $key !== '' ? t($key) : (string)$code;
};
$fmtAbon = static function (int $code) use ($abonKeys): string {
    $key = $abonKeys[$code] ?? '';
    return $key !== '' ? t($key) : (string)$code;
};
?>
<section class="page-head">
  <div class="page-head-row">
    <p class="muted"><?= te('terminals.onec_map.hint') ?></p>
    <?php if ($canEdit): ?>
    <div class="page-actions">
      <a class="btn-secondary" href="/terminals/onec-map/new"><?= te('terminals.onec_map.add_link') ?></a>
    </div>
    <?php endif; ?>
  </div>
</section>

<?php if (!empty($bulkFlash)): ?>
  <?= BulkActions::flashHtml($bulkFlash) ?>
<?php endif; ?>

<form class="filters" method="get" action="<?= e($path) ?>" data-auto-filter>
  <?= ListQuery::sortHiddenInputs($sort, $dir, (int)$perPage) ?>
  <label><?= te('terminals.fullstats.search_day') ?>
    <input type="date" name="day" value="<?= e($day) ?>">
  </label>
  <label><?= te('terminals.fullstats.from') ?>
    <input type="date" name="from" value="<?= e($from) ?>">
  </label>
  <label><?= te('terminals.fullstats.to') ?>
    <input type="date" name="to" value="<?= e($to) ?>">
  </label>
  <label><?= te('terminals.onec_map.filter.ticket') ?>
    <select name="ticket_type_id">
      <option value=""><?= te('terminals.list.filter.all') ?></option>
      <?php foreach ($ticketOptions as $opt): ?>
        <option value="<?= (int)$opt['id'] ?>"<?= (int)$opt['id'] === (int)$ticketTypeId ? ' selected' : '' ?>>
          <?= e((string)$opt['label']) ?>
        </option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><?= te('terminals.onec_map.filter.product') ?>
    <select name="product_id">
      <option value=""><?= te('terminals.list.filter.all') ?></option>
      <?php foreach ($productOptions as $opt): ?>
        <option value="<?= (int)$opt['id'] ?>"<?= (int)$opt['id'] === (int)$productId ? ' selected' : '' ?>>
          <?= e((string)$opt['label']) ?>
        </option>
      <?php endforeach; ?>
    </select>
  </label>
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('terminals.onec_map.search_placeholder') ?>" data-filter-debounce>
</form>

<?= $pager ?>

<?= BulkActions::beginForm($listId, $actionUrl) ?>
<?= BulkActions::bar($listId) ?>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <?= BulkActions::th($listId) ?>
        <?= ListQuery::sortTh(t('terminals.onec_map.col.client'), 'client_name', $sort, $dir, $path, $filters) ?>
        <?= ListQuery::sortTh(t('terminals.onec_map.col.ticket'), 'dtstart', $sort, $dir, $path, $filters) ?>
        <th><?= te('terminals.onec_map.col.services') ?></th>
        <?= ListQuery::sortTh(t('terminals.onec_map.col.spa_summ'), 'spa_summ', $sort, $dir, $path, $filters) ?>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($items as $u): ?>
      <?php
        $oid = (string)($u['onec_id'] ?? '');
        $href = '/terminals/onec-map/' . rawurlencode($oid) . '/edit';
        $name = trim((string)($u['client_name'] ?? ''));
        $tel = trim((string)($u['client_tel'] ?? ''));
        $clientLabel = $name !== '' ? $name : ($tel !== '' ? $tel : ('#' . (int)($u['client_id'] ?? 0)));
        $ticket = trim((string)($u['ticket_type'] ?? ''));
        $abon = (int)($u['is_abonement'] ?? 0);
        $lim = (int)($u['is_limited'] ?? 0);
        $visitCount = max(1, (int)($u['visit_count'] ?? 1));
        $dur = (int)($u['duration_min'] ?? 0);
      ?>
      <tr>
        <?= BulkActions::tdKey($listId, $oid) ?>
        <td>
          <?= e($clientLabel) ?>
          <?php if ($tel !== '' && $name !== ''): ?>
            <div class="muted"><?= e($tel) ?></div>
          <?php endif; ?>
          <?php if ($oid !== ''): ?>
            <div class="muted"><a href="<?= e($href) ?>"><code><?= e(mb_substr($oid, 0, 8)) ?>…</code></a></div>
          <?php endif; ?>
        </td>
        <td>
          <?= e($fmtTs((int)($u['dtstart'] ?? 0))) ?>
          <?php if ($dur > 0): ?>
            <span class="muted"> · <?= (int)$dur ?> <?= te('terminals.onec_map.min_short') ?></span>
          <?php endif; ?>
          <?php if ($visitCount > 1): ?>
            <span class="muted"> · <?= te('terminals.onec_map.visits_n', ['n' => (string)$visitCount]) ?></span>
          <?php endif; ?>
          <div><?= e($ticket !== '' ? $ticket : '—') ?></div>
          <div class="muted"><?= e($fmtAbon($abon)) ?> · <?= e($fmtLimited($lim)) ?></div>
        </td>
        <td><?= e((string)($u['services'] ?? '')) ?></td>
        <td><?= e(number_format((float)($u['spa_summ'] ?? 0), 0, '.', ' ')) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$items): ?>
      <tr><td colspan="<?= (int)$colSpan ?>" class="muted"><?= te('terminals.onec_map.empty_visits') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>
<?= BulkActions::endForm($listId) ?>

<?= $pager ?>

<?php if ((int)$purgeDays > 0): ?>
<p class="muted"><?= te('terminals.onec_map.purge_note', ['days' => (string)(int)$purgeDays]) ?></p>
<?php endif; ?>
