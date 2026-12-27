<?php
declare(strict_types=1);
/** @var string $tab */
/** @var array<string,int> $counts */
/** @var list<array<string,mixed>> $facts */
/** @var array<int,string> $others statements by id */
/** @var bool $egress */
/** @var int $notes */
/** @var list<array<string,mixed>> $chats */
/** @var array<int,string> $projects */
/** @var list<array<string,mixed>> $profiles */
$num = static fn ($n): string => number_format((float)$n, 0, ',', "\u{00A0}");
$js = [
    'title' => t('assistant.memory.reading'), 'starting' => t('core.longjob.starting'), 'badJson' => t('core.longjob.bad_json'), 'doneTitle' => t('core.longjob.done_title'),
    'errorTitle' => t('core.longjob.error_title'), 'cancelledTitle' => t('assistant.import.stopped'), 'ok' => t('core.longjob.ok'),
    'picked' => t('assistant.memory.js.picked'), 'estimate' => t('assistant.memory.js.estimate'), 'free' => t('assistant.memory.js.free'), 'none' => t('assistant.memory.js.none'),
    'confirm' => t('assistant.memory.js.confirm'), 'del' => t('assistant.memory.js.delete'), 'failed' => t('assistant.memory.js.failed'),
];
$topics = [];
foreach (MemFacts::TOPICS as $k) {
    $topics[$k] = t('memory.topic.' . $k);
}
$model = static function (string $id) use ($profiles): void { ?>
  <label><?= te('assistant.memory.model') ?> <select id="<?= $id ?>">
    <?php foreach ($profiles as $p): ?><option value="<?= e($p['id']) ?>"<?= $p['is_default'] ? ' selected' : '' ?>><?= e($p['label'] . ' · ' . t($p['external'] ? 'assistant.memory.external' : 'assistant.memory.local')) ?></option><?php endforeach; ?>
  </select></label>
<?php };
$tabs = ['proposed' => $counts['proposed'], 'active' => $counts['active'], 'old' => $counts['superseded'] + $counts['rejected']];
$byProject = [];
foreach ($chats as $c) {
    $byProject[$c['project_id']][] = $c;
}
$row = static function (array $f) use ($others, $topics, $tab): void { $id = (int)$f['id']; ?>
  <li class="amem-fact" data-fact="<?= $id ?>" data-topic="<?= e($f['topic']) ?>">
    <input type="checkbox" value="<?= $id ?>" aria-label="<?= e($f['statement']) ?>">
    <div>
      <p><span class="amem-text"><?= e($f['statement']) ?></span>
        <small><?= (int)$f['dt'] > 0 ? date('m.Y', (int)$f['dt']) : '' ?><?= $f['status'] === 'rejected' ? ' · ' . te('assistant.memory.rejected') : '' ?></small></p>
      <?php if ((int)$f['conflict_id'] > 0 && isset($others[(int)$f['conflict_id']])): ?>
        <p class="amem-note"><?= te('assistant.memory.conflict') ?> <?= e($others[(int)$f['conflict_id']]) ?>
          <button type="button" class="amem-both" data-mem="both"><?= te('assistant.memory.both') ?></button></p>
      <?php elseif ((int)$f['superseded_by'] > 0 && isset($others[(int)$f['superseded_by']])): ?>
        <p class="amem-note"><?= te('assistant.memory.replaced') ?> <?= e($others[(int)$f['superseded_by']]) ?></p>
      <?php endif; ?>
      <?php if ($f['quotes'] !== []): ?>
        <details><summary><?= te('assistant.memory.why', ['n' => count($f['quotes'])]) ?></summary>
          <?php foreach (array_slice($f['quotes'], 0, 10) as $q): ?>
            <blockquote><?= e($q['quote']) ?><br><a href="/assistant?chat=<?= (int)$q['chat_id'] ?>"><?= e($q['title']) ?></a></blockquote>
          <?php endforeach; ?>
        </details>
      <?php endif; ?>
    </div>
    <span class="amem-acts">
      <?php if ($tab !== 'active'): ?><button type="button" class="btn-secondary" data-mem="active"><?= te('assistant.memory.accept') ?></button><?php endif; ?>
      <button type="button" class="btn-secondary" data-mem="edit"><?= te('assistant.memory.edit') ?></button>
      <?php if ($tab !== 'old'): ?><button type="button" class="btn-secondary" data-mem="rejected"><?= te('assistant.memory.reject') ?></button><?php endif; ?>
    </span>
  </li>
<?php }; ?>
<div class="aimport amem" id="amem" data-csrf="<?= e(Csrf::token()) ?>" data-i18n="<?= e((string)json_encode($js, JSON_UNESCAPED_UNICODE)) ?>">
<div class="page-head-row"><h1><?= te('assistant.memory.title') ?></h1></div>
<p class="aimport-lede"><?= te('assistant.memory.lede') ?></p>
<label class="amem-switch"><input type="checkbox" id="amem-egress"<?= $egress ? ' checked' : '' ?>> <?= te('assistant.memory.egress') ?></label>

<nav class="section-settings-tabs" aria-label="<?= te('assistant.memory.title') ?>">
  <?php foreach ($tabs as $k => $n): ?><a href="/assistant/memory?tab=<?= $k ?>"<?= $k === $tab ? ' aria-current="page"' : '' ?> data-nav-no-ret><?= te('assistant.memory.tab.' . $k) ?> <small><?= $num($n) ?></small></a><?php endforeach; ?>
</nav>

<?php if ($facts === []): ?>
  <p class="muted"><?= te('assistant.memory.empty.' . $tab) ?></p>
<?php else:
  $groups = [];
  foreach ($facts as $f) {
      $groups[$tab !== 'old' && (int)$f['conflict_id'] > 0 ? '!' : $f['topic']][] = $f;
  }
  if (isset($groups['!'])) {
      $groups = ['!' => $groups['!']] + $groups; // contradictions first: only the owner can settle them
  } ?>
  <div class="amem-bar">
    <label><input type="checkbox" data-all="all"> <?= te('assistant.memory.all') ?></label>
    <span id="amem-picked"></span>
    <?php if ($tab !== 'active'): ?><button type="button" class="btn-primary" data-bulk="active" disabled><?= te('assistant.memory.accept') ?></button><?php endif; ?>
    <?php if ($tab !== 'old'): ?><button type="button" class="btn-secondary" data-bulk="rejected" disabled><?= te('assistant.memory.reject') ?></button><?php endif; ?>
    <?php if ($tab === 'old'): ?><button type="button" class="btn-secondary" data-bulk="delete" disabled><?= te('assistant.memory.delete') ?></button><?php endif; ?>
  </div>
  <?php foreach ($groups as $topic => $rows): ?>
    <section class="amem-group">
      <h2><label><input type="checkbox" data-all="group"> <?= e($topic === '!' ? t('assistant.memory.conflicts') : ($topics[$topic] ?? $topic)) ?></label> <small><?= count($rows) ?></small></h2>
      <ul><?php foreach ($rows as $f) { $row($f); } ?></ul>
    </section>
  <?php endforeach; ?>
<?php endif; ?>

<div class="page-actions"><button type="button" class="btn-secondary" data-mem="new"><?= te('assistant.memory.add') ?></button></div>

<h2><?= te('assistant.memory.sources') ?></h2>
<?php if ($notes > 0): ?>
  <p class="aimport-lede"><?= te('assistant.memory.notes', ['n' => $notes]) ?></p>
  <div class="page-actions"><?php $model('amem-notes-model'); ?> <button type="button" class="btn-primary" data-read="notes"><?= te('assistant.memory.read') ?></button></div>
<?php endif; ?>
<details class="amem-src">
  <summary><?= te('assistant.memory.paste') ?></summary>
  <form id="amem-paste">
    <p class="muted"><?= te('assistant.memory.paste_hint') ?></p>
    <textarea name="text" rows="8" required></textarea>
    <div class="page-actions"><label><?= te('assistant.memory.paste_date') ?> <input type="date" name="date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>"></label>
      <button type="submit" class="btn-primary"><?= te('core.common.save') ?></button></div>
  </form>
</details>
<?php if ($chats !== []): ?>
<details class="amem-src" id="amem-chats">
  <summary><?= te('assistant.memory.chats') ?></summary>
  <p class="muted"><?= te('assistant.memory.chats_hint') ?></p>
  <?php foreach ([0 => t('assistant.memory.no_project')] + $projects as $pid => $name): if (!isset($byProject[$pid])) { continue; } $unread = array_filter($byProject[$pid], static fn (array $c): bool => $c['unread']); ?>
    <details class="amem-project">
      <summary><input type="checkbox" data-project aria-label="<?= e($name) ?>"> <?= e($name) ?> <small><?= te('assistant.memory.chats_n', ['n' => $num(count($unread)), 'total' => $num(count($byProject[$pid]))]) ?></small></summary>
      <?php foreach ($byProject[$pid] as $c): ?>
        <label><input type="checkbox" data-chat value="<?= $c['id'] ?>"<?= $c['unread'] ? '' : ' data-read-before' ?>> <span><?= e($c['title']) ?></span> <small><?= date('d.m.Y', $c['dt']) ?><?= $c['unread'] ? '' : ' · ' . te('assistant.memory.was_read') ?></small></label>
      <?php endforeach; ?>
    </details>
  <?php endforeach; ?>
  <div class="amem-bar">
    <?php $model('amem-model'); ?>
    <span id="amem-estimate"><?= te('assistant.memory.js.none') ?></span>
    <button type="button" class="btn-primary" data-read="trial" disabled><?= te('assistant.memory.trial', ['n' => MemFactsJob::TRIAL]) ?></button>
    <button type="button" class="btn-secondary" data-read="all" disabled><?= te('assistant.memory.read_all') ?></button>
  </div>
</details>
<?php endif; ?>

<dialog class="achats-dialog" id="amem-dialog">
  <form method="dialog">
    <label><span><?= te('assistant.memory.statement') ?></span><textarea name="statement" rows="4" maxlength="600" required></textarea></label>
    <label><span><?= te('assistant.memory.topic') ?></span><select name="topic"><?php foreach ($topics as $k => $v): ?><option value="<?= e($k) ?>"><?= e($v) ?></option><?php endforeach; ?></select></label>
    <div class="achats-row"><button class="btn-primary" value="ok"><?= te('core.common.save') ?></button> <button class="btn-secondary" value="" formnovalidate><?= te('core.common.cancel') ?></button></div>
  </form>
</dialog>
<?= View::capture('_longjob_panel', ['longjobId' => 'amem', 'longjobTitle' => t('assistant.memory.reading'), 'longjobDualBars' => false, 'longjobShowBytes' => false], 'core') ?>
</div>
