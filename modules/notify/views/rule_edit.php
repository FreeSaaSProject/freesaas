<?php
declare(strict_types=1);
/**
 * Only the fields that matter for the current choices. A choice that changes them posts `refresh`
 * and the page is rendered again without saving (assets/js/notify.js does it in place).
 *
 * @var array<string,mixed> $rule
 * @var array<string,mixed>|null $def
 * @var array<string,array<string,string>> $events
 * @var array<int,string> $templates
 * @var string $error
 */
$id = (int)$rule['id'];
$question = (string)$rule['kind'] === 'confirm';
$stages = $def !== null ? array_values((array)$rule['stages']) : [];
$timing = (string)($def['timing'] ?? '');
$units = static function (string $name, int $sec, int $min = 0): string {
    [$n, $unit] = NotifyText::split($sec);
    $html = '<input type="number" name="' . e($name) . ']" min="' . $min . '" max="999" value="' . $n . '">'
        . '<select name="' . e($name) . '_unit]" aria-label="' . te('notify.unit.label') . '">';
    foreach (array_keys(NotifyRuleForm::UNITS) as $u) {
        $html .= '<option value="' . $u . '"' . ($u === $unit ? ' selected' : '') . '>' . te('notify.unit.' . $u) . '</option>';
    }
    return $html . '</select>';
};
$row = static fn (string $prefix, array $t, bool $question, string $del): string => View::capture(
    '_who_row',
    compact('prefix', 't', 'question', 'del') + ['def' => $def],
    'notify'
);
$checks = static function (string $name, array $list, array $picked): string {
    $picked = array_map('strval', $picked);
    // Long lists show picked values first; values the list no longer has are kept.
    $rows = [];
    foreach (count($list) > 12 ? $picked : array_diff($picked, array_map('strval', array_keys($list))) as $v) {
        $rows[$v] = $list[$v] ?? '#' . $v;
    }
    $rows += $list;
    $html = '<div class="check-grid nf-tall" data-nf-filter="' . te('notify.form.search') . '">';
    foreach ($rows as $v => $label) {
        $html .= '<label class="check"><input type="checkbox" name="' . e($name) . '[]" value="' . e((string)$v) . '"'
            . (in_array((string)$v, $picked, true) ? ' checked' : '') . '> ' . e((string)$label) . '</label>';
    }
    return $html . '</div>';
};
?>
<form method="post" class="form-grid nf-form" id="notify-rule-form" data-nf-form novalidate>
  <?= class_exists('Csrf', false) ? Csrf::field() : '' ?>
  <button class="visually-hidden" type="submit" name="refresh" value="1" tabindex="-1" aria-hidden="true"></button>
  <input type="hidden" name="form" value="1">
  <input type="hidden" name="event_was" value="<?= e((string)$rule['event']) ?>">
  <?php if ($error !== ''): ?><div class="flash flash-warn" role="alert"><?= e($error) ?></div><?php endif; ?>

  <?php if ($def !== null): ?>
  <section class="nf-summary" data-nf-summary aria-live="polite">
    <h2><?= te('notify.form.summary') ?></h2>
    <?php $lines = NotifyText::describe($rule); require base_path('modules/notify/views/_rule_summary.php'); ?>
  </section>
  <?php endif; ?>

  <section class="nf-step">
    <h2><?= te('notify.form.sec.when') ?></h2>
    <label><?= te('notify.form.event') ?>
      <select name="event" data-nf-refresh>
        <option value=""><?= te('notify.form.pick') ?></option>
        <?php foreach ($events as $group => $list): ?>
          <optgroup label="<?= e($group) ?>">
            <?php foreach ($list as $eid => $label): ?>
              <option value="<?= e($eid) ?>"<?= (string)$rule['event'] === $eid ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
          </optgroup>
        <?php endforeach; ?>
      </select>
    </label>
    <?php if ($def === null): ?>
      <p class="muted"><?= te('notify.form.event_hint') ?></p>
    <?php elseif ($timing === ''): ?>
      <p class="muted"><?= te('notify.form.at_once') ?></p>
    <?php else: ?>
      <?php foreach ($stages as $i => $s): ?>
        <div class="nf-line">
          <span class="nf-duration"><?= $units('stages[' . $i . '][offset', (int)$s['offset_sec']) ?></span>
          <span><?= te('notify.form.' . $timing) ?></span>
          <?php if (count($stages) > 1): ?>
            <button class="btn-ghost btn-sm" type="submit" name="refresh" value="del_stage:<?= $i ?>"><?= te('notify.form.remove') ?></button>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
      <button class="btn-ghost btn-sm nf-add" type="submit" name="refresh" value="add_stage"><?= te('notify.form.add_time') ?></button>
    <?php endif; ?>
  </section>

  <?php if ($def !== null): ?>
  <section class="nf-step">
    <h2><?= te('notify.form.sec.who') ?></h2>
    <?php foreach (array_values((array)$rule['targets']) as $i => $t): ?>
      <?= $row('targets[' . $i . ']', $t, $question, count($rule['targets']) > 1 ? 'del_target:' . $i : '') ?>
    <?php endforeach; ?>
    <button class="btn-ghost btn-sm nf-add" type="submit" name="refresh" value="add_target"><?= te('notify.form.add_who') ?></button>
  </section>

  <section class="nf-step">
    <h2><?= te('notify.form.sec.what') ?></h2>
    <?php if ($def['outcomes'] !== []): ?>
      <div class="nf-checks" role="radiogroup" aria-label="<?= te('notify.form.sec.what') ?>">
        <label class="check"><input type="radio" name="kind" value="notify" data-nf-refresh<?= $question ? '' : ' checked' ?>> <?= te('notify.form.kind.notify') ?></label>
        <label class="check"><input type="radio" name="kind" value="confirm" data-nf-refresh<?= $question ? ' checked' : '' ?>> <?= te('notify.form.kind.confirm') ?></label>
      </div>
    <?php endif; ?>
    <?php $library = (int)$rule['template_id'] > 0; ?>
    <?php if ($templates !== [] || $library): ?>
      <div class="nf-checks" role="radiogroup" aria-label="<?= te('notify.form.text_source') ?>">
        <label class="check"><input type="radio" name="text_source" value="own" data-nf-refresh<?= $library ? '' : ' checked' ?>> <?= te('notify.form.text_own') ?></label>
        <label class="check"><input type="radio" name="text_source" value="library" data-nf-refresh<?= $library ? ' checked' : '' ?>> <?= te('notify.form.text_library') ?></label>
      </div>
    <?php endif; ?>
    <?php if ($library): ?>
      <label><?= te('notify.rule.template_id') ?>
        <select name="template_id" data-nf-refresh>
          <?php foreach ($templates as $tid => $tname): ?>
            <option value="<?= (int)$tid ?>"<?= (int)$rule['template_id'] === (int)$tid ? ' selected' : '' ?>><?= e($tname) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <input type="hidden" name="template" value="<?= e((string)$rule['template']) ?>">
    <?php else: ?>
      <?php if ($templates !== []): ?><input type="hidden" name="template_id" value="<?= (int)array_key_first($templates) ?>"><?php endif; ?>
      <label><?= te('notify.form.text') ?>
        <textarea name="template" rows="4" data-nf-text placeholder="<?= te('notify.form.text_empty') ?>"><?= e((string)$rule['template']) ?></textarea>
      </label>
      <div class="nf-vars" aria-label="<?= te('notify.form.vars') ?>">
        <span class="muted"><?= te('notify.form.vars') ?></span>
        <?php foreach ($def['vars'] as $v): ?>
          <button class="btn-ghost btn-sm" type="button" data-nf-var="{<?= e($v) ?>}"><?= e(NotifyText::variable($v)) ?></button>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <div data-nf-summary>
      <span class="muted"><?= te('notify.form.preview') ?></span>
      <pre class="notify-pre"><?= e(NotifyText::sample($rule)) ?></pre>
    </div>
  </section>

  <?php if ($question || $timing !== ''): ?>
    <?php if ($question): ?>
    <section class="nf-step">
      <h2><?= te('notify.form.sec.silence') ?></h2>
    <?php endif; ?>
    <?php foreach ($stages as $i => $s): $p = 'stages[' . $i . ']'; ?>
      <input type="hidden" name="<?= e($p) ?>[key]" value="<?= e((string)$s['key']) ?>">
      <?php if (!$question): continue; endif; ?>
      <div class="nf-row">
        <?php if (count($stages) > 1): ?>
          <strong><?= e(NotifyText::duration((int)$s['offset_sec'])) ?> <?= te('notify.form.' . $timing) ?></strong>
        <?php endif; ?>
        <?php $repeat = max(0, (int)$s['max_attempts'] - 1); ?>
        <div class="nf-line">
          <label><?= te('notify.form.repeat') ?>
            <select name="<?= e($p) ?>[repeat]" data-nf-refresh>
              <?php for ($n = 0; $n <= max(5, $repeat); $n++): ?>
                <option value="<?= $n ?>"<?= $repeat === $n ? ' selected' : '' ?>><?= $n === 0 ? te('notify.form.repeat_no') : te('notify.form.repeat_n', ['n' => (string)$n]) ?></option>
              <?php endfor; ?>
            </select>
          </label>
          <?php if ($repeat > 0): ?>
            <div class="nf-field"><span><?= te('notify.form.retry') ?></span><span class="nf-duration"><?= $units($p . '[retry', (int)$s['retry_sec'] > 0 ? (int)$s['retry_sec'] : 3600, 1) ?></span></div>
          <?php endif; ?>
          <div class="nf-field"><span><?= te('notify.form.expire') ?></span><span class="nf-duration"><?= $units($p . '[expire', (int)$s['expire_sec'], 1) ?></span></div>
        </div>
        <p class="muted"><?= te(empty($s['escalate']) ? 'notify.form.silence_none' : 'notify.form.silence_tell') ?></p>
        <?php foreach (array_values((array)$s['escalate']) as $j => $t): ?>
          <?= $row($p . '[escalate][' . $j . ']', $t, false, 'del_escalate:' . $i . ':' . $j) ?>
        <?php endforeach; ?>
        <button class="btn-ghost btn-sm nf-add" type="submit" name="refresh" value="add_escalate:<?= $i ?>"><?= te('notify.form.add_escalate') ?></button>
        <?php if (count($stages) > 1 || trim((string)$s['template']) !== ''): ?>
          <label><?= te('notify.form.stage_text') ?>
            <textarea name="<?= e($p) ?>[template]" rows="2"><?= e((string)$s['template']) ?></textarea>
          </label>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
    <?php if ($question): ?></section><?php endif; ?>
  <?php endif; ?>

  <?php
  $fields = [];
  $labels = [];
  foreach ($def['fields'] as $f) {
      $fields[(string)$f['id']] = $f;
      if (!NotifyRuleForm::isMatchField($def, (string)$f['id'])) {
          $labels[(string)$f['id']] = NotifyText::field($f);
      }
  }
  $goods = isset($fields['goods']);
  $match = (array)$rule['match'];
  $conditions = array_values((array)$rule['conditions']);
  $limited = $conditions !== [] || !empty($match['goods']) || !empty($match['types']);
  ?>
  <?php if ($fields !== []): ?>
  <details class="nf-step" data-nf-details="only"<?= $limited ? ' open' : '' ?>>
    <summary><?= te('notify.form.sec.only') ?></summary>
    <p class="muted"><?= te('notify.form.only_hint') ?></p>
    <?php foreach ($goods ? ['goods' => 'goods', 'types' => 'procedure_type'] : [] as $k => $fid):
        if (!isset($fields[$fid])) {
            continue;
        }
        $picked = array_filter(array_map('intval', (array)($match[$k] ?? [])));
    ?>
      <details class="nf-row" data-nf-details="<?= e($k) ?>"<?= $picked !== [] ? ' open' : '' ?>>
        <summary><?= e(NotifyText::field($fields[$fid])) ?></summary>
        <?= $checks('match_' . $k, NotifyCatalog::fieldOptions($fields[$fid]), $picked) ?>
      </details>
    <?php endforeach; ?>
    <?php foreach ($conditions as $i => $c):
        $f = $fields[(string)$c['field']] ?? null;
        if ($f === null) {
            continue;
        }
        $p = 'conditions[' . $i . ']';
        $opts = NotifyCatalog::fieldOptions($f);
        $values = array_map('strval', (array)$c['value']);
        $op = ['in' => 'eq', 'nin' => 'neq'][(string)$c['op']] ?? (string)$c['op'];
        // Lists are entered as several values of "is" / "is not".
        $ops = array_values(array_unique(array_map(static fn ($o) => ['in' => 'eq', 'nin' => 'neq'][$o] ?? $o, $f['op'])));
        $many = in_array(['eq' => 'in', 'neq' => 'nin'][$op] ?? '', $f['op'], true);
    ?>
      <div class="nf-row">
        <input type="hidden" name="<?= e($p) ?>[field_was]" value="<?= e((string)$f['id']) ?>">
        <div class="nf-line">
          <label><?= te('notify.form.cond_field') ?>
            <select name="<?= e($p) ?>[field]" data-nf-refresh>
              <?php foreach ($labels + [(string)$f['id'] => NotifyText::field($f)] as $fid => $label): ?>
                <option value="<?= e((string)$fid) ?>"<?= (string)$f['id'] === (string)$fid ? ' selected' : '' ?>><?= e($label) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <?php if (count($ops) > 1): ?>
            <label><?= te('notify.form.cond_op') ?>
              <select name="<?= e($p) ?>[op]" data-nf-refresh>
                <?php foreach ($ops as $o): ?>
                  <option value="<?= e($o) ?>"<?= $op === $o ? ' selected' : '' ?>><?= te('notify.op.' . $o) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
          <?php else: ?>
            <input type="hidden" name="<?= e($p) ?>[op]" value="<?= e($op) ?>">
          <?php endif; ?>
          <?php if ($opts === [] || !$many): ?>
            <label><?= te('notify.form.cond_value') ?>
              <?php if ($opts !== []): ?>
                <select name="<?= e($p) ?>[value]">
                  <option value=""><?= te('notify.form.pick') ?></option>
                  <?php foreach ($opts + array_combine($values, $values) as $v => $label): if ((string)$v === '') { continue; } ?>
                    <option value="<?= e((string)$v) ?>"<?= in_array((string)$v, $values, true) ? ' selected' : '' ?>><?= e((string)$label) ?></option>
                  <?php endforeach; ?>
                </select>
              <?php elseif (count($values) > 1): ?>
                <?php foreach ($values as $v): ?><input type="text" name="<?= e($p) ?>[value][]" value="<?= e($v) ?>"><?php endforeach; ?>
              <?php else: ?>
                <input type="<?= $f['type'] === 'number' ? 'number' : 'text' ?>"<?= $f['type'] === 'number' ? ' step="any"' : '' ?> name="<?= e($p) ?>[value]" value="<?= e($values[0] ?? '') ?>" autocomplete="off">
              <?php endif; ?>
            </label>
          <?php endif; ?>
          <button class="btn-ghost btn-sm" type="submit" name="refresh" value="del_condition:<?= $i ?>"><?= te('notify.form.remove') ?></button>
        </div>
        <?php if ($opts !== [] && $many): ?>
          <?= $checks($p . '[value]', $opts, array_filter($values, static fn ($v) => $v !== '')) ?>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
    <?php if ($labels !== []): ?>
      <button class="btn-ghost btn-sm nf-add" type="submit" name="refresh" value="add_condition"><?= te('notify.form.add_condition') ?></button>
    <?php endif; ?>
  </details>
  <?php endif; ?>

  <?php $quiet = (string)$rule['quiet_from'] !== '' && (string)$rule['quiet_to'] !== ''; ?>
  <details class="nf-step" data-nf-details="extra"<?= $quiet || !empty($rule['stop_on_match']) ? ' open' : '' ?>>
    <summary><?= te('notify.form.sec.extra') ?></summary>
    <label class="check"><input type="checkbox" name="quiet" value="1" data-nf-refresh<?= $quiet ? ' checked' : '' ?>> <?= te('notify.form.quiet') ?></label>
    <?php if ($quiet): ?>
      <div class="nf-line">
        <label><?= te('notify.form.quiet_from') ?><input type="time" name="quiet_from" value="<?= e((string)$rule['quiet_from']) ?>"></label>
        <label><?= te('notify.form.quiet_to') ?><input type="time" name="quiet_to" value="<?= e((string)$rule['quiet_to']) ?>"></label>
      </div>
    <?php endif; ?>
    <?php if ($def['role'] !== '' || (string)$rule['role'] !== ''): ?>
      <label class="check"><input type="checkbox" name="one_per_visit" value="1"<?= (string)$rule['role'] !== '' ? ' checked' : '' ?>> <?= te('notify.form.one_per_visit') ?></label>
    <?php endif; ?>
    <label class="check"><input type="checkbox" name="stop_on_match" value="1" data-nf-refresh<?= !empty($rule['stop_on_match']) ? ' checked' : '' ?>> <?= te('notify.form.stop') ?></label>
    <?php if (!empty($rule['stop_on_match'])): ?>
      <label><?= te('notify.form.sort') ?><input type="number" name="sort" value="<?= (int)$rule['sort'] ?>"></label>
    <?php endif; ?>
  </details>

  <section class="nf-step">
    <label><?= te('notify.form.name') ?>
      <input type="text" name="name" maxlength="255" value="<?= e((string)$rule['name']) ?>" placeholder="<?= e(NotifyText::autoName($rule)) ?>" autocomplete="off">
    </label>
    <label class="check"><input type="checkbox" name="enabled" value="1"<?= !empty($rule['enabled']) ? ' checked' : '' ?>> <?= te('notify.form.enabled') ?></label>
  </section>
  <?php endif; ?>

  <div class="page-actions">
    <?php if ($def !== null): ?>
      <button class="btn-primary" type="submit"><?= te('core.common.save') ?></button>
    <?php else: ?>
      <noscript><button class="btn-primary" type="submit" name="refresh" value="1"><?= te('notify.form.next') ?></button></noscript>
    <?php endif; ?>
    <a class="btn-ghost" href="/notify/rules"><?= te('core.common.cancel') ?></a>
    <a class="btn-ghost" href="<?= $id > 0 ? '/notify/rules/' . $id . '/edit' : '/notify/rules/new' ?>?view=json"><?= te('notify.json.open') ?></a>
  </div>
</form>
