<?php
declare(strict_types=1);
/**
 * @var array<string,mixed> $screen
 * @var array<string,mixed>|null $preview
 * @var array{type:string,message:string}|null $flash
 */
$base = $screen['base'];
$state = $screen['state'];
$active = (string)($active ?? $state['active'] ?? 'base');
$result = $screen['results'][$active];
$values = $result['values'];
$lim = (float)$base['limit_pct'];
$qs = 'ym=' . rawurlencode($ym) . '&base=' . rawurlencode($kind) . '&profile=' . rawurlencode($profile) . ($branchActive ? '&branch=' . (int)$branchId : '');
// Whole numbers only: the model keeps full precision, the screen does not.
$fmt = static function ($n): string {
    if ($n === null) {
        return '—';
    }
    $r = (int)round((float)$n);
    return ($r < 0 ? '−' : '') . number_format(abs($r), 0, '.', ' ');
};
$delta = static function ($now, $origin, string $good): array {
    if ($now === null || $origin === null || abs((float)$origin) < 0.0000001) {
        return ['—', ''];
    }
    $pct = (int)round(100.0 * ((float)$now - (float)$origin) / abs((float)$origin));
    $class = $pct === 0 ? '' : (($pct > 0) === ($good === 'up') ? 'is-good' : 'is-bad');
    return [($pct > 0 ? '+' : ($pct < 0 ? '−' : '')) . abs($pct) . '%', $class];
};
$generic = (string)$base['profile'] === 'generic';
$formulas = PlannerFormulas::compiled();
$origin = PlannerModel::evaluate($base, PlannerBaseline::freshState($base)['scenarios']['base'])['values'];
$ids = $generic
    ? ['ads', 'cpl', 'leads', 'conversion', 'clients_new', 'clients_repeat', 'avg_check', 'cash']
    : ['ads', 'cpl', 'leads', 'conversion', 'clients_new', 'clients_repeat', 'clients_rebook', 'rebook_share', 'visits', 'avg_check', 'programs', 'load_pct', 'cash'];
$scaled = ['conversion' => 100.0, 'rebook_share' => 100.0];
$unit = ['conversion' => '%', 'rebook_share' => '%'];
$locks = $state['scenarios'][$active]['locks'] ?? [];
$rowLabel = static function (string $id) use ($generic): string {
    $alias = $generic ? ['clients_new' => 'buyers', 'visits' => 'orders'] : [];
    return t('planner.row.' . ($alias[$id] ?? $id));
};
$payload = [
    'base' => $base,
    'state' => $state,
    'active' => $active,
    'formulas' => $formulas,
    'presets' => $screen['presets'],
    'origin' => $origin,
    'i18n' => [
        'need' => t('planner.need'),
        'notes' => [],
        'rows' => [],
    ],
];
foreach (['all_locked', 'no_lever', 'lead_loss', 'blocked', 'unreachable', 'load_cap', 'unknown'] as $k) {
    $payload['i18n']['notes'][$k] = t('planner.note.' . $k);
}
foreach (array_merge(array_keys($formulas['causes']), $ids, ['ads', 'clients_new', 'profit', 'owner']) as $k) {
    $payload['i18n']['rows'][$k] = $rowLabel($k);
}
$ro = empty($canEdit) ? ' disabled' : '';
$range = static function (float $from, float $now) use ($lim): array {
    $lo = $from > 0 ? $from * (1 - $lim / 100) : 0.0;
    $hi = $from > 0 ? $from * (1 + $lim / 100) : max(1.0, $now * 2);
    return [$lo, $hi, min($lo, $now), max($hi, $now)];
};
$slider = static function (float $from, $now, string $label) use ($range, $ro): string {
    [$lo, $hi, $min, $max] = $range($from, (float)$now);
    return '<input type="range" min="' . e((string)$min) . '" max="' . e((string)$max) . '" data-lo="' . e((string)$lo) . '" data-hi="' . e((string)$hi)
        . '" step="any" value="' . e((string)(float)$now) . '" aria-label="' . e($label) . '" data-slider' . $ro . '>'
        . '<input type="number" step="any" value="' . e((string)(int)round((float)$now)) . '" aria-label="' . e($label) . '" data-exact' . $ro . '>';
};
?>
<?php if (is_array($flash)): ?>
<p class="flash flash-<?= e((string)$flash['type']) ?>"><?= e((string)$flash['message']) ?></p>
<?php endif; ?>
<?php if ($error !== ''): ?>
<p class="flash flash-error"><?= e($error) ?></p>
<?php endif; ?>

<form method="get" action="/planner" class="planner-filters">
    <label><?= te('planner.month') ?> <input type="month" name="ym" value="<?= e($ym) ?>"></label>
    <?php if ($branchActive): ?>
    <label><?= te('budget.branch.label') ?>
        <select name="branch">
            <?php foreach ($branchOptions as $opt): ?>
            <?php if ((int)$opt['id'] < 0) { continue; } ?>
            <option value="<?= (int)$opt['id'] ?>"<?= (int)$opt['id'] === (int)$branchId ? ' selected' : '' ?>><?= e((string)$opt['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php endif; ?>
    <label><?= te('planner.base') ?>
        <select name="base">
            <option value="r12"<?= $kind === 'r12' ? ' selected' : '' ?>><?= te('planner.base.r12') ?></option>
            <option value="prev"<?= $kind === 'prev' ? ' selected' : '' ?>><?= te('planner.base.prev') ?></option>
        </select>
    </label>
    <label><?= te('planner.profile') ?>
        <select name="profile">
            <option value="services"<?= $profile === 'services' ? ' selected' : '' ?>><?= te('planner.profile.services') ?></option>
            <option value="generic"<?= $profile === 'generic' ? ' selected' : '' ?>><?= te('planner.profile.generic') ?></option>
        </select>
    </label>
    <button type="submit" class="btn"><?= te('planner.show') ?></button>
    <small class="muted"><?= te('planner.base.span', ['n' => (string)count($base['months']), 'from' => (string)reset($base['months']), 'to' => (string)end($base['months'])]) ?></small>
</form>

<?php
$missing = [];
if (empty($base['sources']['leads'])) {
    $missing[] = 'leads';
    $missing[] = 'ads';
}
if (empty($base['sources']['procedures'])) {
    $missing[] = 'clients_new';
    $missing[] = 'clients_repeat';
    $missing[] = 'cash';
}
?>
<?php if ($missing !== [] && !empty($canEdit)): ?>
<form method="get" action="/planner" class="planner-manual">
    <input type="hidden" name="ym" value="<?= e($ym) ?>">
    <input type="hidden" name="base" value="<?= e($kind) ?>">
    <input type="hidden" name="profile" value="<?= e($profile) ?>">
    <?php if ($branchActive): ?><input type="hidden" name="branch" value="<?= (int)$branchId ?>"><?php endif; ?>
    <p><?= te('planner.manual') ?></p>
    <?php foreach ($missing as $mk): ?>
    <label><?= te('planner.row.' . ($mk === 'clients_new' && $generic ? 'buyers' : $mk)) ?>
        <input type="number" step="any" name="manual[<?= e($mk) ?>]" value="<?= e((string)($base[$mk] ?? '')) ?>">
    </label>
    <?php endforeach; ?>
    <button type="submit" class="btn"><?= te('planner.manual.apply') ?></button>
</form>
<?php endif; ?>

<div class="page-actions planner-actions">
    <?php foreach (['pess', 'base', 'opt'] as $sc): ?>
    <a class="btn<?= $active === $sc ? ' is-active' : '' ?>" href="/planner?<?= e($qs) ?>&amp;scenario=<?= e($sc) ?>" data-scenario="<?= e($sc) ?>"><?= te('planner.scenario.' . $sc) ?></a>
    <?php endforeach; ?>
    <?php if (!empty($canEdit)): ?>
    <button type="button" class="btn" data-lock="all"><?= te('planner.lock_all') ?></button>
    <button type="button" class="btn" data-lock="none"><?= te('planner.unlock_all') ?></button>
    <?php foreach (['leads', 'retention', 'price', 'mixed'] as $preset): ?>
    <button type="button" class="btn" data-preset="<?= e($preset) ?>"><?= te('planner.preset.' . $preset) ?></button>
    <?php endforeach; ?>
    <form method="post" action="/planner" class="inline-form" data-planner-form>
        <input type="hidden" name="ym" value="<?= e($ym) ?>">
        <input type="hidden" name="base" value="<?= e($kind) ?>">
        <input type="hidden" name="profile" value="<?= e($profile) ?>">
        <input type="hidden" name="branch" value="<?= (int)$branchId ?>">
        <input type="hidden" name="state" value="" data-state>
        <button type="submit" name="action" value="reset" class="btn"><?= te('planner.reset') ?></button>
        <button type="submit" name="action" value="save" class="btn"><?= te('planner.save') ?></button>
        <button type="submit" name="action" value="preview" class="btn"><?= te('planner.apply') ?></button>
    </form>
    <?php endif; ?>
</div>

<p class="planner-note" data-note><?= e((string)($screen['note'] ?? $state['notes'][$active] ?? '')) ?></p>

<aside class="planner-summary" data-summary>
    <strong><?= te('planner.summary') ?></strong>
    <span><?= te('planner.cash') ?>: <b data-sum="cash"><?= e($fmt($values['cash'])) ?></b></span>
    <span><?= te('planner.profit') ?>: <b data-sum="profit"><?= e($fmt($values['profit'])) ?></b></span>
    <span><?= te('planner.owner') ?>: <b data-sum="owner"><?= e($fmt($values['owner'])) ?></b></span>
    <span><?= te('planner.load') ?>: <b data-sum="load"><?= $values['load_pct'] === null ? '—' : e($fmt($values['load_pct'])) . '%' ?></b></span>
    <span data-need></span>
</aside>

<h2><?= te('planner.block.funnel') ?></h2>
<div class="planner-rows" data-funnel>
    <div class="planner-row planner-head" aria-hidden="true">
        <span title="<?= te('planner.col.lock') ?>">🔒</span><span><?= te('planner.col.row') ?></span><span></span><span></span>
        <span><?= te('planner.col.base') ?></span><span><?= te('planner.col.now') ?></span><span><?= te('planner.col.delta') ?></span>
    </div>
<?php foreach ($ids as $id):
    $k = $scaled[$id] ?? 1.0;
    $from = $origin[$id] === null ? null : (float)$origin[$id] * $k;
    $now = $values[$id] === null ? null : (float)$values[$id] * $k;
    $good = (string)($formulas['causes'][$id]['good'] ?? $formulas['calc'][$id]['good'] ?? 'up');
    [$dText, $dClass] = $delta($now, $from, $good);
    $label = $rowLabel($id);
?>
    <div class="planner-row" data-row="<?= e($id) ?>">
        <?php if (array_key_exists($id, $locks)): ?>
        <label class="planner-lock"><input type="checkbox" data-lock-row="<?= e($id) ?>" aria-label="<?= te('planner.col.lock') ?>: <?= e($label) ?>"<?= !empty($locks[$id]) ? ' checked' : '' ?><?= $ro ?>></label>
        <?php else: ?>
        <span class="planner-lock"></span>
        <?php endif; ?>
        <span class="planner-name"><?= e($label) ?><?= isset($unit[$id]) ? ', ' . e($unit[$id]) : '' ?></span>
        <?php if ($now === null): ?>
        <span></span><span></span>
        <?php else: ?>
        <?= $slider((float)$from, $now, $label) ?>
        <?php endif; ?>
        <span class="planner-base"><?= e($fmt($from)) ?></span>
        <span class="planner-now" data-now><?= e($fmt($now)) ?></span>
        <span class="planner-delta <?= e($dClass) ?>" data-delta data-good="<?= e($good) ?>" data-origin="<?= $from === null ? '' : e((string)$from) ?>"><?= e($dText) ?></span>
    </div>
<?php endforeach; ?>
</div>

<?php if (!$generic && !empty($result['directions'])): ?>
<details class="planner-dirs">
    <summary><?= te('planner.directions') ?></summary>
    <ul data-dirs>
        <?php foreach ($result['directions'] as $dir): ?>
        <li><?= e((string)$dir['name']) ?>: <span data-dir="<?= (int)$dir['id'] ?>"><?= e($fmt($dir['amount'])) ?></span></li>
        <?php endforeach; ?>
    </ul>
</details>
<?php endif; ?>

<h2><?= te('planner.block.funds') ?></h2>
<div class="planner-rows" data-funds>
    <div class="planner-row planner-head" aria-hidden="true">
        <span></span><span><?= te('planner.col.fund') ?></span><span></span><span><?= te('planner.col.amount') ?></span>
        <span><?= te('planner.col.pct') ?></span><span><?= te('planner.col.follows') ?></span><span><?= te('planner.col.delta') ?></span>
    </div>
<?php
$section = '';
foreach ($result['funds'] as $fund):
    if ((string)$fund['section_label'] !== $section):
        $section = (string)$fund['section_label'];
?>
    <h3><?= e($section) ?></h3>
<?php endif;
    [$dText, $dClass] = $delta($fund['amount'], $fund['base_amount'], !empty($fund['owner']) ? 'up' : 'down');
    $holds = !empty($fund['ads']) ? ['ads'] : PlannerFormulas::HOLDS;
?>
    <div class="planner-row" data-fund="<?= (int)$fund['id'] ?>">
        <span class="planner-lock"></span>
        <span class="planner-name"><?= e((string)$fund['name']) ?></span>
        <?= $slider((float)$fund['base_amount'], $fund['amount'], (string)$fund['name']) ?>
        <span class="planner-base" data-pct><?= e($fmt($fund['pct'])) ?>%</span>
        <select class="planner-now" data-hold aria-label="<?= te('planner.col.follows') ?>"<?= !empty($fund['ads']) ? ' disabled' : $ro ?>>
            <?php foreach ($holds as $h): ?>
            <?php if ($h === 'payroll' && empty($fund['payroll'])) { continue; } ?>
            <option value="<?= e($h) ?>"<?= $fund['hold'] === $h ? ' selected' : '' ?>><?= te('planner.hold.' . $h) ?></option>
            <?php endforeach; ?>
        </select>
        <span class="planner-delta <?= e($dClass) ?>" data-delta data-good="<?= !empty($fund['owner']) ? 'up' : 'down' ?>"><?= e($dText) ?></span>
    </div>
<?php endforeach; ?>
    <h3><?= te('planner.summary') ?></h3>
<?php foreach (['profit', 'owner'] as $id):
    [$dText, $dClass] = $delta($values[$id], $origin[$id], 'up');
?>
    <div class="planner-row" data-row="<?= e($id) ?>">
        <?php if (array_key_exists($id, $locks)): ?>
        <label class="planner-lock"><input type="checkbox" data-lock-row="<?= e($id) ?>" aria-label="<?= te('planner.col.lock') ?>: <?= te('planner.row.' . $id) ?>"<?= !empty($locks[$id]) ? ' checked' : '' ?><?= $ro ?>></label>
        <?php else: ?>
        <span class="planner-lock"></span>
        <?php endif; ?>
        <span class="planner-name"><?= te('planner.row.' . $id) ?></span>
        <?= $slider((float)$origin[$id], $values[$id], t('planner.row.' . $id)) ?>
        <span class="planner-base"><?= e($fmt($origin[$id])) ?></span>
        <span class="planner-now" data-now><?= e($fmt($values[$id])) ?></span>
        <span class="planner-delta <?= e($dClass) ?>" data-delta data-good="up" data-origin="<?= e((string)$origin[$id]) ?>"><?= e($dText) ?></span>
    </div>
<?php endforeach; ?>
</div>

<h2><?= te('planner.block.compare') ?></h2>
<table class="planner-compare">
    <thead><tr><th><?= te('planner.compare.row') ?></th><th><?= te('planner.scenario.pess') ?></th><th><?= te('planner.scenario.base') ?></th><th><?= te('planner.scenario.opt') ?></th></tr></thead>
    <tbody>
    <?php foreach (['cash', 'profit', 'owner', 'leads', 'load_pct'] as $metric): ?>
        <tr>
            <td><?= te('planner.row.' . $metric) ?></td>
            <?php foreach (['pess', 'base', 'opt'] as $sc): ?>
            <td data-compare="<?= e($sc . ':' . $metric) ?>"><?= e($fmt($screen['results'][$sc]['values'][$metric])) ?><?= $metric === 'load_pct' && $screen['results'][$sc]['values'][$metric] !== null ? '%' : '' ?></td>
            <?php endforeach; ?>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<?php if (is_array($preview)): ?>
<section class="planner-preview">
    <h2><?= te('planner.apply.title') ?></h2>
    <?php if (!empty($preview['berd'])): ?><p><?= te('planner.apply.warn_berd') ?></p><?php endif; ?>
    <form method="post" action="/planner">
        <input type="hidden" name="ym" value="<?= e($ym) ?>">
        <input type="hidden" name="base" value="<?= e($kind) ?>">
        <input type="hidden" name="profile" value="<?= e($profile) ?>">
        <input type="hidden" name="branch" value="<?= (int)$branchId ?>">
        <input type="hidden" name="scenario" value="<?= e($active) ?>">
        <input type="hidden" name="state" value="<?= e((string)json_encode($state, JSON_UNESCAPED_UNICODE)) ?>">
        <input type="hidden" name="action" value="apply">
        <?php foreach ($preview['months'] as $month): ?>
        <h3><?= e((string)$month['ym']) ?><?php if (!empty($month['locked'])): ?> — <?= te('planner.apply.locked') ?><?php endif; ?></h3>
        <?php if (empty($month['locked'])): ?>
        <label><input type="checkbox" name="months[]" value="<?= e((string)$month['ym']) ?>" checked> <?= te('planner.apply.months') ?></label>
        <?php endif; ?>
        <p><?= te('planner.row.services') ?>: <?= e($fmt($month['target_before'])) ?> → <?= e($fmt($month['target_after'])) ?></p>
        <ul>
            <?php foreach ($month['funds'] as $f): ?>
            <li><?= e((string)$f['name']) ?>: <?= e($fmt($f['before'])) ?> → <?= e($fmt($f['after'])) ?></li>
            <?php endforeach; ?>
            <?php foreach ($month['income'] as $f): ?>
            <li><?php
                $ik = (string)$f['id'];
                $ik = $ik === 'income_cash' ? 'cash' : $ik;
                echo te('planner.row.' . $ik);
            ?>: <?= e($fmt($f['before'])) ?> → <?= e($fmt($f['after'])) ?></li>
            <?php endforeach; ?>
        </ul>
        <?php if (!empty($month['needs_confirm'])): ?>
        <label><input type="checkbox" name="confirm" value="1"> <?= te('planner.apply.confirm') ?></label>
        <?php endif; ?>
        <?php endforeach; ?>
        <?php if (!empty($canApply)): ?>
        <button type="submit" class="btn"><?= te('planner.apply.submit') ?></button>
        <?php else: ?>
        <p><?= te('planner.err.apply_perm') ?></p>
        <?php endif; ?>
        <a href="/planner?<?= e($qs) ?>"><?= te('planner.apply.cancel') ?></a>
    </form>
</section>
<?php endif; ?>

<script type="application/json" id="planner-data"><?= json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
