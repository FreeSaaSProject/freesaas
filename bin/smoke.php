#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Minimal agent/CI smoke: system + module validate + locale validate + health
 * + check-safe-html / check-csrf / check-password / check-session / check-bots-webhook / check-agent-coverage
 * + check-terminals-floor / check-booking-procedures / check-certificates
 * + check-audio-queue / check-audio-transcripts / check-day-payroll / check-assistant-confirm / check-assistant-relations
 * + check-funds-agent / check-funds-funding / check-crm-agent / check-docs-modules
 * + unit tests (bin/unit.php).
 * PHP lint (`php -l`) and public-route allow-list (`bin/check-routes.php`) run in
 * `.github/workflows/ci.yml` static job — not here (no need for a DB-less lint loop in smoke).
 *
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

$failed = false;
$sections = [];

// system
$dbOk = false;
try {
    Database::pdo()->query('SELECT 1');
    $dbOk = true;
} catch (Throwable $e) {
    $sections['system'] = ['ok' => false, 'error' => $e->getMessage()];
    $failed = true;
}
if ($dbOk) {
    $sections['system'] = [
        'ok' => true,
        'php' => PHP_VERSION,
        'modules' => count(ModuleManager::all()),
        'locale' => I18n::locale(),
    ];
}

// locale
$locale = I18n::validateCatalogs(null);
$sections['locale'] = [
    'ok' => !empty($locale['ok']),
    'totals' => $locale['totals'] ?? [],
    'only_in_counts' => array_map('count', $locale['only_in'] ?? []),
    'missing_used_counts' => array_map('count', $locale['missing_used'] ?? []),
    'module_json_missing' => count($locale['module_json_missing'] ?? []),
];
if (empty($locale['ok'])) {
    $failed = true;
}

$unitLines = [];
$unitCode = 0;
exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/unit.php') . ' --format=json 2>&1',
    $unitLines,
    $unitCode
);
$sections['unit'] = [
    'ok' => $unitCode === 0,
    'exit' => $unitCode,
];
if ($unitCode !== 0) {
    $failed = true;
    $sections['unit']['output'] = implode("\n", $unitLines);
}

// module validate (errors only; collect count)
$val = ModuleValidator::validateAll();
$errModules = [];
$warnModules = [];
foreach ($val as $row) {
    if (!empty($row['errors'])) {
        $errModules[] = $row['module'];
    }
    if (!empty($row['warnings'])) {
        $warnModules[] = $row['module'];
    }
}
$sections['module_validate'] = [
    'ok' => $errModules === [],
    'modules_with_errors' => $errModules,
    'modules_with_warnings' => $warnModules,
];
if ($errModules !== []) {
    $failed = true;
}

// health
$health = Health::run(null);
$sections['health'] = [
    'ok' => ($health['status'] ?? '') !== 'fail',
    'status' => $health['status'] ?? 'unknown',
    'summary' => $health['summary'] ?? [],
];
if (($health['status'] ?? '') === 'fail') {
    $failed = true;
}

// safe_html XSS regressions (bin/check-safe-html.php)
$safeHtmlLines = [];
$safeHtmlCode = 0;
exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/check-safe-html.php') . ' 2>&1',
    $safeHtmlLines,
    $safeHtmlCode
);
$sections['safe_html'] = [
    'ok' => $safeHtmlCode === 0,
    'exit' => $safeHtmlCode,
];
if ($safeHtmlCode !== 0) {
    $failed = true;
    $sections['safe_html']['output'] = implode("\n", $safeHtmlLines);
}

// CSRF helpers (bin/check-csrf.php)
$csrfLines = [];
$csrfCode = 0;
exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/check-csrf.php') . ' 2>&1',
    $csrfLines,
    $csrfCode
);
$sections['csrf'] = [
    'ok' => $csrfCode === 0,
    'exit' => $csrfCode,
];
if ($csrfCode !== 0) {
    $failed = true;
    $sections['csrf']['output'] = implode("\n", $csrfLines);
}

// Password hash / policy regressions (bin/check-password.php)
$pwLines = [];
$pwCode = 0;
exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/check-password.php') . ' 2>&1',
    $pwLines,
    $pwCode
);
$sections['password'] = [
    'ok' => $pwCode === 0,
    'exit' => $pwCode,
];
if ($pwCode !== 0) {
    $failed = true;
    $sections['password']['output'] = implode("\n", $pwLines);
}

// Session guard / auth_epoch (disposable temp user; never bumps live staff)
$sessionLines = [];
$sessionCode = 0;
exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/check-session.php') . ' 2>&1',
    $sessionLines,
    $sessionCode
);
$sections['session'] = [
    'ok' => $sessionCode === 0,
    'exit' => $sessionCode,
];
if ($sessionCode !== 0) {
    $failed = true;
    $sections['session']['output'] = implode("\n", $sessionLines);
}

// PHP 8.x deprecated calls (curl_close, imagedestroy, …) — bin/check-php-deprecated.php
$depLines = [];
$depCode = 0;
exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/check-php-deprecated.php') . ' 2>&1',
    $depLines,
    $depCode
);
$sections['php_deprecated'] = [
    'ok' => $depCode === 0,
    'exit' => $depCode,
];
if ($depCode !== 0) {
    $failed = true;
    $sections['php_deprecated']['output'] = implode("\n", $depLines);
}

// Bots webhook / link security (bin/check-bots-webhook.php)
$botsLines = [];
$botsCode = 0;
exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/check-bots-webhook.php') . ' 2>&1',
    $botsLines,
    $botsCode
);
$sections['bots_webhook'] = [
    'ok' => $botsCode === 0,
    'exit' => $botsCode,
];
if ($botsCode !== 0) {
    $failed = true;
    $sections['bots_webhook']['output'] = implode("\n", $botsLines);
}

// Agent coverage lock (bin/check-agent-coverage.php): routes/POST actions vs agent.ops baseline
$covLines = [];
$covCode = 0;
exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/check-agent-coverage.php') . ' 2>&1',
    $covLines,
    $covCode
);
$sections['agent_coverage'] = [
    'ok' => $covCode === 0,
    'exit' => $covCode,
];
if ($covCode !== 0) {
    $failed = true;
    $sections['agent_coverage']['output'] = implode("\n", $covLines);
}

// Terminals floor domain smoke (stub book/cancel/claim; skips if no fixtures)
$floorLines = [];
$floorCode = 0;
exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/check-terminals-floor.php') . ' 2>&1',
    $floorLines,
    $floorCode
);
$sections['terminals_floor'] = [
    'ok' => $floorCode === 0,
    'exit' => $floorCode,
];
if ($floorCode !== 0) {
    $failed = true;
    $sections['terminals_floor']['output'] = implode("\n", $floorLines);
}

// Import hub POS ingest / idempotent / rollback (skips if import off)
$importPosLines = [];
$importPosCode = 0;
exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/check-import-pos.php') . ' 2>&1',
    $importPosLines,
    $importPosCode
);
$sections['import_pos'] = [
    'ok' => $importPosCode === 0,
    'exit' => $importPosCode,
];
if ($importPosCode !== 0) {
    $failed = true;
    $sections['import_pos']['output'] = implode("\n", $importPosLines);
}

// Booking procedures: /t chill+time_net, edit exclude, api/api_termy orders
$bookProcLines = [];
$bookProcCode = 0;
exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/check-booking-procedures.php') . ' 2>&1',
    $bookProcLines,
    $bookProcCode
);
$sections['booking_procedures'] = [
    'ok' => $bookProcCode === 0,
    'exit' => $bookProcCode,
];
if ($bookProcCode !== 0) {
    $failed = true;
    $sections['booking_procedures']['output'] = implode("\n", $bookProcLines);
}

// Certificate concurrency / abon undo (skips if module off)
$certLines = [];
$certCode = 0;
exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/check-certificates.php') . ' 2>&1',
    $certLines,
    $certCode
);
$sections['certificates'] = [
    'ok' => $certCode === 0,
    'exit' => $certCode,
];
if ($certCode !== 0) {
    $failed = true;
    $sections['certificates']['output'] = implode("\n", $certLines);
}

$extraChecks = [
    'audio_queue' => 'check-audio-queue.php',
    'audio_transcripts' => 'check-audio-transcripts.php',
    'day_payroll' => 'check-day-payroll.php',
    'assistant_confirm' => 'check-assistant-confirm.php',
    'assistant_relations' => 'check-assistant-relations.php',
    'words' => 'check-words.php',
    'eventbus' => 'check-eventbus.php',
    'funds_agent' => 'check-funds-agent.php',
    'funds_delete' => 'check-funds-delete.php',
    'funds_funding' => 'check-funds-funding.php',
    'funds_overdraft' => 'check-funds-overdraft.php',
    'funds_unconfirmed' => 'check-funds-unconfirmed.php',
    'ledger_period_lock' => 'check-ledger-period-lock.php',
    'budget' => 'check-budget.php',
    'budget_income' => 'check-budget-income.php',
    'rates_budget' => 'check-rates-budget.php',
    'funnel_seed' => 'check-funnel-seed.php',
    'social_schedule' => 'check-social-schedule.php',
    'social_preview' => 'check-social-preview.php',
    'crm_agent' => 'check-crm-agent.php',
    'docs_modules' => 'check-docs-modules.php',
    'oauth_clients' => 'check-oauth-clients.php',
    'sec_oauth' => 'check-sec-oauth.php',
    'sec_agents' => 'check-sec-agents.php',
    'sec_opscope' => 'check-sec-opscope.php',
    'sec_secrets' => 'check-sec-secrets.php',
    'sec_updates' => 'check-sec-updates.php',
    'sec_analytics' => 'check-sec-analytics.php',
    'sec_pseudo' => 'check-sec-pseudo.php',
    'sec_audit' => 'check-sec-audit.php',
    'sec_pii' => 'check-sec-pii.php',
    'sec_config' => 'check-sec-config.php',
    'sec_agent' => 'check-sec-agent.php',
    'sec_csrf_routes' => 'check-sec-csrf-routes.php',
    'sec_tls' => 'check-sec-tls.php',
    'sec_backup' => 'check-sec-backup.php',
    'sec_idor' => 'check-sec-idor.php',
    'sec_egress' => 'check-sec-egress.php',
    'sec_events' => 'check-sec-events.php',
    'sec_patterns' => 'check-sec-patterns.php',
    'onec_hub' => 'check-onec-hub.php',
    'onec_plugins' => 'check-onec-plugins.php',
    'onec_agent' => 'check-onec-agent.php',
    'data_classes' => 'check-data-classes.php',
    'bots_registry' => 'check-bots-registry.php',
    'ai_employees_bot' => 'check-ai-employees-bot.php',
    'memory' => 'check-memory.php',
    'llm_usage' => 'check-llm-usage.php',
    'assistant_bot' => 'check-assistant-bot.php',
    'assistant_groups_files' => 'check-assistant-groups-files.php',
    'mcp_peer' => 'check-mcp-peer.php',
    'stickers_receipt' => 'check-stickers-receipt.php',
    'bi_chart' => 'check-bi-chart.php',
    'factcheck' => 'check-factcheck.php',
    'configurator' => 'check-configurator.php',
    'module_icons' => 'check-module-icons.php',
    'cli_platform' => 'check-cli-platform.php',
];
foreach ($extraChecks as $sec => $script) {
    $scriptPath = dirname(__DIR__) . '/bin/' . $script;
    $src = is_file($scriptPath) ? (string)file_get_contents($scriptPath) : '';
    $missing = [];
    if ($src !== '' && preg_match_all('#modules/([a-z][a-z0-9_]*)/(?:lib|bootstrap\\.php|pages)#', $src, $mm)) {
        foreach (array_unique($mm[1]) as $needId) {
            if ($needId === 'core') {
                continue;
            }
            if (!is_dir(dirname(__DIR__) . '/modules/' . $needId)) {
                $missing[] = $needId;
            }
        }
    }
    if ($src !== '' && preg_match_all('#modules/([a-z][a-z0-9_]*) is not on disk#', $src, $mmSkip)) {
        foreach (array_unique($mmSkip[1]) as $needId) {
            if ($needId === 'core') {
                continue;
            }
            if (!is_dir(dirname(__DIR__) . '/modules/' . $needId)) {
                $missing[] = $needId;
            }
        }
    }
    $missing = array_values(array_unique($missing));
    if ($missing !== []) {
        $sections[$sec] = ['ok' => true, 'exit' => 0, 'skipped' => 'missing modules: ' . implode(',', $missing)];
        continue;
    }
    $lines = [];
    $code = 0;
    exec(
        escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($scriptPath) . ' 2>&1',
        $lines,
        $code
    );
    $sections[$sec] = ['ok' => $code === 0, 'exit' => $code];
    if ($code !== 0) {
        $failed = true;
        $sections[$sec]['output'] = implode("\n", $lines);
    }
}

// Cards of an assistant answer are drawn in the browser; the check needs node.
$node = [];
$nodeCode = 1;
exec('command -v node', $node, $nodeCode);
if (!is_dir(dirname(__DIR__) . '/modules/assistant')) {
    $sections['assistant_cards'] = ['ok' => true, 'exit' => 0, 'output' => 'SKIP modules/assistant is not on disk'];
} elseif ($nodeCode !== 0 || ($node[0] ?? '') === '') {
    $sections['assistant_cards'] = ['ok' => true, 'exit' => 0, 'output' => 'SKIP node not found'];
} else {
    $cardLines = [];
    $cardCode = 0;
    exec(escapeshellarg($node[0]) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/check-assistant-cards.js') . ' 2>&1', $cardLines, $cardCode);
    $sections['assistant_cards'] = ['ok' => $cardCode === 0, 'exit' => $cardCode];
    if ($cardCode !== 0) {
        $failed = true;
        $sections['assistant_cards']['output'] = implode("\n", $cardLines);
    }
}

$out = ['ok' => !$failed, 'sections' => $sections];
if (in_array('--format=json', $argv, true) || in_array('--json', $argv, true)) {
    Cli::setJson(true);
}
Cli::emit($out, $failed ? Cli::EXIT_FAIL : Cli::EXIT_OK);
