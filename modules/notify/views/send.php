<?php
declare(strict_types=1);
/** @var string $message */
/** @var string $error */
/** @var list<array<string,mixed>> $results */
/** @var string $to client|staff|chat */
/** @var string $person picked recipient, '' = not picked */
/** @var array<string,int> $recipient */
/** @var list<array{channel:string,ok:bool,why:string,address:string}> $options */
/** @var array<string,string> $staff */
/** @var array<string,string> $chats */
/** @var string $q */
/** @var array<string,string> $found */
/** @var array<string,mixed> $draft */
$tabs = NotifyPick::canSearchClients() ? ['client', 'staff', 'chat'] : ['staff', 'chat'];
$open = array_values(array_filter($options, static fn ($o) => $o['ok']));
$picked = array_map('strval', (array)($draft['channels'] ?? ($open !== [] ? [$open[0]['channel']] : [])));
?>
<section class="page-head">
  <p class="lede"><?= te('notify.send.lede') ?></p>
</section>

<?php if ($message !== ''): ?><div class="flash flash-ok"><?= e($message) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="flash flash-warn"><?= e($error) ?></div><?php endif; ?>
<?php if ($results !== []): $dry = false; require base_path('modules/notify/views/_results.php'); endif; ?>

<nav class="notify-tabs" aria-label="<?= te('notify.send.sec.recipient') ?>">
  <?php foreach ($tabs as $tab): ?>
    <a href="/notify/send?to=<?= e($tab) ?>"<?= $to === $tab ? ' class="is-active" aria-current="page"' : '' ?>><?= te('notify.send.to.' . $tab) ?></a>
  <?php endforeach; ?>
</nav>

<?php if ($person === ''): ?>
  <?php if ($to === 'client'): ?>
    <form method="get" class="filters">
      <input type="hidden" name="to" value="client">
      <label><?= te('notify.send.find_client') ?>
        <input type="search" name="q" value="<?= e($q) ?>" minlength="2" required autofocus autocomplete="off">
      </label>
      <button type="submit" class="btn-secondary"><?= te('notify.send.find') ?></button>
    </form>
    <?php if ($found !== []): ?>
      <ul class="nf-results">
        <?php foreach ($found as $cid => $label): ?>
          <li><a href="/notify/send?client_id=<?= (int)$cid ?>"><?= e($label) ?></a></li>
        <?php endforeach; ?>
      </ul>
    <?php elseif ($q !== ''): ?>
      <p class="muted"><?= te('notify.send.not_found') ?></p>
    <?php endif; ?>
  <?php elseif ($to === 'chat' && $chats === []): ?>
    <p class="muted"><?= te('notify.form.no_chats') ?> <a href="/bots/chats"><?= te('notify.form.chats_link') ?></a></p>
  <?php else: ?>
    <form method="get" class="filters">
      <label><?= te('notify.send.to.' . $to) ?>
        <select name="<?= $to === 'staff' ? 'user_id' : 'bot_chat_id' ?>" required onchange="if (this.value) this.form.submit()">
          <option value=""><?= te('notify.form.pick') ?></option>
          <?php foreach ($to === 'staff' ? $staff : $chats as $v => $label): ?>
            <option value="<?= e(ltrim((string)$v, '#')) ?>"><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <button type="submit" class="btn-secondary"><?= te('notify.form.next') ?></button>
    </form>
  <?php endif; ?>
<?php else: ?>
  <form method="post" class="form-grid nf-send">
    <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
    <?php foreach ($recipient as $k => $v): if ($v > 0): ?>
      <input type="hidden" name="<?= e($k) ?>" value="<?= (int)$v ?>">
    <?php endif; endforeach; ?>
    <p><strong><?= e($person) ?></strong> <a class="btn-ghost btn-sm" href="/notify/send?to=<?= e($to) ?>"><?= te('notify.send.change') ?></a></p>
    <?php if ($to === 'chat'): ?>
      <input type="hidden" name="channels[]" value="bot">
    <?php else: ?>
      <fieldset class="notify-channels">
        <legend><?= te('notify.send.channels') ?></legend>
        <?php foreach ($options as $o): ?>
          <label class="check"><input type="checkbox" name="channels[]" value="<?= e($o['channel']) ?>"<?= $o['ok'] ? (in_array($o['channel'], $picked, true) ? ' checked' : '') : ' disabled' ?>>
            <?= e(NotifyText::channel($o['channel'])) ?><?php if ($o['address'] !== '' || $o['why'] !== ''): ?> <span class="muted"><?= e($o['why'] !== '' ? $o['why'] : $o['address']) ?></span><?php endif; ?></label>
        <?php endforeach; ?>
      </fieldset>
    <?php endif; ?>
    <?php if ($open === []): ?>
      <div class="flash flash-warn"><?= te('notify.send.unreachable') ?></div>
    <?php else: ?>
      <?php if (in_array('email', array_column($open, 'channel'), true)): ?>
        <label class="nf-subject"><?= te('notify.send.subject') ?>
          <input type="text" name="subject" value="<?= e((string)($draft['subject'] ?? '')) ?>" autocomplete="off">
        </label>
      <?php endif; ?>
      <label><?= te('notify.send.text') ?>
        <textarea name="text" rows="5" required><?= e((string)($draft['text'] ?? '')) ?></textarea>
      </label>
      <div class="page-actions">
        <button type="submit" class="btn-primary"><?= te('notify.send.submit') ?></button>
      </div>
    <?php endif; ?>
  </form>
<?php endif; ?>
