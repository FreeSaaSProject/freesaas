<?php
declare(strict_types=1);
/** @var array<string,mixed> $journal */
/** @var array<string,mixed> $period */
/** @var string $area */
$items = is_array($journal['items'] ?? null) ? $journal['items'] : [];
$counts = is_array($journal['counts'] ?? null) ? $journal['counts'] : [];
$total = (int)($journal['total'] ?? 0);
$per = (string)$period['period'];
$qs = static function (array $over) use ($period, $area): string {
    $q = ['tab' => 'changes'];
    if ($period['period'] === 'custom') {
        $q['from'] = (string)$period['label_from'];
        $q['to'] = (string)$period['label_to'];
    } else {
        $q['period'] = (string)$period['period'];
    }
    if ($area !== '') {
        $q['area'] = $area;
    }
    foreach ($over as $k => $v) {
        if ($v === null) {
            unset($q[$k]);
        } else {
            $q[$k] = $v;
        }
    }
    return '/advisor?' . http_build_query($q);
};
$visible = array_slice($items, 0, 3);
$rest = array_slice($items, 3);
$renderItem = static function (array $c): string {
    $html = '<li class="advisor-change">';
    $html .= '<span class="advisor-change-date">' . e(I18n::formatDate((int)$c['ts'], 'date')) . '</span>';
    $html .= '<div class="advisor-change-body"><div class="advisor-change-head"><strong>' . e((string)$c['title']) . '</strong>';
    $html .= '<span class="advisor-tag">' . e(t('advisor.area.' . $c['area'])) . '</span>';
    $html .= '<span class="muted">' . e((string)$c['module_name']) . ((string)$c['version'] !== '' ? ' · v' . e((string)$c['version']) : '') . '</span></div>';
    if ((string)$c['benefit'] !== '') {
        $html .= '<p class="advisor-change-benefit">' . e((string)$c['benefit']) . '</p>';
    }
    if ((string)$c['kind'] === 'module') {
        $html .= '<p class="muted advisor-change-note">' . e(t('advisor.changes.appeared_note')) . '</p>';
    }
    $html .= '</div>';
    if ((string)$c['path'] !== '') {
        $html .= '<a class="advisor-change-open" href="' . e((string)$c['path']) . '" aria-label="' . e(t('advisor.changes.open') . ': ' . (string)$c['title']) . '">&rarr;</a>';
    }
    return $html . '</li>';
};
?>
<section class="advisor-changes">
  <div class="advisor-changes-head">
    <h2><?= te('advisor.changes.title') ?> <span class="advisor-changes-total"><?= (int)count($items) ?></span></h2>
    <nav class="advisor-periods" aria-label="<?= te('advisor.changes.period') ?>">
      <?php foreach (['7' => 'advisor.period.7', '30' => 'advisor.period.30', 'month' => 'advisor.period.month', 'all' => 'advisor.period.all'] as $p => $label): ?>
        <a href="<?= e($qs(['period' => $p, 'from' => null, 'to' => null])) ?>"<?= $per === (string)$p ? ' aria-current="true"' : '' ?>><?= te($label) ?></a>
      <?php endforeach; ?>
    </nav>
  </div>
  <p class="muted">
    <?= $per === 'all'
        ? te('advisor.changes.range_all')
        : te('advisor.changes.range', ['from' => (string)$period['label_from'], 'to' => (string)$period['label_to']]) ?>
  </p>
  <details class="advisor-custom"<?= $per === 'custom' ? ' open' : '' ?>>
    <summary><?= te('advisor.period.custom') ?></summary>
    <form method="get" action="/advisor" class="advisor-custom-form">
      <input type="hidden" name="tab" value="changes">
      <?php if ($area !== ''): ?><input type="hidden" name="area" value="<?= e($area) ?>"><?php endif; ?>
      <label><?= te('advisor.period.from') ?> <input type="date" name="from" value="<?= e((string)$period['label_from']) ?>" required></label>
      <label><?= te('advisor.period.to') ?> <input type="date" name="to" value="<?= e((string)$period['label_to']) ?>" required></label>
      <button type="submit"><?= te('advisor.period.show') ?></button>
    </form>
  </details>

  <nav class="advisor-areas" aria-label="<?= te('advisor.changes.areas') ?>">
    <a href="<?= e($qs(['area' => null])) ?>"<?= $area === '' ? ' aria-current="true"' : '' ?>><?= te('advisor.area.all') ?> <b><?= $total ?></b></a>
    <?php foreach ($counts as $a => $n): ?>
      <a href="<?= e($qs(['area' => $a])) ?>"<?= $area === $a ? ' aria-current="true"' : '' ?>><?= te('advisor.area.' . $a) ?> <b><?= (int)$n ?></b></a>
    <?php endforeach; ?>
  </nav>

  <?php if ($items === []): ?>
    <p class="advisor-empty"><?= te('advisor.changes.empty') ?></p>
  <?php else: ?>
    <ul class="advisor-change-list">
      <?php foreach ($visible as $c): ?><?= $renderItem($c) ?><?php endforeach; ?>
    </ul>
    <?php if ($rest !== []): ?>
      <details class="advisor-fold">
        <summary><?= te('advisor.changes.more', ['n' => (string)count($rest)]) ?></summary>
        <ul class="advisor-change-list">
          <?php foreach ($rest as $c): ?><?= $renderItem($c) ?><?php endforeach; ?>
        </ul>
      </details>
    <?php endif; ?>
  <?php endif; ?>

  <details class="advisor-fold advisor-howto">
    <summary><?= te('advisor.changes.how') ?></summary>
    <p><?= te('advisor.changes.how_text') ?></p>
  </details>
</section>
