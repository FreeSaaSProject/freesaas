<?php
declare(strict_types=1);
/** @var int $project_id 0 = about the owner */
/** @var array<string,mixed>|null $project */
/** @var list<array{id:int,name:string,share:float,asleep:bool,isolated:bool}> $list */
/** @var array<int,string> $names */
/** @var array<string,mixed>|null $overview */
/** @var list<array{id:int,dt:int}> $versions */
/** @var int $facts_here */
/** @var int $facts_all */
/** @var bool $egress */
/** @var string $night profile of the night refresh, empty = off */
/** @var array<string,mixed> $last */
/** @var list<array<string,mixed>> $profiles */
$num = static fn ($n): string => number_format((float)$n, 0, ',', "\u{00A0}");
$when = static fn (int $dt): string => date('Y-m-d', $dt) === date('Y-m-d') ? date('H:i', $dt) : date('d.m.Y, H:i', $dt);
$js = [
    'title' => t('assistant.memory.refreshing'), 'starting' => t('core.longjob.starting'), 'badJson' => t('core.longjob.bad_json'), 'doneTitle' => t('core.longjob.done_title'),
    'errorTitle' => t('core.longjob.error_title'), 'cancelledTitle' => t('assistant.import.stopped'), 'ok' => t('core.longjob.ok'),
    'estimate' => t('assistant.memory.js.estimate'), 'free' => t('assistant.memory.js.free'), 'none' => t('assistant.memory.js.none'),
    'confirm' => t('assistant.memory.js.confirm'), 'del' => t('assistant.memory.js.delete'), 'failed' => t('assistant.memory.js.failed'),
    'edit' => t('assistant.memory.edit'), 'exclude' => t('assistant.memory.exclude'), 'restore' => t('assistant.memory.restore'), 'remove' => t('assistant.memory.delete'),
    'own' => t('assistant.memory.own'), 'why' => t('assistant.memory.why'), 'nothing' => t('assistant.memory.nothing'), 'was_read' => t('assistant.memory.was_read'),
    'chats_n' => t('assistant.memory.chats_n'), 'st_rejected' => t('assistant.memory.rejected'), 'st_superseded' => t('assistant.memory.outdated'), 'no_quotes' => t('assistant.memory.no_quotes'),
];
$url = '/assistant/memory' . ($project_id > 0 ? '?p=' . $project_id : '');
$model = static function (string $id, string $chosen = '') use ($profiles): void { ?>
  <label><?= te('assistant.memory.model') ?> <select id="<?= $id ?>">
    <?php foreach ($profiles as $p): ?><option value="<?= e($p['id']) ?>"<?= ($chosen !== '' ? $p['id'] === $chosen : $p['is_default']) ? ' selected' : '' ?>><?= e($p['label'] . ' · ' . t($p['external'] ? 'assistant.memory.external' : 'assistant.memory.local')) ?></option><?php endforeach; ?>
  </select></label>
<?php }; ?>
<div class="aimport amem" id="amem" data-csrf="<?= e(Csrf::token()) ?>" data-project="<?= $project_id ?>" data-i18n="<?= e((string)json_encode($js, JSON_UNESCAPED_UNICODE)) ?>">
<div class="page-head-row"><h1><?= te('assistant.memory.title') ?></h1></div>
<p class="aimport-lede"><?= te('assistant.memory.lede') ?></p>

<div class="amem-cols">
<nav class="amem-nav" aria-label="<?= te('assistant.memory.title') ?>">
  <a href="/assistant/memory"<?= $project_id === 0 ? ' aria-current="page"' : '' ?> data-nav-no-ret><?= te('memory.overview.general') ?></a>
  <?php foreach ($list as $p): ?>
    <a href="/assistant/memory?p=<?= $p['id'] ?>"<?= $p['id'] === $project_id ? ' aria-current="page"' : '' ?> data-nav-no-ret><span><?= e($p['name']) ?></span>
      <small><?= $p['asleep'] ? te('assistant.memory.asleep') : ($p['share'] >= 0.005 ? round($p['share'] * 100) . '%' : '') ?></small></a>
  <?php endforeach; ?>
</nav>

<section class="amem-main">
  <h2><?= $project !== null ? e((string)$project['name']) : te('memory.overview.general') ?></h2>
  <p class="muted amem-meta">
    <?php if ($overview !== null): ?><?= te('assistant.memory.updated', ['when' => $when((int)$overview['dt'])]) ?>.<?php endif; ?>
    <?php foreach ($list as $p): if ($p['id'] === $project_id): ?><?= $p['asleep'] ? te('assistant.memory.asleep_hint') : te('assistant.memory.share_hint', ['n' => round($p['share'] * 100)]) ?><?= $p['isolated'] ? ' ' . te('assistant.memory.isolated_hint') : '' ?><?php endif; endforeach; ?>
  </p>
  <?php if ($last['error'] !== ''): ?><p class="amem-note"><?= te('assistant.memory.stopped', ['when' => $when((int)$last['dt']), 'why' => (string)$last['error']]) ?></p><?php endif; ?>

  <?php if (($overview['lines'] ?? []) === []): ?>
    <p><?= te($facts_all > 0 ? 'assistant.memory.empty.overview' : 'assistant.memory.empty.facts') ?></p>
  <?php else: $section = ''; ?>
    <?php foreach ($overview['lines'] as $l): if ($l['s'] !== $section): $section = $l['s']; ?><h3><?= te('memory.section.' . $section) ?></h3><?php endif; ?>
      <details class="amem-line" data-ids="<?= e(implode(',', $l['f'])) ?>"><summary><?= e($l['text']) ?></summary><div class="amem-facts"></div></details>
    <?php endforeach; ?>
    <p class="muted"><?= te('assistant.memory.line_hint') ?></p>
  <?php endif; ?>

  <div class="page-actions">
    <button type="button" class="btn-primary" data-mem="refresh"<?= $profiles === [] ? ' disabled' : '' ?>><?= te('assistant.memory.refresh') ?></button>
    <button type="button" class="btn-secondary" data-mem="new"><?= te('assistant.memory.add') ?></button>
  </div>

  <?php if (($overview['changes']['added'] ?? []) !== [] && count($versions) > 1 || ($overview['changes']['gone'] ?? []) !== []): ?>
    <details class="amem-src"><summary><?= te('assistant.memory.changes') ?></summary>
      <ul class="amem-diff"><?php foreach (['added' => '+', 'gone' => '−'] as $k => $sign): foreach ($overview['changes'][$k] as $line): ?><li class="is-<?= $k ?>"><b><?= $sign ?></b> <?= e($line) ?></li><?php endforeach; endforeach; ?></ul>
    </details>
  <?php endif; ?>
  <?php if (count($versions) > 1): ?>
    <details class="amem-src"><summary><?= te('assistant.memory.versions') ?></summary>
      <?php foreach (array_slice($versions, 1) as $v): ?><details class="amem-version" data-version="<?= $v['id'] ?>"><summary><?= e($when($v['dt'])) ?></summary><div></div></details><?php endforeach; ?>
    </details>
  <?php endif; ?>

  <details class="amem-src" id="amem-all">
    <summary><?= te('assistant.memory.all_facts') ?> <small><?= $num($facts_all) ?></small></summary>
    <form class="amem-find">
      <input type="search" name="q" placeholder="<?= te('assistant.memory.search') ?>" aria-label="<?= te('assistant.memory.search') ?>">
      <select name="project" aria-label="<?= te('assistant.memory.place') ?>">
        <option value=""><?= te('assistant.memory.everywhere') ?></option>
        <option value="0"><?= te('assistant.memory.place.general') ?></option>
        <?php foreach ($names as $id => $name): ?><option value="<?= $id ?>"<?= $id === $project_id ? ' selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?>
      </select>
      <label><input type="checkbox" name="old" value="1"> <?= te('assistant.memory.old') ?></label>
    </form>
    <div class="amem-facts"></div>
    <button type="button" class="btn-secondary" data-mem="more" hidden><?= te('assistant.memory.more') ?></button>
  </details>

  <h2><?= te('assistant.memory.settings') ?></h2>
  <label class="amem-switch"><input type="checkbox" id="amem-egress"<?= $egress ? ' checked' : '' ?>> <?= te('assistant.memory.egress') ?></label>
  <div class="amem-switch"><label><input type="checkbox" id="amem-night"<?= $night !== '' ? ' checked' : '' ?>> <?= te('assistant.memory.night') ?></label> <?php $model('amem-model', $night); ?></div>
  <?php if ($last['dt'] > 0 && $last['error'] === ''): ?><p class="muted"><?= te('assistant.memory.last', ['when' => $when((int)$last['dt']), 'new' => $num($last['stats']['new']), 'merged' => $num($last['stats']['merged']), 'built' => $num($last['stats']['built']), 'cost' => '$' . number_format((float)$last['cost'], 3)]) ?></p><?php endif; ?>

  <details class="amem-src">
    <summary><?= te('assistant.memory.paste') ?></summary>
    <form id="amem-paste">
      <p class="muted"><?= te('assistant.memory.paste_hint') ?></p>
      <textarea name="text" rows="8" required></textarea>
      <div class="page-actions"><label><?= te('assistant.memory.paste_date') ?> <input type="date" name="date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>"></label>
        <button type="submit" class="btn-primary"><?= te('core.common.save') ?></button></div>
    </form>
  </details>
  <details class="amem-src" id="amem-chats">
    <summary><?= te('assistant.memory.chats') ?></summary>
    <p class="muted"><?= te('assistant.memory.chats_hint') ?></p>
    <div data-list></div>
    <div class="amem-bar">
      <span id="amem-estimate"><?= te('assistant.memory.js.none') ?></span>
      <button type="button" class="btn-primary" data-mem="read" disabled><?= te('assistant.memory.read_all') ?></button>
    </div>
  </details>
</section>
</div>

<dialog class="achats-dialog" id="amem-dialog">
  <form method="dialog">
    <label><span><?= te('assistant.memory.statement') ?></span><textarea name="statement" rows="4" maxlength="600" required></textarea></label>
    <label><span><?= te('assistant.memory.topic') ?></span><select name="topic"><?php foreach (MemFacts::TOPICS as $k): ?><option value="<?= e($k) ?>"><?= te('memory.topic.' . $k) ?></option><?php endforeach; ?></select></label>
    <label><span><?= te('assistant.memory.place') ?></span><select name="project"><option value="0"><?= te('assistant.memory.place.general') ?></option><?php foreach ($names as $id => $name): ?><option value="<?= $id ?>"><?= e($name) ?></option><?php endforeach; ?></select></label>
    <div class="achats-row"><button class="btn-primary" value="ok"><?= te('core.common.save') ?></button> <button class="btn-secondary" value="" formnovalidate><?= te('core.common.cancel') ?></button></div>
  </form>
</dialog>
<?= View::capture('_longjob_panel', ['longjobId' => 'amem', 'longjobTitle' => t('assistant.memory.refreshing'), 'longjobDualBars' => false, 'longjobShowBytes' => false], 'core') ?>
</div>
