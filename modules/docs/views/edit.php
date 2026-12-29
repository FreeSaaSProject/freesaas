<?php
declare(strict_types=1);
/** @var bool $isNew */
/** @var array<string,mixed> $row */
/** @var array<string,mixed>|null $def */
/** @var array<string,mixed> $version */
/** @var array{sections:list<array<string,mixed>>} $schema */
/** @var array<int,string> $staffNames */
/** @var list<string> $missing */
/** @var bool $locked */
/** @var bool $canEdit */
/** @var bool $canPrint */
/** @var list<array<string,mixed>> $proposals */
/** @var bool $hasSegments */
/** @var string $clientLabel */
/** @var string $message */
/** @var string $error */
/** @var array<string,mixed> $review */
/** @var bool $canConfirm */
/** @var list<string> $instanceActions */
/** @var list<string> $instanceSections */
$review = $review ?? ['auto' => false, 'confirmed_at' => 0, 'event_docs' => []];
$canConfirm = !empty($canConfirm);
$instanceActions = $instanceActions ?? [];
$instanceSections = $instanceSections ?? [];
$payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];
$prov = is_array($payload['_prov'] ?? null) ? $payload['_prov'] : [];
$readonly = $locked || !$canEdit;
$dis = $readonly ? ' disabled' : '';
$fieldMap = DocsSchema::fieldMap($schema);
?>
<section class="page-head">
  <h1><?= e((string)($row['def_name'] ?? '')) ?><?= $isNew ? '' : ' #' . (int)$row['id'] ?></h1>
  <p class="muted docs-meta">
    <span><?= e(DocsDefsRepository::kindLabel((string)$row['kind'])) ?></span>
    · <span class="docs-status docs-status--<?= e((string)$row['status']) ?>"><?= te('docs.status.' . $row['status']) ?></span>
    <?php if ((int)($row['dt_confirmed'] ?? 0) > 0): ?>
      <span class="docs-status docs-status--confirmed"><?= te('docs.confirm.badge') ?></span>
    <?php elseif (!$isNew && !empty($review['auto']) && $row['status'] !== 'void'): ?>
      <span class="docs-status docs-status--unconfirmed"><?= te('docs.confirm.badge_pending') ?></span>
    <?php endif; ?>
    · <?= te('docs.edit.version', ['n' => (int)$version['version']]) ?>
    <?php if ((int)$row['id_client'] > 0): ?>
      · <a href="/clients/<?= (int)$row['id_client'] ?>"><?= e($clientLabel !== '' ? $clientLabel : ('#' . (int)$row['id_client'])) ?></a>
    <?php endif; ?>
    <?php
      $eventUrl = (string)($eventUrl ?? '');
      $eventId = (int)($eventId ?? 0);
      if ($eventUrl === '' && (int)$row['id_event'] > 0) {
          $eventId = (int)$row['id_event'];
          $eventUrl = '/calendar/events/' . $eventId . '/edit';
      }
    ?>
    <?php if ($eventUrl !== ''): ?>
      · <a href="<?= e($eventUrl) ?>"><?= te('docs.edit.event', ['id' => $eventId > 0 ? $eventId : (int)$row['id_event']]) ?></a>
    <?php endif; ?>
    <?php if ((int)$row['id_procedure'] > 0): ?>
      · <a href="/procedures/<?= (int)$row['id_procedure'] ?>/edit"><?= te('docs.edit.procedure', ['id' => (int)$row['id_procedure']]) ?></a>
    <?php endif; ?>
    <?php if ((int)($row['dt_print'] ?? 0) > 0): ?>
      · <?= te('docs.edit.printed_at', ['date' => I18n::formatDate((int)$row['dt_print'], 'datetime')]) ?>
    <?php endif; ?>
    <?php if ((int)($row['id_parent'] ?? 0) > 0): ?>
      · <a href="/documents/<?= (int)$row['id_parent'] ?>/edit"><?= te('docs.edit.parent', ['id' => (int)$row['id_parent']]) ?></a>
    <?php endif; ?>
  </p>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>

<?php if (!$isNew && (int)($review['confirmed_at'] ?? 0) > 0): ?>
  <div class="docs-review docs-review--confirmed">
    <b><?= te('docs.confirm.done_title') ?></b>
    <?= te('docs.confirm.done_by', [
        'name' => (string)($review['confirmed_by'] ?? '') !== '' ? (string)$review['confirmed_by'] : '—',
        'date' => I18n::formatDate((int)$review['confirmed_at'], 'datetime'),
    ]) ?>
    <?php if (!empty($review['auto'])): ?><span class="muted"> · <?= te('docs.confirm.from_audio_note') ?></span><?php endif; ?>
  </div>
<?php elseif (!$isNew && !empty($review['auto']) && $row['status'] !== 'void'): ?>
  <div class="docs-review docs-review--pending">
    <b><?= te('docs.confirm.pending_title') ?></b>
    <p><?= te('docs.confirm.pending_text') ?>
      <?php if ((int)($review['record_id'] ?? 0) > 0): ?>
        <a href="/audio/<?= (int)$review['record_id'] ?>"><?= te('docs.confirm.open_record') ?></a>
      <?php endif; ?>
    </p>
    <?php if (count((array)($review['event_docs'] ?? [])) > 1): ?>
      <p class="muted"><?= te('docs.confirm.event_docs') ?>:
        <?php foreach ((array)$review['event_docs'] as $i => $d): ?>
          <?= $i > 0 ? ' · ' : '' ?><a href="/documents/<?= (int)$d['id'] ?>/edit"><?= e((string)$d['name']) ?></a>
          <span class="docs-status docs-status--<?= e((string)$d['status']) ?>"><?= te(!empty($d['confirmed']) ? 'docs.confirm.badge' : 'docs.status.' . $d['status']) ?></span>
        <?php endforeach; ?>
      </p>
    <?php endif; ?>
  </div>
<?php endif; ?>
<?php if ($locked): ?>
  <p class="flash flash-warn"><?= te($row['status'] === 'void' ? 'docs.edit.locked_void' : 'docs.edit.locked_printed') ?></p>
<?php elseif ($missing !== [] && !$isNew): ?>
  <p class="muted"><?= te('docs.edit.missing', ['list' => implode(', ', array_map(
      static fn(string $fid): string => (string)($fieldMap[$fid]['label'] ?? $fid),
      $missing
  ))]) ?></p>
<?php endif; ?>

<?php if ($proposals !== [] && !$locked): ?>
<section class="docs-proposals">
  <h2><?= te('docs.proposals.title', ['n' => count($proposals)]) ?></h2>
  <?php foreach ($proposals as $p):
      $f = $fieldMap[(string)$p['field_id']] ?? null;
      if ($f === null) {
          continue;
      }
      $current = DocsSchema::displayValue($f, $payload[(string)$p['field_id']] ?? null, $staffNames);
      $proposed = DocsSchema::displayValue($f, $p['value'], $staffNames);
      ?>
    <div class="docs-proposal">
      <div class="docs-proposal-head">
        <b><?= e((string)$f['label']) ?></b>
        <span class="muted"><?= te('docs.source.' . $p['source']) ?><?= (float)$p['confidence'] > 0 ? ' · ' . e((string)round((float)$p['confidence'] * 100)) . '%' : '' ?></span>
      </div>
      <div class="docs-proposal-diff">
        <div><span class="muted"><?= te('docs.proposals.current') ?>:</span> <?= $current !== '' ? nl2br(e($current), false) : '—' ?></div>
        <div><span class="muted"><?= te('docs.proposals.proposed') ?>:</span> <?= $proposed !== '' ? nl2br(e($proposed), false) : '—' ?></div>
      </div>
      <?php if ($canEdit): ?>
      <form method="post" class="docs-proposal-actions">
        <input type="hidden" name="proposal_id" value="<?= (int)$p['id'] ?>">
        <button class="btn-primary btn-sm" type="submit" name="action" value="accept"><?= te('docs.proposals.accept') ?></button>
        <button class="btn-secondary btn-sm" type="submit" name="action" value="reject"><?= te('docs.proposals.reject') ?></button>
      </form>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<form method="post" class="form-grid form-wide docs-form" data-docs-form>
  <?php if ($isNew): ?>
    <input type="hidden" name="def" value="<?= (int)$row['id_def'] ?>">
    <input type="hidden" name="client" value="<?= (int)$row['id_client'] ?>">
    <input type="hidden" name="event" value="<?= (int)$row['id_event'] ?>">
    <input type="hidden" name="procedure" value="<?= (int)$row['id_procedure'] ?>">
  <?php endif; ?>
  <?php $companyOptions = $companyOptions ?? null; $pickedCompany = (int)($pickedCompany ?? 0); ?>
  <?php if (is_array($companyOptions)): ?>
    <fieldset>
      <label><?= te((string)$row['kind'] === 'invoice' ? 'docs.edit.buyer' : 'docs.edit.company') ?>
        <select name="company_id"<?= $dis ?>>
          <option value="0">—</option>
          <?php foreach ($companyOptions as $cid => $co): ?>
            <option value="<?= (int)$cid ?>"<?= $pickedCompany === (int)$cid ? ' selected' : '' ?>>
              <?= e($co['name']) ?> · <?= $co['inn'] !== '' ? te('docs.edit.company_inn', ['inn' => $co['inn']]) : te('docs.edit.company_no_inn') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </label>
      <p class="form-hint">
        <?= te('docs.edit.company_hint') ?>
        <?php if ($pickedCompany > 0 && isset($companyOptions[$pickedCompany])): ?>
          <a href="/crm/companies/<?= $pickedCompany ?>"><?= te('docs.edit.company_open') ?></a>
        <?php endif; ?>
        <?php if (!$readonly && Auth::can('crm.edit')): ?>
          <?= $pickedCompany > 0 && isset($companyOptions[$pickedCompany]) ? '·' : '' ?>
          <a href="/crm/companies/new" target="_blank" rel="noopener"><?= te('docs.edit.company_new') ?></a>
        <?php endif; ?>
      </p>
    </fieldset>
  <?php endif; ?>
  <?php if ($schema['sections'] === [] || $fieldMap === []): ?>
    <p class="muted"><?= te('docs.edit.no_fields') ?></p>
  <?php endif; ?>
  <?php foreach ($schema['sections'] as $s): ?>
    <?php if ($s['fields'] === []) { continue; } ?>
    <fieldset>
      <?php if ((string)$s['title'] !== ''): ?><legend><?= e((string)$s['title']) ?></legend><?php endif; ?>
      <?php foreach ($s['fields'] as $f):
          $fid = (string)$f['id'];
          $name = 'f[' . $fid . ']';
          $value = $payload[$fid] ?? null;
          $req = !empty($f['required']);
          $src = (string)($prov[$fid]['source'] ?? '');
          $editedFrom = (string)($prov[$fid]['edited_from'] ?? '');
          if ($editedFrom !== '' && $src === 'manual') {
              $badge = '<span class="docs-prov docs-prov--edited">' . te('docs.source.edited_from_audio') . '</span>';
          } elseif ($src !== '' && $src !== 'manual' && $src !== 'spawn' && $src !== 'revision') {
              $badge = '<span class="docs-prov docs-prov--' . e($src) . '">' . te('docs.source.' . $src) . '</span>';
          } else {
              $badge = '';
          }
          ?>
        <?php if ($f['type'] === 'checkbox'): ?>
          <label class="check">
            <input type="hidden" name="<?= e($name) ?>" value="0">
            <input type="checkbox" name="<?= e($name) ?>" value="1"<?= (int)$value === 1 ? ' checked' : '' ?><?= $dis ?>>
            <?= e((string)$f['label']) ?> <?= $badge ?>
          </label>
        <?php elseif ($f['type'] === 'segments'):
            $segs = is_array($value) ? $value : [];
            ?>
          <div class="docs-segments" data-docs-segments data-name="<?= e($name) ?>">
            <span class="docs-field-label"><?= e((string)$f['label']) ?><?= $req ? ' *' : '' ?> <?= $badge ?></span>
            <div class="docs-segments-rows">
              <?php foreach ($segs as $seg): ?>
                <div class="docs-segment-row">
                  <input type="time" name="<?= e($name) ?>[from][]" value="<?= e((string)($seg['from'] ?? '')) ?>"<?= $dis ?>>
                  <input type="time" name="<?= e($name) ?>[to][]" value="<?= e((string)($seg['to'] ?? '')) ?>"<?= $dis ?>>
                  <input type="text" name="<?= e($name) ?>[note][]" value="<?= e((string)($seg['note'] ?? '')) ?>" maxlength="255" placeholder="<?= te('docs.segments.note') ?>"<?= $dis ?>>
                  <?php if (!$readonly): ?><button type="button" class="btn-secondary btn-sm" data-docs-seg-remove aria-label="<?= te('docs.segments.remove') ?>">×</button><?php endif; ?>
                </div>
              <?php endforeach; ?>
            </div>
            <input type="hidden" name="<?= e($name) ?>[from][]" value="">
            <?php if (!$readonly): ?>
              <button type="button" class="btn-secondary btn-sm" data-docs-seg-add
                      data-placeholder="<?= te('docs.segments.note') ?>"
                      data-remove-label="<?= te('docs.segments.remove') ?>"><?= te('docs.segments.add') ?></button>
            <?php endif; ?>
          </div>
        <?php elseif ($f['type'] === 'items'):
            $itemRows = is_array($value) ? $value : [];
            $itemsTotal = 0.0;
            foreach ($itemRows as $ir) {
                if (is_array($ir)) {
                    $itemsTotal += (float)($ir['sum'] ?? ((float)($ir['qty'] ?? 0) * (float)($ir['price'] ?? 0)));
                }
            }
            ?>
          <div class="docs-items" data-docs-items data-name="<?= e($name) ?>">
            <span class="docs-field-label"><?= e((string)$f['label']) ?><?= $req ? ' *' : '' ?> <?= $badge ?></span>
            <div class="docs-items-rows">
              <?php foreach ($itemRows as $ir):
                  $iq = (float)($ir['qty'] ?? 1);
                  $ip = (float)($ir['price'] ?? 0);
                  $is = round($iq * $ip, 2);
                  ?>
                <div class="docs-item-row">
                  <input type="text" name="<?= e($name) ?>[name][]" value="<?= e((string)($ir['name'] ?? '')) ?>" placeholder="<?= te('docs.items.name') ?>"<?= $dis ?>>
                  <input type="text" name="<?= e($name) ?>[unit][]" value="<?= e((string)($ir['unit'] ?? '')) ?>" placeholder="<?= te('docs.items.unit') ?>" size="6"<?= $dis ?>>
                  <input type="number" step="any" min="0" name="<?= e($name) ?>[qty][]" value="<?= e((string)$iq) ?>" placeholder="<?= te('docs.items.qty') ?>"<?= $dis ?>>
                  <input type="number" step="0.01" min="0" name="<?= e($name) ?>[price][]" value="<?= e((string)$ip) ?>" placeholder="<?= te('docs.items.price') ?>"<?= $dis ?>>
                  <span class="docs-item-sum"><?= number_format($is, 2, '.', ' ') ?></span>
                  <?php if (!$readonly): ?><button type="button" class="btn-secondary btn-sm" data-docs-item-remove aria-label="<?= te('docs.items.remove') ?>">×</button><?php endif; ?>
                </div>
              <?php endforeach; ?>
            </div>
            <input type="hidden" name="<?= e($name) ?>[name][]" value="">
            <div class="docs-items-foot">
              <?php if (!$readonly): ?>
                <button type="button" class="btn-secondary btn-sm" data-docs-item-add
                        data-ph-name="<?= te('docs.items.name') ?>"
                        data-ph-unit="<?= te('docs.items.unit') ?>"
                        data-unit-default="<?= te('docs.items.unit_default') ?>"
                        data-ph-qty="<?= te('docs.items.qty') ?>"
                        data-ph-price="<?= te('docs.items.price') ?>"
                        data-remove-label="<?= te('docs.items.remove') ?>"><?= te('docs.items.add') ?></button>
              <?php endif; ?>
              <span class="docs-items-total"><?= te('docs.items.total') ?>: <strong data-docs-items-total><?= number_format($itemsTotal, 2, '.', ' ') ?></strong></span>
            </div>
          </div>
        <?php else: ?>
          <label><?= e((string)$f['label']) ?><?= $req ? ' *' : '' ?> <?= $badge ?>
            <?php if ($f['type'] === 'textarea'): ?>
              <textarea name="<?= e($name) ?>" rows="3"<?= $dis ?>><?= e(is_scalar($value) ? (string)$value : '') ?></textarea>
            <?php elseif ($f['type'] === 'number'): ?>
              <input type="number" step="any" name="<?= e($name) ?>" value="<?= e(is_scalar($value) ? (string)$value : '') ?>"<?= $dis ?>>
            <?php elseif ($f['type'] === 'date'): ?>
              <input type="date" name="<?= e($name) ?>" value="<?= e(is_scalar($value) ? (string)$value : '') ?>"<?= $dis ?>>
            <?php elseif ($f['type'] === 'select'): ?>
              <select name="<?= e($name) ?>"<?= $dis ?>>
                <option value="">—</option>
                <?php foreach ((array)($f['options'] ?? []) as $o): ?>
                  <option value="<?= e((string)$o['value']) ?>"<?= (string)$value === (string)$o['value'] ? ' selected' : '' ?>><?= e((string)$o['label']) ?></option>
                <?php endforeach; ?>
              </select>
            <?php elseif ($f['type'] === 'multiselect'):
                $sel = is_array($value) ? array_map('strval', $value) : [];
                ?>
              <select name="<?= e($name) ?>[]" multiple size="<?= min(8, max(3, count((array)($f['options'] ?? [])))) ?>"<?= $dis ?>>
                <?php foreach ((array)($f['options'] ?? []) as $o): ?>
                  <option value="<?= e((string)$o['value']) ?>"<?= in_array((string)$o['value'], $sel, true) ? ' selected' : '' ?>><?= e((string)$o['label']) ?></option>
                <?php endforeach; ?>
              </select>
            <?php elseif ($f['type'] === 'staff'): ?>
              <select name="<?= e($name) ?>"<?= $dis ?>>
                <option value="">—</option>
                <?php foreach ($staffNames as $sid => $slabel): ?>
                  <option value="<?= (int)$sid ?>"<?= (int)$value === (int)$sid ? ' selected' : '' ?>><?= e($slabel) ?></option>
                <?php endforeach; ?>
              </select>
            <?php else: ?>
              <input type="text" name="<?= e($name) ?>" value="<?= e(is_scalar($value) ? (string)$value : '') ?>" maxlength="1000"<?= $dis ?>>
            <?php endif; ?>
            <?php if (!empty($f['hint'])): ?><span class="form-hint"><?= e((string)$f['hint']) ?></span><?php endif; ?>
          </label>
        <?php endif; ?>
      <?php endforeach; ?>
    </fieldset>
  <?php endforeach; ?>

  <div class="page-actions">
    <?php if (!$isNew && $canConfirm && (int)($review['confirmed_at'] ?? 0) < 1 && $row['status'] !== 'void'): ?>
      <button class="btn-primary" type="submit" name="action" value="confirm"><?= te((int)$row['id_event'] > 0 ? 'docs.confirm.button_event' : 'docs.confirm.button') ?></button>
    <?php endif; ?>
    <?php if (!$readonly): ?>
      <button class="<?= !$isNew && $canConfirm && (int)($review['confirmed_at'] ?? 0) < 1 ? 'btn-secondary' : 'btn-primary' ?>" type="submit" name="action" value="save"><?= te($isNew ? 'docs.edit.create' : 'core.common.save') ?></button>
    <?php endif; ?>
    <?php if (!$isNew && $canPrint && $row['status'] !== 'void'): ?>
      <a class="btn-secondary" href="/documents/<?= (int)$row['id'] ?>/print"><?= te((int)($row['dt_print'] ?? 0) > 0 ? 'docs.edit.open_print' : 'docs.edit.print') ?></a>
    <?php endif; ?>
    <?php if ($eventUrl !== ''): ?>
      <a class="btn-secondary" href="<?= e($eventUrl) ?>"><?= te('docs.edit.back_event') ?></a>
    <?php endif; ?>
    <?php if (!$isNew && $hasSegments && !$readonly): ?>
      <button class="btn-secondary" type="submit" name="action" value="pull_segments" formnovalidate><?= te('docs.edit.pull_segments') ?></button>
    <?php endif; ?>
    <?php if (!$isNew && !$readonly && DocsConfig::fillTemplatesEnabled() && DocsFillTemplates::isVisitKind((string)$row['kind']) && DocsFillTemplates::tableReady()): ?>
      <button class="btn-secondary" type="submit" name="action" value="fill_gaps" formnovalidate><?= te('docs.fill.apply') ?></button>
    <?php endif; ?>
    <?php if (!$isNew && $canEdit && $row['status'] !== 'void'): ?>
      <?php if ($row['status'] === 'printed'): ?>
        <button class="btn-secondary" type="submit" name="action" value="revise" formnovalidate><?= te('docs.edit.revise') ?></button>
      <?php endif; ?>
      <button class="btn-secondary" type="submit" name="action" value="void" formnovalidate
              data-confirm="<?= te('docs.edit.void_confirm') ?>"><?= te('docs.edit.void') ?></button>
    <?php endif; ?>
    <?php if ((int)$row['id_client'] > 0 && Auth::can('docs.medical') && Auth::can('docs.print')): ?>
      <a class="btn-secondary" href="/documents/clients/<?= (int)$row['id_client'] ?>/medcard"><?= te('docs.client.dossier') ?></a>
    <?php endif; ?>
    <?php foreach ($instanceActions as $actionHtml): ?>
      <?= $actionHtml ?>
    <?php endforeach; ?>
  </div>
  <?php if ($isNew && !is_array($companyOptions) && (int)($row['id_company'] ?? 0) > 0): ?>
    <input type="hidden" name="company_id" value="<?= (int)$row['id_company'] ?>">
  <?php endif; ?>
  <?php if ($isNew && (int)($row['id_deal'] ?? 0) > 0): ?>
    <input type="hidden" name="deal_id" value="<?= (int)$row['id_deal'] ?>">
  <?php endif; ?>
</form>

<?php foreach ($instanceSections as $sectionHtml): ?>
  <?= $sectionHtml ?>
<?php endforeach; ?>

<?php if (!$isNew && $row['status'] !== 'void' && !DocsDefsRepository::isMedicalKind((string)$row['kind']) && DocsInstancesRepository::b2bShareReady()):
    $shareTok = (string)($row['share_token'] ?? '');
    $shareExp = (int)($row['share_expire'] ?? 0);
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    $shareUrl = $shareTok !== '' ? (($host !== '' ? $scheme . '://' . $host : '') . '/documents/s/' . $shareTok) : '';
    ?>
  <section class="card" style="margin-top:1rem">
    <h3 style="margin-top:0"><?= te('docs.share.box_title') ?></h3>
    <?php if ((int)($row['dt_client_ack'] ?? 0) > 0): ?>
      <p class="flash flash-ok" style="margin-bottom:.75rem">
        <strong><?= te('docs.share.acked_title') ?></strong>:
        <?= e((string)$row['client_ack_name']) ?> (<?= e(I18n::formatDate((int)$row['dt_client_ack'], 'datetime')) ?>)
        <?php if (trim((string)($row['client_ack_note'] ?? '')) !== ''): ?>
          — <?= e((string)$row['client_ack_note']) ?>
        <?php endif; ?>
      </p>
    <?php endif; ?>
    <?php if ($shareUrl !== ''): ?>
      <div style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;margin-bottom:.6rem">
        <input type="text" readonly value="<?= e($shareUrl) ?>" style="flex:1;min-width:260px" onclick="this.select()">
        <a class="btn-secondary btn-sm" href="/documents/s/<?= e($shareTok) ?>" target="_blank" rel="noopener"><?= te('docs.share.open') ?></a>
      </div>
      <?php if ($shareExp > 0): ?>
        <p class="muted" style="margin:.2rem 0 .6rem"><?= te('docs.share.expires', ['date' => I18n::formatDate($shareExp, 'datetime')]) ?></p>
      <?php endif; ?>
      <?php if ($canEdit): ?>
        <form method="post" style="display:inline-flex;gap:.5rem">
          <button type="submit" name="action" value="share_create" class="btn-secondary btn-sm"><?= te('docs.share.rotate') ?></button>
          <button type="submit" name="action" value="share_revoke" class="btn-secondary btn-sm"><?= te('docs.share.revoke') ?></button>
        </form>
      <?php endif; ?>
    <?php elseif ($canEdit): ?>
      <p class="muted"><?= te('docs.share.box_hint') ?></p>
      <form method="post">
        <button type="submit" name="action" value="share_create" class="btn-secondary"><?= te('docs.share.create') ?></button>
      </form>
    <?php endif; ?>
  </section>
<?php endif; ?>
