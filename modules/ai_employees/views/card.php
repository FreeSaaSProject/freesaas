<?php
declare(strict_types=1);
/** @var array<string,mixed> $emp */
/** @var array<string,mixed> $card */
/** @var list<string> $rules */
/** @var list<array<string,mixed>> $personaRevs */
/** @var list<array<string,mixed>> $instrRevs */
/** @var list<array<string,mixed>> $memories */
/** @var string $memQ */
/** @var list<array<string,mixed>> $skills */
/** @var list<array<string,mixed>> $kbPersonal */
/** @var list<array<string,mixed>> $kbCorporate */
/** @var array<int,bool> $boundIds */
/** @var list<array<string,mixed>> $goals */
/** @var list<array<string,mixed>> $tasks */
/** @var list<array<string,mixed>> $journal */
/** @var list<array<string,mixed>> $approvals */
/** @var list<array<string,mixed>> $tokens */
/** @var array<string,mixed>|null $newToken */
/** @var bool $canManage */
/** @var string $flashOk */
/** @var string $flashErr */
/** @var string $endpointBase */

$id = (int)$emp['ID'];
$dis = $canManage ? '' : ' disabled';
$fmt = static fn (int $ts): string => $ts > 0 ? date('d.m.Y H:i', $ts) : '—';
$sections = [
    'overview' => 'ai_employees.tab.overview',
    'persona' => 'ai_employees.tab.persona',
    'instructions' => 'ai_employees.tab.instructions',
    'memory' => 'ai_employees.tab.memory',
    'skills' => 'ai_employees.tab.skills',
    'kb' => 'ai_employees.tab.kb',
    'goals' => 'ai_employees.tab.goals',
    'tasks' => 'ai_employees.tab.tasks',
    'resources' => 'ai_employees.tab.resources',
    'journal' => 'ai_employees.tab.journal',
    'approvals' => 'ai_employees.tab.approvals',
    'access' => 'ai_employees.tab.access',
];
/** @var array{windows:array<string,array<string,int|null>>,recent:list<array<string,mixed>>,by_task:list<array<string,mixed>>} $resources */
$resources = is_array($resources ?? null) ? $resources : [
    'windows' => ['24h' => [], '7d' => []],
    'recent' => [],
    'by_task' => [],
];
$fmtN = static function ($n): string {
    if ($n === null) {
        return '—';
    }
    return number_format((int)$n, 0, '.', ' ');
};
?>
<section class="page-head">
  <div class="page-head-row">
    <div>
      <h1><?= e((string)($emp['user_name'] ?? '')) ?></h1>
      <p class="muted">
        <?= e((string)$emp['UID']) ?> · <?= e((string)$emp['ROLE_TITLE']) ?>
        · <span class="badge"><?= te('ai_employees.status.' . (string)$emp['STATUS']) ?></span>
      </p>
    </div>
    <div class="page-actions">
      <a class="btn-secondary" href="/ai-employees"><?= te('ai_employees.card.back') ?></a>
      <?php if ($canManage): ?>
      <a class="btn-secondary" href="/ai-employees/<?= $id ?>/export"><?= te('ai_employees.card.export') ?></a>
      <?php endif; ?>
    </div>
  </div>
  <nav class="ai-emp-tabs" aria-label="<?= te('ai_employees.card.sections_aria') ?>">
    <?php foreach ($sections as $anchor => $label): ?>
      <a href="#<?= e($anchor) ?>"><?= te($label) ?></a>
    <?php endforeach; ?>
  </nav>
</section>

<?php if ($flashOk !== ''): ?><div class="flash flash-ok"><?= e($flashOk) ?></div><?php endif; ?>
<?php if ($flashErr !== ''): ?><div class="flash flash-warn"><?= e($flashErr) ?></div><?php endif; ?>

<?php if ($newToken !== null): ?>
<section class="ai-emp-token-once flash flash-ok">
  <strong><?= te('ai_employees.access.token_once') ?></strong>
  <code class="ai-emp-token"><?= e((string)$newToken['token']) ?></code>
  <div class="muted"><?= te('ai_employees.access.token_expires') ?>: <?= e($fmt((int)$newToken['expires_at'])) ?></div>
</section>
<?php endif; ?>

<!-- OVERVIEW -->
<section id="overview" class="ai-emp-section">
  <h2><?= te('ai_employees.tab.overview') ?></h2>
  <dl class="ai-emp-dl">
    <dt><?= te('ai_employees.field.last_active') ?></dt><dd><?= e($fmt((int)$emp['LAST_ACTIVE_AT'])) ?></dd>
    <dt><?= te('ai_employees.field.last_mcp') ?></dt><dd><?= e($fmt((int)$emp['LAST_MCP_AT'])) ?></dd>
    <dt><?= te('ai_employees.field.runtime') ?></dt><dd><?= e((string)$emp['RUNTIME_LABEL']) ?> <?= e((string)$emp['RUNTIME_AGENT_NAME']) ?> <?= e((string)$emp['RUNTIME_AGENT_VERSION']) ?></dd>
    <dt><?= te('ai_employees.field.persona_v') ?></dt><dd>v<?= (int)$emp['PERSONA_VERSION'] ?> · <?= te('ai_employees.field.instructions_v') ?> v<?= (int)$emp['INSTRUCTIONS_VERSION'] ?></dd>
  </dl>

  <form method="post" action="/ai-employees/<?= $id ?>" class="form-grid">
    <input type="hidden" name="action" value="card">
    <label><?= te('ai_employees.field.role_title') ?>
      <input name="role_title" maxlength="191" value="<?= e((string)$emp['ROLE_TITLE']) ?>"<?= $dis ?>>
    </label>
    <label><?= te('ai_employees.field.department') ?>
      <input name="department" maxlength="191" value="<?= e((string)$emp['DEPARTMENT']) ?>"<?= $dis ?>>
    </label>
    <label><?= te('ai_employees.field.manager') ?>
      <select name="manager_user_id"<?= $dis ?>>
        <option value="0"><?= te('ai_employees.field.manager_none') ?></option>
        <?php foreach (UsersRepository::staffNamesIncluding([(int)$emp['MANAGER_USER_ID']]) as $mid => $mname): ?>
          <option value="<?= (int)$mid ?>"<?= (int)$emp['MANAGER_USER_ID'] === (int)$mid ? ' selected' : '' ?>><?= e((string)$mname) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label><?= te('ai_employees.field.timezone') ?>
      <input name="timezone" maxlength="64" value="<?= e((string)$emp['TIMEZONE']) ?>"<?= $dis ?>>
    </label>
    <label><?= te('ai_employees.field.locale') ?>
      <select name="locale"<?= $dis ?>>
        <option value="ru"<?= $emp['LOCALE'] === 'ru' ? ' selected' : '' ?>>ru</option>
        <option value="en"<?= $emp['LOCALE'] === 'en' ? ' selected' : '' ?>>en</option>
      </select>
    </label>
    <input type="hidden" name="allow_self_persona_edit" value="0">
    <label class="check">
      <input type="checkbox" name="allow_self_persona_edit" value="1"<?= (int)$emp['ALLOW_SELF_PERSONA_EDIT'] === 1 ? ' checked' : '' ?><?= $dis ?>>
      <?= te('ai_employees.field.allow_self_persona_edit') ?>
    </label>
    <div class="page-actions"><?php if ($canManage): ?><button class="btn-primary" type="submit"><?= te('core.common.save') ?></button><?php endif; ?></div>
  </form>

  <?php if ($canManage): ?>
  <form method="post" action="/ai-employees/<?= $id ?>" class="inline-form">
    <input type="hidden" name="action" value="status">
    <label><?= te('ai_employees.field.status') ?>
      <select name="status">
        <?php foreach (['active', 'paused', 'disabled', 'archived'] as $s): ?>
          <option value="<?= e($s) ?>"<?= $emp['STATUS'] === $s ? ' selected' : '' ?>><?= te('ai_employees.status.' . $s) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <button class="btn-secondary" type="submit"><?= te('ai_employees.card.set_status') ?></button>
  </form>

  <form method="post" action="/ai-employees/<?= $id ?>" class="ai-emp-danger"
        onsubmit="return confirm(<?= e(json_encode(t('ai_employees.card.emergency_confirm'), JSON_UNESCAPED_UNICODE)) ?>);">
    <input type="hidden" name="action" value="emergency_stop">
    <button class="btn-danger" type="submit"><?= te('ai_employees.card.emergency_stop') ?></button>
    <span class="muted"><?= te('ai_employees.card.emergency_hint') ?></span>
  </form>

  <?php if ($presets !== []): ?>
  <form method="post" action="/ai-employees/<?= $id ?>" class="inline-form">
    <input type="hidden" name="action" value="preset_apply">
    <label><?= te('ai_employees.preset.label') ?>
      <select name="preset">
        <?php foreach ($presets as $p): ?>
          <option value="<?= e($p['id']) ?>"><?= e($p['title']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <button class="btn-secondary" type="submit"><?= te('ai_employees.preset.apply') ?></button>
    <span class="muted"><?= te('ai_employees.preset.hint') ?></span>
  </form>
  <?php endif; ?>
  <?php endif; ?>
</section>

<!-- PERSONA -->
<section id="persona" class="ai-emp-section">
  <h2><?= te('ai_employees.tab.persona') ?> <span class="muted">v<?= (int)$emp['PERSONA_VERSION'] ?></span></h2>
  <details class="ai-emp-rules" open>
    <summary><?= te('ai_employees.persona.rules_title') ?></summary>
    <ul>
      <?php foreach ($rules as $r): ?><li><?= e($r) ?></li><?php endforeach; ?>
    </ul>
    <p class="muted"><?= te('ai_employees.persona.rules_note') ?></p>
  </details>
  <form method="post" action="/ai-employees/<?= $id ?>" class="form-grid form-wide">
    <input type="hidden" name="action" value="persona">
    <label class="wide"><?= te('ai_employees.field.persona') ?>
      <textarea name="persona_md" rows="10"<?= $dis ?>><?= e((string)$emp['PERSONA_MD']) ?></textarea>
    </label>
    <?php if ($canManage): ?>
    <div class="page-actions"><button class="btn-primary" type="submit"><?= te('core.common.save') ?></button></div>
    <?php endif; ?>
  </form>
  <?php if ($canManage): ?>
  <form method="post" action="/ai-employees/<?= $id ?>" class="inline-form">
    <input type="hidden" name="action" value="persona_disclose">
    <input type="hidden" name="disclose" value="0">
    <label class="check"><input type="checkbox" name="disclose" value="1"<?= (int)$emp['DISCLOSE_AS_DIGITAL_SPECIALIST'] === 1 ? ' checked' : '' ?>>
      <?= te('ai_employees.field.disclose') ?></label>
    <button class="btn-secondary" type="submit"><?= te('core.common.save') ?></button>
  </form>
  <?php endif; ?>
  <?= AiEmpView::revisionsHtml($id, 'persona', $personaRevs, $canManage) ?>
</section>

<!-- INSTRUCTIONS -->
<section id="instructions" class="ai-emp-section">
  <h2><?= te('ai_employees.tab.instructions') ?> <span class="muted">v<?= (int)$emp['INSTRUCTIONS_VERSION'] ?></span></h2>
  <form method="post" action="/ai-employees/<?= $id ?>" class="form-grid form-wide">
    <input type="hidden" name="action" value="instructions">
    <label class="wide"><?= te('ai_employees.field.instructions') ?>
      <textarea name="instructions_md" rows="12"<?= $dis ?>><?= e((string)$emp['INSTRUCTIONS_MD']) ?></textarea>
    </label>
    <?php if ($canManage): ?>
    <div class="page-actions"><button class="btn-primary" type="submit"><?= te('core.common.save') ?></button></div>
    <?php endif; ?>
  </form>
  <?= AiEmpView::revisionsHtml($id, 'instructions', $instrRevs, $canManage) ?>
</section>

<!-- MEMORY -->
<section id="memory" class="ai-emp-section">
  <h2><?= te('ai_employees.tab.memory') ?></h2>
  <form method="get" action="/ai-employees/<?= $id ?>" class="filters">
    <input type="search" name="mq" value="<?= e($memQ) ?>" placeholder="<?= te('ai_employees.memory.search') ?>">
  </form>
  <div class="table-wrap">
    <table class="data">
      <thead><tr>
        <th><?= te('ai_employees.memory.col.title') ?></th>
        <th><?= te('ai_employees.memory.col.type') ?></th>
        <th><?= te('ai_employees.memory.col.confidence') ?></th>
        <th><?= te('ai_employees.memory.col.status') ?></th>
        <th><?= te('ai_employees.memory.col.updated') ?></th>
        <?php if ($canManage): ?><th></th><?php endif; ?>
      </tr></thead>
      <tbody>
      <?php foreach ($memories as $m): ?>
        <tr>
          <td><strong><?= e((string)$m['TITLE']) ?></strong>
            <div class="muted"><?= e(mb_substr((string)($m['BODY_MD'] ?? ''), 0, 240)) ?></div></td>
          <td><?= e((string)$m['MEMORY_TYPE']) ?></td>
          <td><?= e((string)$m['CONFIDENCE']) ?></td>
          <td><?= (int)$m['IS_LOCKED'] === 1 ? te('ai_employees.memory.locked') : e((string)$m['STATUS']) ?></td>
          <td class="muted"><?= e($fmt((int)$m['UPDATED_AT'])) ?></td>
          <?php if ($canManage): ?>
          <td class="ai-emp-row-actions">
            <form method="post" action="/ai-employees/<?= $id ?>" class="inline-form">
              <input type="hidden" name="action" value="memory_lock">
              <input type="hidden" name="memory_id" value="<?= (int)$m['ID'] ?>">
              <input type="hidden" name="locked" value="<?= (int)$m['IS_LOCKED'] === 1 ? '0' : '1' ?>">
              <button class="btn-link" type="submit"><?= (int)$m['IS_LOCKED'] === 1 ? te('ai_employees.memory.unlock') : te('ai_employees.memory.lock') ?></button>
            </form>
            <?php if ((string)$m['STATUS'] === 'active'): ?>
            <form method="post" action="/ai-employees/<?= $id ?>" class="inline-form">
              <input type="hidden" name="action" value="memory_archive">
              <input type="hidden" name="memory_id" value="<?= (int)$m['ID'] ?>">
              <button class="btn-link" type="submit"><?= te('ai_employees.memory.archive') ?></button>
            </form>
            <?php endif; ?>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      <?php if ($memories === []): ?>
        <tr><td colspan="6" class="muted"><?= te('ai_employees.memory.empty') ?></td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<!-- SKILLS -->
<section id="skills" class="ai-emp-section">
  <h2><?= te('ai_employees.tab.skills') ?></h2>
  <ul class="ai-emp-list">
    <?php foreach ($skills as $s): ?>
      <li>
        <strong><?= e((string)$s['TITLE']) ?></strong>
        <code><?= e((string)$s['SLUG']) ?></code> v<?= (int)$s['VERSION'] ?>
        <span class="muted"><?= (int)$s['EMPLOYEE_ID'] === 0 ? te('ai_employees.skills.shared') : te('ai_employees.skills.own') ?></span>
        <div class="muted"><?= e((string)$s['DESCRIPTION']) ?></div>
        <?php if ($canManage): ?>
        <form method="post" action="/ai-employees/<?= $id ?>" class="inline-form">
          <input type="hidden" name="action" value="skill_lock">
          <input type="hidden" name="skill_id" value="<?= (int)$s['ID'] ?>">
          <input type="hidden" name="locked" value="1">
          <button class="btn-link" type="submit"><?= te('ai_employees.skills.lock') ?></button>
        </form>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
    <?php if ($skills === []): ?><li class="muted"><?= te('ai_employees.skills.empty') ?></li><?php endif; ?>
  </ul>
  <?php if ($canManage): ?>
  <form method="post" action="/ai-employees/<?= $id ?>" class="form-grid form-wide">
    <input type="hidden" name="action" value="skill_import">
    <label class="wide"><?= te('ai_employees.skills.import_label') ?>
      <textarea name="skill_md" rows="8" placeholder="---&#10;name: example-skill&#10;description: ...&#10;---"></textarea>
    </label>
    <input type="hidden" name="shared" value="0">
    <label class="check"><input type="checkbox" name="shared" value="1"> <?= te('ai_employees.skills.shared_flag') ?></label>
    <div class="page-actions"><button class="btn-primary" type="submit"><?= te('ai_employees.skills.import') ?></button></div>
  </form>
  <?php endif; ?>
</section>

<!-- KB -->
<section id="kb" class="ai-emp-section">
  <h2><?= te('ai_employees.tab.kb') ?></h2>
  <?php if ($canManage): ?>
  <div class="page-actions">
    <a class="btn-secondary" href="/ai-employees/<?= $id ?>/knowledge/search"><?= te('ai_employees.knowledge.probe_link') ?></a>
    <a class="btn-secondary" href="/ai-employees/<?= $id ?>/qa"><?= te('ai_employees.tab.qa') ?></a>
    <form method="post" action="/ai-employees/<?= $id ?>" class="inline-form">
      <input type="hidden" name="action" value="knowledge_pack_rebuild">
      <button class="btn-secondary" type="submit"><?= te('ai_employees.knowledge.pack_rebuild') ?></button>
    </form>
  </div>
  <?php endif; ?>
  <h3><?= te('ai_employees.kb.corporate') ?></h3>
  <div class="table-wrap">
    <table class="data">
      <thead><tr>
        <th><?= te('ai_employees.kb.col.title') ?></th>
        <th><?= te('ai_employees.kb.col.category') ?></th>
        <th><?= te('ai_employees.kb.col.bound') ?></th>
      </tr></thead>
      <tbody>
      <?php foreach ($kbCorporate as $k): $bound = !empty($boundIds[(int)$k['ID']]); ?>
        <tr>
          <td><?= e((string)$k['TITLE']) ?></td>
          <td><?= e((string)$k['CATEGORY']) ?></td>
          <td>
            <?php if ($canManage): ?>
            <form method="post" action="/ai-employees/<?= $id ?>" class="inline-form">
              <input type="hidden" name="action" value="kb_bind">
              <input type="hidden" name="kb_id" value="<?= (int)$k['ID'] ?>">
              <input type="hidden" name="bound" value="<?= $bound ? '0' : '1' ?>">
              <button class="btn-link" type="submit"><?= $bound ? te('ai_employees.kb.unbind') : te('ai_employees.kb.bind') ?></button>
            </form>
            <?php else: ?>
              <?= $bound ? te('core.common.yes') : te('core.common.no') ?>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if ($kbCorporate === []): ?><tr><td colspan="3" class="muted"><?= te('ai_employees.kb.empty') ?></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>

  <h3><?= te('ai_employees.kb.personal') ?></h3>
  <ul class="ai-emp-list">
    <?php foreach ($kbPersonal as $k): ?>
      <li><strong><?= e((string)$k['TITLE']) ?></strong> <span class="muted"><?= e((string)$k['CATEGORY']) ?> · v<?= (int)$k['VERSION'] ?></span></li>
    <?php endforeach; ?>
    <?php if ($kbPersonal === []): ?><li class="muted"><?= te('ai_employees.kb.personal_empty') ?></li><?php endif; ?>
  </ul>

  <?php if ($canManage): ?>
  <form method="post" action="/ai-employees/<?= $id ?>" class="form-grid form-wide">
    <input type="hidden" name="action" value="kb_save">
    <label><?= te('ai_employees.kb.scope') ?>
      <select name="scope">
        <option value="corporate"><?= te('ai_employees.kb.scope_corporate') ?></option>
        <option value="personal"><?= te('ai_employees.kb.scope_personal') ?></option>
      </select>
    </label>
    <label><?= te('ai_employees.kb.col.category') ?><input name="category" maxlength="64"></label>
    <label class="wide"><?= te('ai_employees.kb.col.title') ?><input name="title" maxlength="255" required></label>
    <label class="wide"><?= te('ai_employees.kb.content') ?><textarea name="content_md" rows="6" required></textarea></label>
    <label><?= te('ai_employees.kb.tags') ?><input name="tags" maxlength="500"></label>
    <label><?= te('ai_employees.kb.url') ?><input name="external_url" maxlength="500"></label>
    <div class="page-actions"><button class="btn-primary" type="submit"><?= te('core.common.save') ?></button></div>
  </form>
  <?php endif; ?>
</section>

<!-- GOALS -->
<section id="goals" class="ai-emp-section">
  <h2><?= te('ai_employees.tab.goals') ?></h2>
  <div class="table-wrap">
    <table class="data">
      <thead><tr>
        <th><?= te('ai_employees.goals.col.title') ?></th>
        <th><?= te('ai_employees.goals.col.metric') ?></th>
        <th><?= te('ai_employees.goals.col.progress') ?></th>
        <th><?= te('ai_employees.goals.col.status') ?></th>
      </tr></thead>
      <tbody>
      <?php foreach ($goals as $g): ?>
        <tr>
          <td><strong><?= e((string)$g['TITLE']) ?></strong>
            <div class="muted"><?= e(mb_substr((string)($g['CONSTRAINTS_MD'] ?? ''), 0, 200)) ?></div></td>
          <td><?= e((string)$g['METRIC_KIND']) ?></td>
          <td><?= e((string)$g['CURRENT_VALUE']) ?> / <?= e((string)$g['TARGET_VALUE']) ?></td>
          <td><?= e((string)$g['STATUS']) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if ($goals === []): ?><tr><td colspan="4" class="muted"><?= te('ai_employees.goals.empty') ?></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php if ($canManage): ?>
  <form method="post" action="/ai-employees/<?= $id ?>" class="form-grid form-wide">
    <input type="hidden" name="action" value="goal_save">
    <label class="wide"><?= te('ai_employees.goals.title') ?><input name="title" maxlength="255" required></label>
    <label class="wide"><?= te('ai_employees.goals.description') ?><textarea name="description_md" rows="3"></textarea></label>
    <label><?= te('ai_employees.goals.metric') ?>
      <select name="metric_kind">
        <?php foreach (AiEmpSupport::METRIC_KINDS as $mk): ?><option value="<?= e($mk) ?>"><?= e($mk) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label><?= te('ai_employees.goals.target') ?><input name="target_value" type="number" step="0.01" value="0"></label>
    <label><?= te('ai_employees.goals.priority') ?><input name="priority" type="number" min="1" max="100" value="50"></label>
    <label class="wide"><?= te('ai_employees.goals.constraints') ?><textarea name="constraints_md" rows="3"></textarea></label>
    <div class="page-actions"><button class="btn-primary" type="submit"><?= te('core.common.save') ?></button></div>
  </form>
  <?php endif; ?>
</section>

<!-- TASKS -->
<section id="tasks" class="ai-emp-section">
  <h2><?= te('ai_employees.tab.tasks') ?></h2>
  <ul class="ai-emp-list">
    <?php foreach ($tasks as $t): ?>
      <li>
        <strong><?= e((string)($t['title'] ?? '')) ?></strong>
        <span class="badge"><?= e((string)$t['EXEC_STATUS']) ?></span>
        <?php if ((int)$t['UNCERTAIN_EXTERNAL_OP'] === 1): ?><span class="flash flash-warn"><?= te('ai_employees.tasks.uncertain') ?></span><?php endif; ?>
        <?php if ((string)$t['WAIT_EVENT_NOTE'] !== ''): ?><div class="muted"><?= te('ai_employees.tasks.question') ?>: <?= e((string)$t['WAIT_EVENT_NOTE']) ?></div><?php endif; ?>
        <?php if ($canManage && (string)$t['EXEC_STATUS'] === 'waiting_event'): ?>
        <form method="post" action="/ai-employees/<?= $id ?>" class="inline-form">
          <input type="hidden" name="action" value="task_answer">
          <input type="hidden" name="task_id" value="<?= (int)$t['ID'] ?>">
          <input type="text" name="answer" maxlength="500" placeholder="<?= te('ai_employees.tasks.answer') ?>" required>
          <button class="btn-secondary" type="submit"><?= te('ai_employees.tasks.send_answer') ?></button>
        </form>
        <?php endif; ?>
        <?php if ($canManage && (int)$t['UNCERTAIN_EXTERNAL_OP'] === 1): ?>
        <form method="post" action="/ai-employees/<?= $id ?>" class="inline-form">
          <input type="hidden" name="action" value="task_resolve">
          <input type="hidden" name="task_id" value="<?= (int)$t['ID'] ?>">
          <button class="btn-secondary" name="resolution" value="retry" type="submit"><?= te('ai_employees.tasks.resolve_retry') ?></button>
          <button class="btn-secondary" name="resolution" value="close" type="submit"><?= te('ai_employees.tasks.resolve_close') ?></button>
        </form>
        <?php endif; ?>
        <?php if ($canManage): ?>
        <form method="post" action="/ai-employees/<?= $id ?>" class="inline-form" onsubmit="return confirm(<?= e(json_encode(t('ai_employees.tasks.cancel_confirm'), JSON_UNESCAPED_UNICODE)) ?>)">
          <input type="hidden" name="action" value="task_cancel">
          <input type="hidden" name="task_id" value="<?= (int)$t['ID'] ?>">
          <button class="btn-secondary" type="submit"><?= te('ai_employees.tasks.cancel') ?></button>
        </form>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
    <?php if ($tasks === []): ?><li class="muted"><?= te('ai_employees.tasks.empty') ?></li><?php endif; ?>
  </ul>
  <?php if ($canManage): ?>
  <form method="post" action="/ai-employees/<?= $id ?>" class="form-grid form-wide">
    <input type="hidden" name="action" value="task_create">
    <label class="wide"><?= te('ai_employees.tasks.new_title') ?><input name="title" maxlength="255" required></label>
    <label class="wide"><?= te('ai_employees.tasks.new_body') ?><textarea name="body_md" rows="4"></textarea></label>
    <label><?= te('ai_employees.tasks.priority') ?><input name="priority" type="number" min="1" max="100" value="50"></label>
    <div class="page-actions"><button class="btn-primary" type="submit"><?= te('ai_employees.tasks.create') ?></button></div>
  </form>
  <?php endif; ?>
</section>

<!-- RESOURCES -->
<section id="resources" class="ai-emp-section">
  <h2><?= te('ai_employees.tab.resources') ?></h2>
  <p class="muted"><?= te('ai_employees.resources.lede') ?></p>
  <?php
    $w24 = is_array($resources['windows']['24h'] ?? null) ? $resources['windows']['24h'] : [];
    $w7 = is_array($resources['windows']['7d'] ?? null) ? $resources['windows']['7d'] : [];
  ?>
  <div class="table-wrap">
    <table class="data">
      <thead><tr>
        <th><?= te('ai_employees.resources.col.window') ?></th>
        <th><?= te('ai_employees.resources.col.attempts') ?></th>
        <th><?= te('ai_employees.resources.col.failed') ?></th>
        <th><?= te('ai_employees.resources.col.api_calls') ?></th>
        <th><?= te('ai_employees.resources.col.api_errors') ?></th>
        <th><?= te('ai_employees.resources.col.input') ?></th>
        <th><?= te('ai_employees.resources.col.output') ?></th>
        <th><?= te('ai_employees.resources.col.cache_read') ?></th>
        <th><?= te('ai_employees.resources.col.reasoning') ?></th>
      </tr></thead>
      <tbody>
      <?php foreach (['24h' => $w24, '7d' => $w7] as $label => $w): ?>
        <tr>
          <td><?= e($label) ?></td>
          <td><?= e($fmtN($w['attempts'] ?? 0)) ?></td>
          <td><?= e($fmtN($w['failed_attempts'] ?? 0)) ?></td>
          <td><?= e($fmtN($w['api_calls'] ?? 0)) ?></td>
          <td><?= e($fmtN($w['api_calls_error'] ?? null)) ?></td>
          <td><?= e($fmtN($w['input_tokens'] ?? 0)) ?></td>
          <td><?= e($fmtN($w['output_tokens'] ?? 0)) ?></td>
          <td><?= e($fmtN($w['cache_read_tokens'] ?? 0)) ?></td>
          <td><?= e($fmtN($w['reasoning_tokens'] ?? 0)) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <h3><?= te('ai_employees.resources.by_task') ?></h3>
  <div class="table-wrap">
    <table class="data">
      <thead><tr>
        <th><?= te('ai_employees.resources.col.task') ?></th>
        <th><?= te('ai_employees.resources.col.attempts') ?></th>
        <th><?= te('ai_employees.resources.col.failed') ?></th>
        <th><?= te('ai_employees.resources.col.api_calls') ?></th>
        <th><?= te('ai_employees.resources.col.api_errors') ?></th>
        <th><?= te('ai_employees.resources.col.input') ?></th>
        <th><?= te('ai_employees.resources.col.cache_read') ?></th>
        <th><?= te('ai_employees.resources.col.last') ?></th>
      </tr></thead>
      <tbody>
      <?php foreach (($resources['by_task'] ?? []) as $bt): ?>
        <tr>
          <td><a href="/ai-employees/tasks/<?= (int)$bt['task_id'] ?>">#<?= (int)$bt['task_id'] ?></a></td>
          <td><?= e($fmtN($bt['attempts'] ?? 0)) ?></td>
          <td><?= e($fmtN($bt['failed_attempts'] ?? 0)) ?></td>
          <td><?= e($fmtN($bt['api_calls'] ?? 0)) ?></td>
          <td><?= e($fmtN($bt['api_calls_error'] ?? null)) ?></td>
          <td><?= e($fmtN($bt['input_tokens'] ?? 0)) ?></td>
          <td><?= e($fmtN($bt['cache_read_tokens'] ?? 0)) ?></td>
          <td><?= e($fmt((int)($bt['last_at'] ?? 0))) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (($resources['by_task'] ?? []) === []): ?>
        <tr><td colspan="8" class="muted"><?= te('ai_employees.resources.empty') ?></td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
  <h3><?= te('ai_employees.resources.recent') ?></h3>
  <div class="table-wrap">
    <table class="data">
      <thead><tr>
        <th><?= te('ai_employees.resources.col.task') ?></th>
        <th><?= te('ai_employees.resources.col.attempt') ?></th>
        <th><?= te('ai_employees.resources.col.outcome') ?></th>
        <th><?= te('ai_employees.resources.col.model') ?></th>
        <th><?= te('ai_employees.resources.col.api_calls') ?></th>
        <th><?= te('ai_employees.resources.col.api_errors') ?></th>
        <th><?= te('ai_employees.resources.col.input') ?></th>
        <th><?= te('ai_employees.resources.col.cache_read') ?></th>
        <th><?= te('ai_employees.resources.col.last') ?></th>
      </tr></thead>
      <tbody>
      <?php foreach (($resources['recent'] ?? []) as $ru): ?>
        <tr>
          <td><a href="/ai-employees/tasks/<?= (int)$ru['task_id'] ?>">#<?= (int)$ru['task_id'] ?></a></td>
          <td><?= e($fmtN($ru['attempt'] ?? 0)) ?></td>
          <td><span class="badge"><?= e((string)($ru['outcome'] ?? '')) ?></span>
            <?php if ((string)($ru['error_class'] ?? '') !== ''): ?>
              <div class="muted"><?= e((string)$ru['error_class']) ?><?= (string)($ru['error_summary'] ?? '') !== '' ? ': ' . e((string)$ru['error_summary']) : '' ?></div>
            <?php endif; ?>
          </td>
          <td><?= e(trim((string)($ru['provider'] ?? '') . ' / ' . (string)($ru['model'] ?? ''), ' /')) ?></td>
          <td><?= e($fmtN($ru['api_calls'] ?? 0)) ?></td>
          <td><?= e($fmtN($ru['api_calls_error'] ?? null)) ?></td>
          <td><?= e($fmtN($ru['input_tokens'] ?? 0)) ?></td>
          <td><?= e($fmtN($ru['cache_read_tokens'] ?? 0)) ?></td>
          <td><?= e($fmt((int)($ru['created_at'] ?? 0))) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (($resources['recent'] ?? []) === []): ?>
        <tr><td colspan="9" class="muted"><?= te('ai_employees.resources.empty') ?></td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<!-- JOURNAL -->
<section id="journal" class="ai-emp-section">
  <h2><?= te('ai_employees.tab.journal') ?></h2>
  <ul class="ai-emp-list">
    <?php foreach ($journal as $j): ?>
      <li>
        <span class="muted"><?= e($fmt((int)$j['CREATED_AT'])) ?></span>
        <span class="badge"><?= e((string)$j['ENTRY_TYPE']) ?></span>
        <strong><?= e((string)$j['TITLE']) ?></strong>
        <?php if ((string)$j['SUMMARY_MD'] !== ''): ?><div class="muted"><?= e(mb_substr((string)$j['SUMMARY_MD'], 0, 400)) ?></div><?php endif; ?>
      </li>
    <?php endforeach; ?>
    <?php if ($journal === []): ?><li class="muted"><?= te('ai_employees.journal.empty') ?></li><?php endif; ?>
  </ul>
</section>

<!-- APPROVALS -->
<section id="approvals" class="ai-emp-section">
  <h2><?= te('ai_employees.tab.approvals') ?></h2>
  <ul class="ai-emp-list">
    <?php foreach ($approvals as $a): ?>
      <li>
        <span class="badge"><?= e((string)$a['STATUS']) ?></span>
        <strong><?= e((string)$a['TITLE']) ?></strong>
        <span class="muted"><?= e((string)$a['CATEGORY']) ?> · <?= e($fmt((int)$a['CREATED_AT'])) ?></span>
        <?php if ((string)$a['MANAGER_DECISION_NOTE'] !== ''): ?><div class="muted"><?= e((string)$a['MANAGER_DECISION_NOTE']) ?></div><?php endif; ?>
        <?php if ($canManage && (string)$a['STATUS'] === 'pending'): ?>
        <form method="post" action="/ai-employees/<?= $id ?>" class="inline-form">
          <input type="hidden" name="action" value="approval_decide">
          <input type="hidden" name="approval_id" value="<?= (int)$a['ID'] ?>">
          <input type="text" name="note" maxlength="500" placeholder="<?= te('ai_employees.inbox.note') ?>">
          <button class="btn-primary" name="decision" value="approve" type="submit"><?= te('ai_employees.inbox.approve') ?></button>
          <button class="btn-secondary" name="decision" value="reject" type="submit"><?= te('ai_employees.inbox.reject') ?></button>
        </form>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
    <?php if ($approvals === []): ?><li class="muted"><?= te('ai_employees.approvals.empty') ?></li><?php endif; ?>
  </ul>
</section>

<!-- ACCESS -->
<section id="access" class="ai-emp-section">
  <h2><?= te('ai_employees.tab.access') ?></h2>
  <p class="muted"><?= te('ai_employees.access.lead') ?></p>
  <dl class="ai-emp-dl">
    <dt><?= te('ai_employees.access.endpoint') ?></dt><dd><code>/llm/mcp</code> · <code>/llm/api/tools/call</code> · <code><?= e($endpointBase) ?>/*</code></dd>
    <dt><?= te('ai_employees.access.grant') ?></dt><dd><code>ai_employees.self</code></dd>
  </dl>
  <p>
    <a class="btn-secondary" href="/ai-employees/<?= $id ?>/connection-pack"><?= te('ai_employees.access.pack') ?></a>
    <span class="muted"><?= te('ai_employees.access.pack_hint') ?></span>
  </p>
  <?php if ($canManage): $edgeHosts = AiEmpProvision::availableHosts(); if ($edgeHosts !== []): ?>
  <form method="post" action="/ai-employees/<?= $id ?>" class="inline-form" style="margin:0.75rem 0;display:flex;gap:0.5rem;flex-wrap:wrap;align-items:center;">
    <?= Csrf::field() ?>
    <input type="hidden" name="action" value="edge_provision">
    <select name="host_id" aria-label="<?= te('ai_employees.access.edge_host') ?>">
      <?php foreach ($edgeHosts as $eh): ?>
        <option value="<?= (int)$eh['ID'] ?>"><?= e((string)$eh['NAME']) ?></option>
      <?php endforeach; ?>
    </select>
    <label style="display:inline-flex;align-items:center;gap:0.25rem;">
      <input type="checkbox" name="rotate_token" value="1">
      <?= te('ai_employees.access.edge_rotate') ?>
    </label>
    <button type="submit" class="btn-primary"><?= te('ai_employees.access.edge_provision') ?></button>
  </form>
  <?php endif; endif; ?>
  <div class="table-wrap">
    <table class="data">
      <thead><tr>
        <th><?= te('ai_employees.access.col.label') ?></th>
        <th><?= te('ai_employees.access.col.prefix') ?></th>
        <th><?= te('ai_employees.access.col.last_used') ?></th>
        <th><?= te('ai_employees.access.col.expires') ?></th>
        <th><?= te('ai_employees.access.col.state') ?></th>
        <?php if ($canManage): ?><th></th><?php endif; ?>
      </tr></thead>
      <tbody>
      <?php foreach ($tokens as $t): $revoked = (int)$t['REVOKED_AT'] > 0; ?>
        <tr>
          <td><?= e((string)$t['LABEL']) ?></td>
          <td><code><?= e((string)$t['TOKEN_PREFIX']) ?>…</code></td>
          <td class="muted"><?= e($fmt((int)$t['LAST_USED_AT'])) ?></td>
          <td class="muted"><?= e($fmt((int)$t['EXPIRES_AT'])) ?></td>
          <td><?= $revoked ? te('ai_employees.access.revoked') : te('ai_employees.access.active') ?></td>
          <?php if ($canManage): ?>
          <td>
            <?php if (!$revoked): ?>
            <form method="post" action="/ai-employees/<?= $id ?>" class="inline-form">
              <input type="hidden" name="action" value="token_revoke">
              <input type="hidden" name="token_id" value="<?= (int)$t['ID'] ?>">
              <button class="btn-link" type="submit"><?= te('ai_employees.access.revoke') ?></button>
            </form>
            <?php endif; ?>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      <?php if ($tokens === []): ?><tr><td colspan="6" class="muted"><?= te('ai_employees.access.empty') ?></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php if ($canManage): ?>
  <form method="post" action="/ai-employees/<?= $id ?>" class="form-grid">
    <input type="hidden" name="action" value="token_issue">
    <label><?= te('ai_employees.access.label') ?><input name="label" maxlength="191" value="runtime"></label>
    <label><?= te('ai_employees.access.days') ?><input name="days" type="number" min="1" max="3650" value="180"></label>
    <label><?= te('ai_employees.access.scopes') ?>
      <select name="scopes">
        <option value="ops.read ops.write">ops.read ops.write</option>
        <option value="ops.read">ops.read</option>
      </select>
    </label>
    <div class="page-actions"><button class="btn-primary" type="submit"><?= te('ai_employees.access.issue') ?></button></div>
  </form>
  <?php endif; ?>
</section>
