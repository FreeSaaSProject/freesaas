<?php
declare(strict_types=1);

/** Inbound messenger leads start at UNVERIFIED (before NEW) on the Leads pipeline. */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_crm_pipelines') || !Database::tableExists('base_crm_stages')) {
        return;
    }
    $st = $pdo->prepare(
        "SELECT id FROM base_crm_pipelines WHERE kind = 'lead' AND name = 'Leads' LIMIT 1"
    );
    $st->execute();
    $pipeId = (int)($st->fetchColumn() ?: 0);
    if ($pipeId < 1) {
        return;
    }
    $chk = $pdo->prepare(
        'SELECT id FROM base_crm_stages WHERE pipeline_id = ? AND code = ? LIMIT 1'
    );
    $chk->execute([$pipeId, 'UNVERIFIED']);
    if ((int)($chk->fetchColumn() ?: 0) > 0) {
        return;
    }
    $pdo->prepare(
        'INSERT INTO base_crm_stages (pipeline_id, name, code, semantic, sort_order, enabled)
         VALUES (?,?,?,?,?,1)'
    )->execute([$pipeId, 'Unverified', 'UNVERIFIED', 'P', 5]);
};
