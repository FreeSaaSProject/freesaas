<?php
declare(strict_types=1);
/** @var list<array<string,mixed>> $items */
/** @var int $total */
/** @var list<array<string,mixed>> $summary */
/** @var list<array<string,string>> $posture */
/** @var array<int,string> $staffOptions */
/** @var array<int,string> $staffNames */
/** @var list<string> $types */
/** @var string $dateFrom */
/** @var string $dateTo */
/** @var int $userId */
/** @var string $type */
/** @var string $severity */
/** @var bool $tableReady */
/** @var int $retentionDays */
/** @var string $sort */
/** @var string $dir */
/** @var int $page */
/** @var int $perPage */
/** @var bool $showAll */
/** @var array $filters */
$path = '/security';
$showAll = !empty($showAll);
$pager = ListQuery::pager((int)$total, (int)$page, (int)$perPage, $path, $filters + ['sort' => $sort, 'dir' => $dir], $showAll);
$sortQuery = $filters;
$userName = static function (int $uid) use ($staffNames): string {
    if ($uid <= 0) {
        return '—';
    }
    return $staffNames[$uid] ?? ('#' . $uid);
};
$sevLabel = static fn (string $s): string => t('security.sev.' . (in_array($s, ['info', 'warn', 'alert'], true) ? $s : 'info'));
/** Compact "key: value" rendering of the event data (values are facts, never content). */
$brief = static function ($data): string {
    if (!is_array($data) || $data === []) {
        return '';
    }
    $parts = [];
    foreach ($data as $k => $v) {
        if (is_array($v)) {
            $inner = [];
            foreach ($v as $ik => $iv) {
                $inner[] = (is_string($ik) ? $ik . '=' : '') . (is_scalar($iv) ? (string)$iv : '…');
            }
            $v = implode(',', $inner);
        }
        $parts[] = $k . ': ' . (is_scalar($v) || $v === null ? (string)$v : '…');
    }
    return implode(' · ', $parts);
};
?>
<?php if (!$tableReady): ?>
  <p class="muted"><?= te('security.not_ready') ?></p>
<?php endif; ?>

<p class="muted"><?= te('security.intro') ?> <?= e(sprintf(t('security.retention'), $retentionDays)) ?></p>

<?php if ($posture !== []): ?>
<h2 class="security-h2"><?= te('security.posture.title') ?></h2>
<p class="muted"><?= te('security.posture.note') ?></p>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th><?= te('security.posture.col.setting') ?></th>
        <th><?= te('security.posture.col.current') ?></th>
        <th><?= te('security.posture.col.recommended') ?></th>
        <th><?= te('security.posture.col.status') ?></th>
        <th><?= te('security.posture.col.hint') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($posture as $p): ?>
      <tr>
        <td><code><?= e($p['section'] . '.' . $p['key']) ?></code></td>
        <td><?= e($p['current']) ?></td>
        <td><?= e($p['recommended']) ?></td>
        <td><span class="security-badge security-posture-<?= e($p['status']) ?>"><?= te('security.posture.status.' . $p['status']) ?></span></td>
        <td class="muted"><?= te($p['hint']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php if ($summary !== []): ?>
<h2 class="security-h2"><?= te('security.summary.title') ?></h2>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <th><?= te('security.col.type') ?></th>
        <th><?= te('security.col.severity') ?></th>
        <th><?= te('security.summary.col.count') ?></th>
        <th><?= te('security.summary.col.last') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($summary as $s): ?>
      <tr>
        <td><a href="<?= e($path . '?type=' . rawurlencode((string)$s['type'])) ?>"><?= e((string)$s['type']) ?></a></td>
        <td><span class="security-badge security-sev-<?= e((string)$s['severity']) ?>"><?= e($sevLabel((string)$s['severity'])) ?></span></td>
        <td><?= (int)$s['n'] ?></td>
        <td class="muted"><?= e((string)$s['last_at']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<h2 class="security-h2"><?= te('security.journal.title') ?></h2>
<form class="filters" method="get" action="<?= e($path) ?>" data-auto-filter>
  <?= ListQuery::sortHiddenInputs($sort, $dir, (int)$perPage) ?>
  <input type="date" name="date_from" value="<?= e($dateFrom) ?>" title="<?= te('security.filter.date_from') ?>" aria-label="<?= te('security.filter.date_from') ?>">
  <input type="date" name="date_to" value="<?= e($dateTo) ?>" title="<?= te('security.filter.date_to') ?>" aria-label="<?= te('security.filter.date_to') ?>">
  <select name="severity" aria-label="<?= te('security.filter.severity') ?>">
    <option value=""><?= te('security.filter.all_severities') ?></option>
    <?php foreach (['info', 'warn', 'alert'] as $sv): ?>
      <option value="<?= e($sv) ?>"<?= $severity === $sv ? ' selected' : '' ?>><?= e($sevLabel($sv)) ?></option>
    <?php endforeach; ?>
  </select>
  <select name="type" aria-label="<?= te('security.filter.type') ?>">
    <option value=""><?= te('security.filter.all_types') ?></option>
    <?php foreach ($types as $tp): ?>
      <option value="<?= e($tp) ?>"<?= $type === $tp ? ' selected' : '' ?>><?= e($tp) ?></option>
    <?php endforeach; ?>
  </select>
  <select name="user_id" aria-label="<?= te('security.filter.user') ?>">
    <option value="0"><?= te('security.filter.all_users') ?></option>
    <?php foreach ($staffOptions as $uid => $uname): ?>
      <option value="<?= (int)$uid ?>"<?= $userId === (int)$uid ? ' selected' : '' ?>><?= e($uname) ?></option>
    <?php endforeach; ?>
  </select>
</form>

<?= $pager ?>
<div class="table-wrap">
  <table class="data">
    <thead>
      <tr>
        <?= ListQuery::sortTh(t('security.col.when'), 'dt', $sort, $dir, $path, $sortQuery) ?>
        <?= ListQuery::sortTh(t('security.col.type'), 'type', $sort, $dir, $path, $sortQuery) ?>
        <?= ListQuery::sortTh(t('security.col.severity'), 'sev', $sort, $dir, $path, $sortQuery) ?>
        <th><?= te('security.col.staff') ?></th>
        <th><?= te('security.col.ip') ?></th>
        <th><?= te('security.col.details') ?></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($items as $row): ?>
      <tr>
        <td class="muted"><?= e((string)$row['created_at']) ?></td>
        <td><strong><?= e((string)$row['type']) ?></strong><?php if ($row['subject'] !== ''): ?><div class="muted"><?= e((string)$row['subject']) ?></div><?php endif; ?></td>
        <td><span class="security-badge security-sev-<?= e((string)$row['severity']) ?>"><?= e($sevLabel((string)$row['severity'])) ?></span></td>
        <td><?= e($userName((int)$row['user_id'])) ?></td>
        <td class="muted"><?= e((string)$row['ip']) ?></td>
        <td class="muted"><?= e($brief($row['data'])) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($items === []): ?>
      <tr><td colspan="6" class="muted"><?= te('security.empty') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>
<?= $pager ?>
