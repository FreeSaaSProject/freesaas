<?php
declare(strict_types=1);

/**
 * Soft CRM card blocks: list deal/company documents + quick create/share links.
 */
final class DocsCrmUi
{
    /** Commercial (non-medical) templates suitable for CRM create shortcuts. */
    public static function commercialDefs(): array
    {
        if (!DocsDefsRepository::tableReady()) {
            return [];
        }
        $out = [];
        foreach (DocsDefsRepository::listAll(true) as $d) {
            if (DocsDefsRepository::isMedicalKind((string)$d['kind'])) {
                continue;
            }
            $out[] = $d;
        }
        return $out;
    }

    /**
     * @param list<array<string,mixed>> $docs
     * @param list<array<string,mixed>> $defs
     */
    public static function sectionHtml(
        array $docs,
        array $defs,
        int $companyId,
        int $dealId,
        int $clientId,
        bool $canEdit,
        bool $canShare
    ): string {
        ob_start();
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        $base = $host !== '' ? $scheme . '://' . $host : '';
        $filled = $docs !== [];
        $tag = $filled ? 'section' : 'details';
        ?>
<<?= $tag ?> class="crm-panel docs-crm-panel<?= $filled ? '' : ' crm-panel-fold' ?>">
  <?php if ($filled): ?>
  <h2><?= te('docs.crm.section_title') ?></h2>
  <?php else: ?>
  <summary class="crm-panel-fold-sum"><span class="crm-panel-fold-title"><?= te('docs.crm.section_title') ?></span><span class="muted"><?= te('docs.crm.empty') ?></span></summary>
  <?php endif; ?>
  <ul class="crm-list">
    <?php foreach ($docs as $doc):
        $docId = (int)$doc['id'];
        $shareTok = (string)($doc['share_token'] ?? '');
        $shareUrl = ($shareTok !== '' && $base !== '') ? $base . '/documents/s/' . $shareTok : '';
        $acked = (int)($doc['dt_client_ack'] ?? 0) > 0;
        ?>
      <li>
        <div>
          <a href="/documents/<?= $docId ?>/edit"><strong><?= e((string)$doc['def_name']) ?> #<?= $docId ?></strong></a>
          <span class="muted">· <?= e(DocsDefsRepository::kindLabel((string)$doc['kind'])) ?></span>
          <span class="muted">· <?= e((string)$doc['status']) ?></span>
          <?php if ($acked): ?>
            <span class="badge"><?= te('docs.share.acked_title') ?></span>
          <?php endif; ?>
        </div>
        <div class="docs-crm-actions">
          <a class="btn-sm" href="/documents/<?= $docId ?>/edit"><?= te('core.common.edit') ?></a>
          <a class="btn-sm" href="/documents/<?= $docId ?>/print" target="_blank" rel="noopener"><?= te('docs.edit.print') ?></a>
          <?php if ($shareUrl !== ''): ?>
            <input class="crm-copy-url" readonly value="<?= e($shareUrl) ?>" onclick="this.select()" aria-label="<?= te('docs.share.open') ?>">
          <?php elseif ($canShare && $canEdit && !DocsDefsRepository::isMedicalKind((string)$doc['kind'])): ?>
            <form method="post" action="/documents/<?= $docId ?>/edit" style="display:inline">
              <button class="btn-sm" type="submit" name="action" value="share_create"><?= te('docs.share.create') ?></button>
            </form>
          <?php endif; ?>
        </div>
      </li>
    <?php endforeach; ?>
    <?php if ($docs === []): ?>
      <li class="muted"><?= te('docs.crm.empty') ?></li>
    <?php endif; ?>
  </ul>
  <?php if ($canEdit && $defs !== []): ?>
    <details class="crm-add-contact"<?= $docs === [] ? ' open' : '' ?>>
      <summary><?= te('docs.crm.create') ?></summary>
      <form method="get" action="/documents/new" class="crm-inline-form">
        <?php if ($clientId > 0): ?><input type="hidden" name="client" value="<?= $clientId ?>"><?php endif; ?>
        <?php if ($companyId > 0): ?><input type="hidden" name="company_id" value="<?= $companyId ?>"><?php endif; ?>
        <?php if ($dealId > 0): ?><input type="hidden" name="deal_id" value="<?= $dealId ?>"><?php endif; ?>
        <label><?= te('docs.crm.template') ?>
          <select name="def" required>
            <?php foreach ($defs as $d): ?>
              <option value="<?= (int)$d['id'] ?>"><?= e((string)$d['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <button class="btn-primary" type="submit"><?= te('docs.crm.create_submit') ?></button>
      </form>
    </details>
  <?php elseif ($canEdit): ?>
    <p class="muted"><?= te('docs.crm.no_templates') ?> <a href="/documents/defs"><?= te('docs.menu.defs') ?></a></p>
  <?php endif; ?>
</<?= $tag ?>>
        <?php
        return (string)ob_get_clean();
    }

    public static function primaryClientId(int $dealId, int $companyId): int
    {
        // Composite PK tables — no surrogate `id` (ORDER BY id → 42S22 / fake «need migrations» gate).
        if ($dealId > 0 && Database::tableExists('base_crm_deal_contacts')) {
            $st = Database::pdo()->prepare(
                'SELECT client_id FROM base_crm_deal_contacts WHERE deal_id = ? ORDER BY is_primary DESC, client_id ASC LIMIT 1'
            );
            $st->execute([$dealId]);
            $id = (int)$st->fetchColumn();
            if ($id > 0) {
                return $id;
            }
        }
        if ($companyId > 0 && Database::tableExists('base_crm_company_contacts')) {
            $st = Database::pdo()->prepare(
                'SELECT client_id FROM base_crm_company_contacts WHERE company_id = ? ORDER BY is_primary DESC, client_id ASC LIMIT 1'
            );
            $st->execute([$companyId]);
            return (int)$st->fetchColumn();
        }
        return 0;
    }
}
