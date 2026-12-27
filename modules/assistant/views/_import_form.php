<?php
declare(strict_types=1);
/** Contacts and names of projects: before the import and, for what is still undecided, after it. */
/** @var array<string,array{card:string,export:string}> $profile */
/** @var array<string,array<string,mixed>> $cards projects of the export */
/** @var array<string,string> $names */
/** @var callable $num */
/** @var callable $day */
?>
<?php if ($profile !== []): ?>
  <h2><?= te('assistant.import.profile') ?></h2>
  <p class="muted"><?= te('assistant.import.profile_hint') ?></p>
  <?php foreach ($profile as $k => $v): ?>
    <fieldset class="aimport-choice"><legend><?= te('assistant.import.p.' . $k) ?></legend>
      <?php foreach (['card', 'export'] as $src): if ($v[$src] === '') { continue; } ?>
        <label><input type="radio" name="profile[<?= e($k) ?>]" value="<?= $src ?>"<?= $src === 'card' ? ' checked' : '' ?>> <?= e($k === 'bday' ? date('d.m.Y', (int)strtotime($v[$src])) : $v[$src]) ?> <small><?= te('assistant.import.src.' . $src) ?></small></label>
      <?php endforeach; ?>
      <?php if ($v['card'] === ''): ?><label><input type="radio" name="profile[<?= e($k) ?>]" value="card" checked> <?= te('assistant.import.p_empty') ?></label><?php endif; ?>
    </fieldset>
  <?php endforeach; ?>
<?php endif; ?>

<?php if ($cards !== []): ?>
  <h2><?= te('assistant.import.projects', ['n' => count($cards)]) ?></h2>
  <p class="muted"><?= te('assistant.import.projects_hint') ?></p>
  <div class="aimport-projects">
    <?php foreach ($cards as $ext => $p): ?>
      <section>
        <label><span class="sr-only"><?= te('assistant.chats.project.name') ?></span>
          <input name="names[<?= e((string)$ext) ?>]" maxlength="190" autocomplete="off" value="<?= e((string)($names[$ext] ?? '')) ?>" placeholder="<?= te('assistant.import.project_ph') ?>"></label>
        <small><?= te('assistant.import.project_meta', ['n' => $num($p['chats']), 'from' => $day($p['first']), 'to' => $day($p['last'])]) ?></small>
        <ul><?php foreach ($p['titles'] as $title): ?><li><?= e($title) ?></li><?php endforeach; ?></ul>
        <?php if ($p['files'] !== []): ?><p class="aimport-names"><?= te('assistant.import.project_files') ?>: <?= e(implode(', ', $p['files'])) ?></p><?php endif; ?>
      </section>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
