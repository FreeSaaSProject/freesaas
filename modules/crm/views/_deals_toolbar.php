<?php
declare(strict_types=1);
/** @var string $view list|kanban */
/** @var array<string,mixed> $filters */
/** @var array<int,string> $pipelines */
/** @var array<int,string> $staff */
$isKanban = $view === 'kanban';
$base = $filters;
unset($base['page'], $base['sort'], $base['dir']);
$deskEnabled = !empty($deskEnabled);
$deskActivities = !empty($deskActivities);
$deskUtm = !empty($deskUtm);
$deskPreset = (string)($deskPreset ?? '');
$deskCounters = is_array($deskCounters ?? null) ? $deskCounters : ['overdue' => 0, 'today' => 0, 'no_act' => 0];
$sources = is_array($sources ?? null) ? $sources : [];
$showPipelineFilter = !empty($showPipelineFilter);
$showResponsibleFilter = !empty($showResponsibleFilter);
?>
<section class="page-head">
  <div class="page-head-row">
    <div class="crm-view-switch" role="tablist" aria-label="<?= te('crm.deals.view_aria') ?>">
      <a class="<?= $isKanban ? '' : 'is-active' ?>" href="<?= e(ListQuery::url('/crm/deals', $base, ['view' => 'list'])) ?>"
         data-nav-no-ret><?= te('crm.deals.view_list') ?></a>
      <a class="<?= $isKanban ? 'is-active' : '' ?>" href="<?= e(ListQuery::url('/crm/deals', $base, ['view' => 'kanban'])) ?>"
         data-nav-no-ret><?= te('crm.deals.view_kanban') ?></a>
    </div>
    <?php if ($canEdit): ?>
    <div class="page-actions">
      <a class="btn-primary" href="/crm/deals/quick"><?= te('crm.quick.button') ?></a>
      <a class="btn-secondary" href="/crm/deals/new"><?= te('crm.deals.new') ?></a>
    </div>
    <?php endif; ?>
  </div>
</section>
<?php if ($deskActivities): ?>
<nav class="crm-desk-presets" aria-label="<?= te('crm.desk.presets_aria') ?>">
  <?php
    $presets = [
        '' => ['label' => t('crm.desk.all'), 'n' => null],
        'overdue' => ['label' => t('crm.desk.overdue'), 'n' => (int)$deskCounters['overdue']],
        'today' => ['label' => t('crm.desk.today'), 'n' => (int)$deskCounters['today']],
        'no_act' => ['label' => t('crm.desk.no_act'), 'n' => (int)$deskCounters['no_act']],
    ];
    foreach ($presets as $key => $meta):
        $href = ListQuery::url('/crm/deals', $base, ['desk' => $key]);
  ?>
    <a class="crm-desk-preset<?= $deskPreset === $key ? ' is-active' : '' ?>" href="<?= e($href) ?>" data-nav-no-ret>
      <?= e((string)$meta['label']) ?>
      <?php if ($meta['n'] !== null): ?><span class="crm-desk-n"><?= (int)$meta['n'] ?></span><?php endif; ?>
    </a>
  <?php endforeach; ?>
</nav>
<?php endif; ?>
<form class="filters" method="get" action="/crm/deals" data-auto-filter>
  <?php if ($isKanban): ?><input type="hidden" name="view" value="kanban"><?php endif; ?>
  <?php if ($deskPreset !== ''): ?><input type="hidden" name="desk" value="<?= e($deskPreset) ?>"><?php endif; ?>
  <?php if (!$isKanban): ?><?= ListQuery::sortHiddenInputs((string)$sort, (string)$dir, (int)$perPage) ?><?php endif; ?>
  <input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= te('crm.deals.search') ?>" data-filter-debounce>
  <?php if ($showPipelineFilter): ?>
  <select name="pipeline_id" aria-label="<?= te('crm.filter.pipeline') ?>">
    <?php if (!$isKanban): ?><option value=""><?= te('crm.filter.pipeline') ?></option><?php endif; ?>
    <?php foreach ($pipelines as $pid => $pname): ?>
      <option value="<?= (int)$pid ?>"<?= (int)$pipelineId === (int)$pid ? ' selected' : '' ?>><?= e((string)$pname) ?></option>
    <?php endforeach; ?>
  </select>
  <?php elseif ($isKanban && (int)$pipelineId > 0): ?>
    <input type="hidden" name="pipeline_id" value="<?= (int)$pipelineId ?>">
  <?php endif; ?>
  <?php if ($showResponsibleFilter): ?>
  <select name="responsible" aria-label="<?= te('crm.col.responsible') ?>">
    <option value=""><?= te('crm.filter.responsible_any') ?></option>
    <option value="me"<?= $responsibleRaw === 'me' ? ' selected' : '' ?>><?= te('crm.filter.responsible_me') ?></option>
    <?php foreach ($staff as $uid => $uname): ?>
      <option value="<?= (int)$uid ?>"<?= $responsibleRaw === (string)$uid ? ' selected' : '' ?>><?= e((string)$uname) ?></option>
    <?php endforeach; ?>
  </select>
  <?php elseif ($responsibleRaw !== ''): ?>
    <input type="hidden" name="responsible" value="<?= e($responsibleRaw) ?>">
  <?php endif; ?>
  <?php if ($deskUtm): ?>
  <select name="source" aria-label="<?= te('crm.col.source') ?>">
    <option value=""><?= te('crm.filter.source_any') ?></option>
    <?php foreach ($sources as $src): ?>
      <option value="<?= e((string)$src) ?>"<?= $source === (string)$src ? ' selected' : '' ?>><?= e((string)$src) ?></option>
    <?php endforeach; ?>
  </select>
  <input type="text" name="utm_source" value="<?= e((string)($utmSource ?? '')) ?>" placeholder="<?= te('crm.filter.utm_source') ?>" size="10">
  <input type="text" name="utm_medium" value="<?= e((string)($utmMedium ?? '')) ?>" placeholder="<?= te('crm.filter.utm_medium') ?>" size="10">
  <input type="text" name="utm_campaign" value="<?= e((string)($utmCampaign ?? '')) ?>" placeholder="<?= te('crm.filter.utm_campaign') ?>" size="12">
  <input type="number" step="0.01" name="amount_min" value="<?= e((string)($amountMin ?? '')) ?>" placeholder="<?= te('crm.filter.amount_min') ?>" style="width:6rem">
  <input type="number" step="0.01" name="amount_max" value="<?= e((string)($amountMax ?? '')) ?>" placeholder="<?= te('crm.filter.amount_max') ?>" style="width:6rem">
  <input type="date" name="created_from" value="<?= e((string)($createdFrom ?? '')) ?>" aria-label="<?= te('crm.filter.created_from') ?>">
  <input type="date" name="created_to" value="<?= e((string)($createdTo ?? '')) ?>" aria-label="<?= te('crm.filter.created_to') ?>">
  <?php endif; ?>
</form>
