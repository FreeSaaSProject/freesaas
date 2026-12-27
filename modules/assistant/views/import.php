<?php
declare(strict_types=1);
/** @var array<string,mixed>|null $active */
/** @var list<array<string,mixed>> $history */
/** @var array<string,array{card:string,export:string}> $profile */
/** @var array<int,array{chats:int,open:int}> $imported */
/** @var array<int,string> $projects */
/** @var list<array<string,mixed>> $loose */
/** @var bool $media */
/** @var array<string,int>|null $search counters while search by meaning is not ready for the last import */
$num = static fn ($n): string => number_format((float)$n, 0, ',', "\u{00A0}");
$mb = static fn ($n): string => number_format((float)$n / 1048576, 1, ',', "\u{00A0}") . ' ' . t('assistant.import.mb');
$day = static fn ($ts): string => (int)$ts > 0 ? date('d.m.Y', (int)$ts) : '—';
$status = (string)($active['status'] ?? '');
$o = (array)($active['state']['overview'] ?? []);
$last = $history[0] ?? null;
$js = [
    'uploading' => t('assistant.import.js.uploading'), 'failed' => t('assistant.import.js.failed'), 'discard' => t('assistant.import.js.discard'),
    'title' => t('assistant.import.title'), 'barDetail' => t('assistant.import.stage'), 'starting' => t('core.longjob.starting'), 'badJson' => t('core.longjob.bad_json'), 'doneTitle' => t('core.longjob.done_title'),
    'errorTitle' => t('core.longjob.error_title'), 'cancelledTitle' => t('assistant.import.stopped'), 'ok' => t('core.longjob.ok'),
];
?>
<div class="aimport" id="aimport" data-id="<?= (int)($active['id'] ?? ($search !== null ? $last['id'] : 0)) ?>" data-status="<?= e($status) ?>" data-csrf="<?= e(Csrf::token()) ?>" data-i18n="<?= e((string)json_encode($js, JSON_UNESCAPED_UNICODE)) ?>">
<div class="page-head-row"><h1><?= te('assistant.import.title') ?></h1></div>

<?php if ($active === null && ($last['status'] ?? '') === 'done'): ?>
  <p class="flash flash-ok"><?= te('assistant.import.done_text', ['n' => $num(($last['stats']['created'] ?? 0) + ($last['stats']['updated'] ?? 0) + ($last['stats']['unchanged'] ?? 0))]) ?></p>
  <?php if ($search !== null): ?>
    <div class="aimport-index">
      <p><?= te('assistant.import.index_text', ['n' => $num($search['vectors']), 'total' => $num($search['chunks'])]) ?></p>
      <button type="button" class="btn-secondary" data-aimport="run"><?= te('assistant.import.index_go') ?></button>
    </div>
  <?php endif; ?>
<?php endif; ?>

<?php if ($status === '' || $status === 'upload'): ?>
  <p class="aimport-lede"><?= te('assistant.import.lede') ?></p>
  <?php if (!$media): ?><p class="flash flash-warn"><?= te('assistant.import.no_media') ?></p><?php endif; ?>
  <?php if ($status === 'upload'): ?><p class="flash flash-warn"><?= te('assistant.import.upload_paused', ['name' => (string)$active['name']]) ?></p><?php endif; ?>
  <label class="aimport-drop" id="aimport-drop">
    <input type="file" accept=".zip,application/zip" id="aimport-file">
    <b><?= te('assistant.import.choose') ?></b>
    <span><?= te('assistant.import.choose_hint') ?></span>
  </label>
  <div class="aimport-progress" id="aimport-progress" hidden>
    <progress max="100" value="0"></progress> <span></span>
    <button type="button" class="btn-secondary" data-aimport="pause"><?= te('assistant.import.pause') ?></button>
  </div>
  <p class="flash flash-danger" id="aimport-error" role="alert" hidden></p>
  <details class="aimport-how"><summary><?= te('assistant.import.how') ?></summary><p><?= te('assistant.import.how_text') ?></p></details>
<?php elseif ($status === 'scan'): ?>
  <p class="aimport-lede"><?= te('assistant.import.scan_text', ['name' => (string)$active['name']]) ?></p>
  <div class="page-actions">
    <button type="button" class="btn-primary" data-aimport="run" data-auto="1"><?= te('assistant.import.scan') ?></button>
    <button type="button" class="btn-secondary" data-aimport="discard"><?= te('assistant.import.discard') ?></button>
  </div>
<?php elseif ($status === 'running'): $s = $active['stats']; ?>
  <p class="aimport-lede"><?= te('assistant.import.running_text', ['n' => $num($s['conversations'] ?? 0), 'total' => $num(($o['chats'] ?? 0) + ($o['empty'] ?? 0))]) ?></p>
  <div class="page-actions">
    <button type="button" class="btn-primary" data-aimport="run"><?= te('assistant.import.continue') ?></button>
    <button type="button" class="btn-secondary" data-aimport="discard"><?= te('assistant.import.discard') ?></button>
  </div>
<?php else: ?>
  <p class="aimport-lede"><?= te('assistant.import.ready_text') ?></p>
  <dl class="aimport-facts">
    <?php foreach ([
        'chats' => $num($o['chats']) . ' · ' . $day($o['first']) . ' – ' . $day($o['last']),
        'new' => $num($o['new']) . ($o['changed'] + $o['same'] > 0 ? ' · ' . t('assistant.import.f.known', ['changed' => $num($o['changed']), 'same' => $num($o['same'])]) : ''),
        'messages' => $num($o['messages']),
        'marks' => t('assistant.import.f.marks_v', ['archived' => $num($o['archived']), 'pinned' => $num($o['pinned']), 'groups' => $num($o['groups'])]),
        'files' => $num($o['files'] + $o['works']) . ' · ' . $mb($o['bytes']),
        'missing' => $num($o['missing']),
        'notes' => $num($o['notes']),
    ] as $k => $v): ?>
      <div><dt><?= te('assistant.import.f.' . $k) ?></dt><dd><?= e($v) ?></dd></div>
    <?php endforeach; ?>
  </dl>
  <?php if ($o['missing'] > 0): ?><p class="muted"><?= te('assistant.import.missing_hint') ?></p><?php endif; ?>
  <?php if (!$media): ?><p class="flash flash-warn"><?= te('assistant.import.no_media') ?></p><?php endif; ?>

  <form id="aimport-form">
    <?= View::capture('_import_form', ['profile' => $profile, 'cards' => $o['projects'], 'names' => (array)($active['state']['names'] ?? []), 'num' => $num, 'day' => $day], 'assistant') ?>
    <div class="page-actions">
      <button type="submit" class="btn-primary"><?= te('assistant.import.start') ?></button>
      <button type="button" class="btn-secondary" data-aimport="discard"><?= te('assistant.import.discard') ?></button>
    </div>
  </form>
<?php endif; ?>

<?php if ($last !== null && $last['status'] === 'done' && $active === null): $s = $last['stats']; $size = (array)($last['state']['size'] ?? []); $time = (array)($last['state']['time'] ?? []); ?>
  <h2><?= te('assistant.import.result', ['date' => date('d.m.Y H:i', (int)($last['state']['finished'] ?? $last['dt']))]) ?></h2>
  <dl class="aimport-facts">
    <?php foreach ([
        'created' => $num($s['created'] ?? 0),
        'updated' => $num($s['updated'] ?? 0) . ' / ' . $num($s['unchanged'] ?? 0),
        'messages' => $num($s['messages'] ?? 0),
        'files' => $num($s['files'] ?? 0) . ' · ' . $mb($size['files']['bytes'] ?? 0),
        'missing' => $num($s['missing'] ?? 0),
        'empty' => $num($s['empty'] ?? 0),
        'errors' => $num($s['errors'] ?? 0),
        'text' => $mb($size['text'] ?? 0),
        'vectors' => $search !== null ? $num($search['vectors']) . ' / ' . $num($search['chunks']) : (($last['state']['vectors'] ?? '') === 'ok' ? $num($size['vectors'] ?? 0) : t('assistant.import.f.vectors_off')),
        'time' => $num(array_sum($time) / 60) . ' ' . t('assistant.import.min'),
    ] as $k => $v): ?>
      <div><dt><?= te('assistant.import.f.' . $k) ?></dt><dd><?= e($v) ?></dd></div>
    <?php endforeach; ?>
  </dl>
  <?php if (!empty($last['state']['failed'])): ?>
    <details><summary><?= te('assistant.import.failed') ?></summary><ul><?php foreach ($last['state']['failed'] as $f): ?><li><?= e((string)$f) ?></li><?php endforeach; ?></ul></details>
  <?php endif; ?>
  <?php if ($loose !== []): ?>
    <details class="aimport-loose"><summary><?= te('assistant.import.loose') ?>: <?= count($loose) ?></summary><?= View::capture('_files', ['files' => $loose], 'assistant') ?></details>
  <?php endif; ?>
  <?php $names = array_filter((array)($last['state']['names'] ?? []));
  $cards = array_diff_key((array)($last['state']['overview']['projects'] ?? []), $names);
  if ($cards !== [] || $profile !== []): ?>
    <form id="aimport-later" data-id="<?= (int)$last['id'] ?>">
      <?= View::capture('_import_form', ['profile' => $profile, 'cards' => $cards, 'names' => [], 'num' => $num, 'day' => $day], 'assistant') ?>
      <div class="page-actions"><button type="submit" class="btn-primary"><?= te('core.common.save') ?></button></div>
    </form>
  <?php endif; ?>
<?php endif; ?>

<?php if ($imported !== [] && ($active === null)): $all = array_sum(array_column($imported, 'chats')); $open = array_sum(array_column($imported, 'open')); ?>
  <h2><?= te('assistant.import.egress') ?></h2>
  <p class="muted"><?= te('assistant.import.egress_hint') ?></p>
  <div class="aimport-egress">
    <?php $line = static function (int $pid, string $name, int $chats, int $on) use ($num): void { ?>
      <label><input type="checkbox" data-egress="<?= $pid ?>"<?= $on === $chats ? ' checked' : '' ?><?= $on > 0 && $on < $chats ? ' data-part="1"' : '' ?>> <span><?= e($name) ?></span> <small><?= te('assistant.import.egress_n', ['n' => $num($on), 'total' => $num($chats)]) ?></small></label>
    <?php };
    $line(0, t('assistant.import.egress_all'), $all, $open);
    foreach ($projects as $pid => $name) {
        if (isset($imported[$pid])) {
            $line((int)$pid, (string)$name, $imported[$pid]['chats'], $imported[$pid]['open']);
        }
    } ?>
  </div>
<?php endif; ?>

<?= View::capture('_longjob_panel', ['longjobId' => 'aimport', 'longjobTitle' => t('assistant.import.title'), 'longjobDualBars' => true, 'longjobShowBytes' => false, 'longjobDetailLabel' => t('assistant.import.stage')], 'core') ?>
</div>
