<?php
declare(strict_types=1);
/**
 * One recipient: who, then only the fields that choice needs.
 *
 * @var string $prefix field name prefix
 * @var array<string,mixed> $t stored or unfinished target
 * @var array<string,mixed> $def event
 * @var bool $question
 * @var string $del refresh value that removes the row, '' = cannot be removed
 */
$kind = (string)($t['kind'] ?? '');
$who = $kind === 'subject' ? 'subject:' . (string)($t['subject'] ?? '') : $kind;
$subjects = $def['subjects'];
if ($kind === 'subject' && !in_array((string)$t['subject'], $subjects, true)) {
    $subjects[] = (string)$t['subject'];
}
$options = static function (array $list, string $cur): string {
    $html = '';
    foreach ($list as $v => $label) {
        $html .= '<option value="' . e((string)$v) . '"' . ((string)$v === $cur ? ' selected' : '') . '>' . e((string)$label) . '</option>';
    }
    return $html;
};
$delivery = NotifyRuleForm::deliveryOf($t);
$channels = array_values((array)($t['channels'] ?? ['bot']));
$available = array_merge(
    ModuleManager::isEnabled('bots') ? ['telegram', 'max'] : [],
    ModuleManager::isEnabled('sms') ? ['sms'] : [],
    ModuleManager::isEnabled('mail') ? ['email'] : []
);
$available = array_values(array_unique(array_merge($available, array_diff($channels, ['bot', 'inapp']))));
?>
<div class="nf-row">
  <div class="nf-line">
    <label><?= te('notify.form.who') ?>
      <select name="<?= e($prefix) ?>[who]" data-nf-refresh>
        <?php foreach ($subjects as $s): ?>
          <option value="subject:<?= e($s) ?>"<?= $who === 'subject:' . $s ? ' selected' : '' ?>><?= e(NotifyText::subject($s)) ?></option>
        <?php endforeach; ?>
        <?php foreach (['chat', 'staff', 'on_shift', 'role', 'flag'] as $k): ?>
          <option value="<?= e($k) ?>"<?= $who === $k ? ' selected' : '' ?>><?= te('notify.who.pick.' . $k) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <?php if ($kind === 'chat'):
        $chats = NotifyPick::chats();
        $cur = NotifyPick::chatValue($t);
        if ($cur !== '' && !isset($chats[$cur])) {
            $chats[$cur] = NotifyPick::chatName($t);
        }
    ?>
      <label><?= te('notify.form.chat') ?>
        <select name="<?= e($prefix) ?>[chat]">
          <option value=""><?= te('notify.form.pick') ?></option>
          <?= $options($chats, $cur) ?>
        </select>
      </label>
      <input type="hidden" name="<?= e($prefix) ?>[platform]" value="<?= e((string)($t['platform'] ?? '')) ?>">
    <?php elseif ($kind === 'role' || $kind === 'on_shift'):
        $cur = (int)($t['status_id'] ?? 0);
    ?>
      <label><?= te('notify.form.role') ?>
        <select name="<?= e($prefix) ?>[<?= $kind === 'role' ? 'role' : 'shift_role' ?>]">
          <option value="0"><?= $kind === 'role' ? te('notify.form.pick') : te('notify.form.any_role') ?></option>
          <?= $options(NotifyPick::roles($cur), (string)$cur) ?>
        </select>
      </label>
    <?php elseif ($kind === 'flag'): ?>
      <label><?= te('notify.form.flag') ?>
        <select name="<?= e($prefix) ?>[flag]">
          <option value=""><?= te('notify.form.pick') ?></option>
          <?= $options(NotifyPick::flags((string)($t['flag'] ?? '')), (string)($t['flag'] ?? '')) ?>
        </select>
      </label>
    <?php endif; ?>
    <?php if ($del !== ''): ?>
      <button class="btn-ghost btn-sm" type="submit" name="refresh" value="<?= e($del) ?>" formnovalidate><?= te('notify.form.remove') ?></button>
    <?php endif; ?>
  </div>

  <?php if ($kind === 'chat' && $chats === []): ?>
    <p class="muted"><?= te('notify.form.no_chats') ?> <a href="/bots/chats"><?= te('notify.form.chats_link') ?></a></p>
  <?php endif; ?>
  <?php if ($kind === 'staff'):
      $ids = array_map('strval', (array)($t['user_ids'] ?? []));
  ?>
    <div class="check-grid nf-tall" data-nf-filter="<?= te('notify.form.search') ?>">
      <?php foreach (NotifyPick::staff($ids) as $sid => $name): ?>
        <label class="check"><input type="checkbox" name="<?= e($prefix) ?>[staff][]" value="<?= e((string)$sid) ?>"<?= in_array((string)$sid, $ids, true) ? ' checked' : '' ?>> <?= e($name) ?></label>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <?php if ($kind !== 'chat' && $kind !== ''): ?>
    <label><?= te('notify.form.delivery') ?>
        <select name="<?= e($prefix) ?>[delivery]" data-nf-refresh>
          <?php foreach (array_unique(array_merge(NotifyRuleForm::DELIVERY, [$delivery])) as $d): ?>
            <option value="<?= e($d) ?>"<?= $delivery === $d ? ' selected' : '' ?>><?= te('notify.delivery.' . $d) ?></option>
          <?php endforeach; ?>
        </select>
    </label>
    <?php if ($delivery === 'turn'): ?>
    <div class="nf-line">
      <?php
          $steps = array_values(array_intersect($channels, $available));
          $names = array_combine($available, array_map([NotifyText::class, 'channel'], $available));
          for ($i = 0, $n = min(count($available), count($steps) + 1); $i < $n; $i++):
      ?>
        <label class="nf-steps"><?= te('notify.form.step', ['n' => (string)($i + 1)]) ?>
          <select name="<?= e($prefix) ?>[channels][]" data-nf-refresh>
            <option value="">—</option>
            <?= $options($names, (string)($steps[$i] ?? '')) ?>
          </select>
        </label>
      <?php endfor; ?>
    </div>
    <?php endif; ?>
    <?php if ($delivery === 'all' || $delivery === 'first'): ?>
      <div class="nf-checks">
        <?php foreach ($available as $ch): ?>
          <label class="check"><input type="checkbox" name="<?= e($prefix) ?>[channels][]" value="<?= e($ch) ?>"<?= in_array($ch, $channels, true) || (in_array('bot', $channels, true) && in_array($ch, ['telegram', 'max'], true)) ? ' checked' : '' ?>> <?= e(NotifyText::channel($ch)) ?></label>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <p class="muted"><?= te('notify.delivery.' . $delivery . '.hint', [
        'wait' => NotifyText::duration(NotifyConfig::cascadeWaitSec()),
        'answer' => NotifyText::duration(NotifyConfig::answerWaitSec()),
    ]) ?><?php if ($delivery === 'turn' && $question): ?> <?= te('notify.delivery.turn.hint_question', ['answer' => NotifyText::duration(NotifyConfig::answerWaitSec())]) ?><?php endif; ?></p>
  <?php endif; ?>
</div>
