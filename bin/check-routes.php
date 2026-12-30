#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Public route allow-list lock (CI / pre-PR).
 *
 * Runtime Health::platform.route_auth only catches public+permission/capability and /db.
 * This check fails when a new public route appears without an allow-list entry, or when
 * named locks (/db not public; bot webhooks POST-only) are broken.
 *
 * Enable all modules in cfg/config.ini before running (CI does this).
 *
 * Public routes from private/gitignored packs (default: fp_berd; extra via PRIVATE_MODULES)
 * are skipped — they are not part of the public monorepo surface.
 *
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

$privateModules = ['fp_berd' => true];
$privateEnv = getenv('PRIVATE_MODULES');
if (is_string($privateEnv)) {
    foreach (explode(',', $privateEnv) as $p) {
        $p = trim($p);
        if ($p !== '' && preg_match('/^[a-z][a-z0-9_]*$/', $p)) {
            $privateModules[$p] = true;
        }
    }
}

/**
 * Allow-list of public routes. Key = path pattern as registered.
 * value: methods (uppercase) + short why (for humans / PR review).
 *
 * @var array<string, array{methods: list<string>, why: string}>
 */
$allowed = [
    // Admin auth
    '/login' => ['methods' => ['GET', 'POST'], 'why' => 'staff login form'],
    '/login/t/{token}' => ['methods' => ['GET'], 'why' => 'one-time login link'],
    '/locale' => ['methods' => ['GET', 'POST'], 'why' => 'locale switch + redirect'],
    '/health' => ['methods' => ['GET'], 'why' => 'liveness probe (no secrets)'],

    // Platform agent HTTP (token / setup.key gated in handler)
    '/agent' => ['methods' => ['GET'], 'why' => 'agent catalog'],
    '/agent/bootstrap' => ['methods' => ['POST'], 'why' => 'virgin bootstrap'],
    '/agent/bootstrap-from-backup' => ['methods' => ['POST'], 'why' => 'empty-DB deploy from backup pack'],
    '/agent/rescue' => ['methods' => ['POST'], 'why' => 'break-glass rescue'],
    '/agent/system/status' => ['methods' => ['GET'], 'why' => 'agent system status'],
    '/agent/doctor' => ['methods' => ['GET'], 'why' => 'agent doctor'],
    '/agent/disk' => ['methods' => ['GET'], 'why' => 'agent disk usage snapshot'],
    '/agent/health' => ['methods' => ['GET'], 'why' => 'agent health'],
    '/agent/validate' => ['methods' => ['GET'], 'why' => 'agent validate all'],
    '/agent/i18n' => ['methods' => ['GET'], 'why' => 'agent i18n'],
    '/agent/locale' => ['methods' => ['GET'], 'why' => 'agent locale list'],
    '/agent/locale/validate' => ['methods' => ['GET'], 'why' => 'agent locale validate'],
    '/agent/modules' => ['methods' => ['GET'], 'why' => 'agent modules list'],
    '/agent/modules/{id}' => ['methods' => ['GET'], 'why' => 'agent module inspect'],
    '/agent/modules/{id}/enable' => ['methods' => ['POST'], 'why' => 'agent module enable'],
    '/agent/timetrack/ingest' => ['methods' => ['POST'], 'why' => 'timetrack device-token (fstt_*) batch ingest'],
    '/agent/messages/hello' => ['methods' => ['GET'], 'why' => 'messages device-token (fsmg_*) hello'],
    '/agent/messages/sync' => ['methods' => ['POST'], 'why' => 'messages device-token (fsmg_*) history sync'],
    '/agent/messages/events' => ['methods' => ['POST'], 'why' => 'messages device-token (fsmg_*) live events'],
    '/agent/messages/outbox' => ['methods' => ['GET'], 'why' => 'messages device-token (fsmg_*) outbound lease'],
    '/agent/messages/ack' => ['methods' => ['POST'], 'why' => 'messages device-token (fsmg_*) send acknowledgement'],
    '/agent/timetrack/status' => ['methods' => ['GET'], 'why' => 'timetrack device-token (fstt_*) status probe'],
    '/agent/timetrack/devices' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token timetrack device provisioning'],
    '/agent/modules/{id}/activate' => ['methods' => ['GET', 'POST'], 'why' => 'agent module activate snapshot/apply'],
    '/agent/modules/{id}/disable' => ['methods' => ['POST'], 'why' => 'agent module disable'],
    '/agent/modules/{id}/install' => ['methods' => ['POST'], 'why' => 'agent module install'],
    '/agent/modules/{id}/uninstall' => ['methods' => ['POST'], 'why' => 'agent module uninstall'],
    '/agent/modules/{id}/validate' => ['methods' => ['GET'], 'why' => 'agent module validate'],
    '/agent/packages/import' => ['methods' => ['POST'], 'why' => 'local zip import module/theme/appearance_pack'],
    '/agent/packages/export' => ['methods' => ['GET'], 'why' => 'local zip export module/theme/appearance_pack'],
    '/agent/terminals/onec-map-diag' => ['methods' => ['GET'], 'why' => 'agent_token terminals 1C client map diagnostics'],
    '/agent/terminals/tickets-reimport' => ['methods' => ['POST'], 'why' => 'agent_token terminals tickets reimport'],
    '/agent/db' => ['methods' => ['GET'], 'why' => 'agent db status'],
    '/agent/db/migrate' => ['methods' => ['GET'], 'why' => 'agent migrate status'],
    '/agent/db/migrate/run' => ['methods' => ['POST'], 'why' => 'agent migrate run'],
    '/agent/db/data-migrate' => ['methods' => ['GET'], 'why' => 'agent data migrator catalog'],
    '/agent/db/data-migrate/run' => ['methods' => ['POST'], 'why' => 'agent data migrator run one'],
    '/agent/db/dumps' => ['methods' => ['GET'], 'why' => 'agent dump list'],
    '/agent/db/dump' => ['methods' => ['POST'], 'why' => 'agent dump create'],
    '/agent/db/dump/file' => ['methods' => ['GET'], 'why' => 'agent dump download (header or signed)'],
    '/agent/db/dump/delete' => ['methods' => ['POST'], 'why' => 'agent dump delete'],
    '/agent/db/restore' => ['methods' => ['POST'], 'why' => 'agent restore'],
    '/agent/db/check' => ['methods' => ['POST'], 'why' => 'agent check'],
    '/agent/db/repair' => ['methods' => ['POST'], 'why' => 'agent repair'],
    '/agent/db/optimize' => ['methods' => ['POST'], 'why' => 'agent optimize'],
    '/agent/update' => ['methods' => ['GET'], 'why' => 'agent update status'],
    '/agent/update/check' => ['methods' => ['GET'], 'why' => 'agent update check'],
    '/agent/update/apply' => ['methods' => ['POST'], 'why' => 'agent update apply'],
    '/agent/update/sources' => ['methods' => ['GET', 'POST'], 'why' => 'agent private update sources (module/theme repos)'],
    '/agent/update/conflicts' => ['methods' => ['GET'], 'why' => 'agent update local-edit conflicts'],
    '/agent/update/resolve' => ['methods' => ['POST'], 'why' => 'agent update resolve conflict'],
    '/agent/update/trust' => ['methods' => ['GET', 'POST'], 'why' => 'agent update signature policy + trusted public keys'],
    '/agent/secrets' => ['methods' => ['GET'], 'why' => 'agent stored-credentials status (counts only)'],
    '/agent/secrets/seal' => ['methods' => ['POST'], 'why' => 'agent seal stored credentials (dry run unless apply=1)'],
    '/agent/secrets/unseal' => ['methods' => ['POST'], 'why' => 'agent unseal stored credentials (dry run unless apply=1)'],

    // Cron / hard ticks (agent_token in handler)
    '/cron/tick' => ['methods' => ['POST', 'GET'], 'why' => 'platform cron tick'],
    '/cron/status' => ['methods' => ['GET'], 'why' => 'cron registry status'],

    // Demo stand public catalog for marketing site (only when demo_readonly)
    '/demo-modules.json' => ['methods' => ['GET', 'OPTIONS'], 'why' => 'demo module flags JSON (CORS freesaas.ru)'],
    '/core/jobs/habits-reminders' => ['methods' => ['POST', 'GET'], 'why' => 'habits reminder worker'],

    // Storefront (sites)
    '/shop' => ['methods' => ['GET', 'POST'], 'why' => 'storefront catalog'],
    '/shop/{id}' => ['methods' => ['GET', 'POST'], 'why' => 'storefront product'],
    '/shop/c/{id}' => ['methods' => ['GET', 'POST'], 'why' => 'storefront category'],
    '/cart' => ['methods' => ['GET', 'POST'], 'why' => 'storefront cart'],
    '/cart/availability' => ['methods' => ['GET'], 'why' => 'cart slot availability'],
    '/cart/checkout' => ['methods' => ['POST'], 'why' => 'cart checkout'],
    '/certificates/cart/apply' => ['methods' => ['POST'], 'why' => 'storefront certificate CODE apply'],
    '/certificates/cart/reset' => ['methods' => ['POST'], 'why' => 'storefront certificate CODE clear'],
    '/promo/{code}' => ['methods' => ['GET'], 'why' => 'promo redirect'],

    // Floor NFC shell (terminals); frozen query terminalid/braceletid/token
    '/t' => ['methods' => ['GET', 'POST'], 'why' => 'NFC terminal web shell'],

    // KPI live share links (token in path; audience/TTL/revoke enforced in handler)
    '/bi/s/{token}' => ['methods' => ['GET', 'POST'], 'why' => 'BI report family share link (guest or staff)'],

    // Warehouse sticker QR (printed labels → mothersite); guest→/, staff GOOD_USE in handler
    '/qr2.php' => ['methods' => ['GET', 'POST'], 'why' => 'legacy sticker QR scan gate'],
    // Optional anonymous A4 print (handler 404 unless stickers.public_print_enabled)
    '/stickers/printstickers' => ['methods' => ['GET'], 'why' => 'optional anonymous sticker A4 print sheet'],
    // Document archive QR (handler 404 unless docs.qr_archive; no PII; POST sign needs session + docs.sign)
    '/documents/qr/{hash}' => ['methods' => ['GET', 'POST'], 'why' => 'printed document archive check / archivist sign'],
    // Public client share link for non-medical documents (token-gated; medical kinds 404)
    '/documents/s/{token}' => ['methods' => ['GET', 'POST'], 'why' => 'client document review and acknowledgement via secret token'],

    // LikeSpa legacy drop-in APIs (handlers 503 unless legacy_api_enabled)
    '/api_termy.php' => ['methods' => ['GET'], 'why' => 'Termy order-mode booking drop-in'],
    '/api.php' => ['methods' => ['GET'], 'why' => 'legacy booking/terminal API drop-in'],
    '/api1c.php' => ['methods' => ['GET', 'POST', 'PUT', 'PATCH'], 'why' => '1C reverse proxy drop-in'],
    '/api1c.php/{*path}' => ['methods' => ['GET', 'POST', 'PUT', 'PATCH'], 'why' => '1C proxy PATH_INFO (client_by_card, …)'],
    '/robots.txt' => ['methods' => ['GET'], 'why' => 'SEO robots'],
    '/sitemap.xml' => ['methods' => ['GET'], 'why' => 'SEO sitemap'],

    // Bots webhooks (secret in handler; POST-only lock below)
    '/bots/webhook/telegram/{channel}' => ['methods' => ['POST'], 'why' => 'Telegram webhook'],
    '/bots/webhook/max/{channel}' => ['methods' => ['POST'], 'why' => 'Max webhook'],
    '/assistant-groups/webhook/max' => ['methods' => ['POST'], 'why' => 'Max group assistant webhook'],

    // Surface A module repair (agent_token gated in agent_api.php)
    '/agent/bots/settings' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token bots settings'],
    '/agent/bots/registry' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token bots registry (dedicated bots)'],
    '/agent/bots/test' => ['methods' => ['POST'], 'why' => 'agent_token bot token probe / test message'],
    '/agent/bots/webhook/subscribe' => ['methods' => ['POST'], 'why' => 'agent_token bots subscribe'],
    '/agent/bots/link-code' => ['methods' => ['POST'], 'why' => 'agent_token bots link-code'],
    '/agent/bots/unlink' => ['methods' => ['POST'], 'why' => 'agent_token bots unlink'],
    '/agent/mail/settings' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token mail settings'],
    '/agent/ai-employees/settings' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token ai_employees OpenRouter/QA budget settings'],
    '/agent/mail/test' => ['methods' => ['POST'], 'why' => 'agent_token mail test send'],
    '/agent/mail/sends' => ['methods' => ['GET'], 'why' => 'agent_token mail queue list'],
    '/agent/advisor' => ['methods' => ['GET'], 'why' => 'agent_token advisor recommendations list'],
    '/agent/notify/status' => ['methods' => ['GET'], 'why' => 'agent_token notify health'],
    '/agent/notify/catalog' => ['methods' => ['GET'], 'why' => 'agent_token notify catalog'],
    '/agent/notify/rules' => ['methods' => ['GET'], 'why' => 'agent_token notify rules list'],
    '/agent/notify/rules/get' => ['methods' => ['GET'], 'why' => 'agent_token notify rule get'],
    '/agent/notify/rules/save' => ['methods' => ['POST'], 'why' => 'agent_token notify rule save'],
    '/agent/notify/rules/delete' => ['methods' => ['POST'], 'why' => 'agent_token notify rule delete'],
    '/agent/notify/rules/test' => ['methods' => ['POST'], 'why' => 'agent_token notify rule dry-run'],
    '/agent/notify/settings' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token notify settings'],
    '/agent/notify/chats' => ['methods' => ['GET'], 'why' => 'agent_token notify known chats'],
    '/agent/notify/journal' => ['methods' => ['GET'], 'why' => 'agent_token notify journal'],
    '/agent/notify/tasks' => ['methods' => ['GET'], 'why' => 'agent_token notify tasks'],
    '/agent/notify/tasks/resolve' => ['methods' => ['POST'], 'why' => 'agent_token notify task resolve'],
    '/agent/notify/send' => ['methods' => ['POST'], 'why' => 'agent_token notify one-shot send'],
    '/agent/notify/presets' => ['methods' => ['GET'], 'why' => 'agent_token notify rule preset packs'],
    '/agent/notify/presets/apply' => ['methods' => ['POST'], 'why' => 'agent_token notify apply rule preset'],
    '/agent/notify/legend' => ['methods' => ['GET'], 'why' => 'agent_token notify recipe legend'],
    '/agent/notify/recipes' => ['methods' => ['GET'], 'why' => 'agent_token notify recipes list'],
    '/agent/notify/recipes/get' => ['methods' => ['GET'], 'why' => 'agent_token notify recipe get'],
    '/agent/notify/recipes/validate' => ['methods' => ['POST'], 'why' => 'agent_token notify recipe validate'],
    '/agent/notify/recipes/save' => ['methods' => ['POST'], 'why' => 'agent_token notify recipe save'],
    '/agent/notify/recipes/delete' => ['methods' => ['POST'], 'why' => 'agent_token notify recipe delete'],
    '/agent/notify/recipes/test' => ['methods' => ['POST'], 'why' => 'agent_token notify recipe dry-run'],
    '/agent/notify/recipes/shipped' => ['methods' => ['POST'], 'why' => 'agent_token notify install shipped recipes'],
    '/agent/notify/templates' => ['methods' => ['GET'], 'why' => 'agent_token notify templates list'],
    '/agent/notify/templates/get' => ['methods' => ['GET'], 'why' => 'agent_token notify template get'],
    '/agent/notify/templates/validate' => ['methods' => ['POST'], 'why' => 'agent_token notify template validate'],
    '/agent/notify/templates/preview' => ['methods' => ['POST'], 'why' => 'agent_token notify template preview'],
    '/agent/notify/templates/save' => ['methods' => ['POST'], 'why' => 'agent_token notify template save'],
    '/agent/sms/status' => ['methods' => ['GET'], 'why' => 'agent_token sms health'],
    '/agent/sms/sends' => ['methods' => ['GET'], 'why' => 'agent_token sms queue'],
    '/agent/sms/settings' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token sms settings'],
    '/agent/client-portal/diagnose' => ['methods' => ['GET'], 'why' => 'agent_token client portal diagnose'],
    '/agent/client-portal/password-reset' => ['methods' => ['POST'], 'why' => 'agent_token client portal password reset'],
    '/agent/audio_pipeline/day-diag' => ['methods' => ['GET'], 'why' => 'agent_token audio day diagnose'],
    '/agent/audio_pipeline/day-records' => ['methods' => ['GET'], 'why' => 'agent_token audio day records'],
    '/agent/audio_pipeline/record' => ['methods' => ['GET'], 'why' => 'agent_token audio record+transcription'],
    '/agent/audio_pipeline/collections' => ['methods' => ['GET'], 'why' => 'agent_token audio collections list'],
    '/agent/audio_pipeline/collection' => ['methods' => ['GET'], 'why' => 'agent_token audio collection+datas'],
    '/agent/audio_pipeline/instances' => ['methods' => ['GET'], 'why' => 'agent_token audio key instances'],
    '/agent/audio_pipeline/day-reparse' => ['methods' => ['POST'], 'why' => 'agent_token audio day reparse'],
    '/agent/audio_pipeline/backfill-playtime' => ['methods' => ['POST'], 'why' => 'agent_token audio playtime backfill'],
    '/agent/audio_pipeline/asr-push/status' => ['methods' => ['GET'], 'why' => 'agent_token ASR push workers status'],
    '/agent/audio_pipeline/asr-push/sync' => ['methods' => ['POST'], 'why' => 'agent_token ASR push sync (confirm=1)'],
    '/agent/audio_pipeline/asr-push/config' => ['methods' => ['POST'], 'why' => 'agent_token ASR pull/push switches (confirm=1)'],
    '/agent/audio_pipeline/asr-push/worker' => ['methods' => ['POST'], 'why' => 'agent_token push worker registry (confirm=1)'],
    '/agent/audio_pipeline/media-probe' => ['methods' => ['POST'], 'why' => 'agent_token media probe sync (confirm=1)'],
    '/agent/asr/voice-queue' => ['methods' => ['GET'], 'why' => 'agent_token voice queue diagnose'],
    '/agent/asr/voice-queue/requeue' => ['methods' => ['POST'], 'why' => 'agent_token voice queue requeue (confirm=1)'],
    '/agent/asr/voice-queue/purge' => ['methods' => ['POST'], 'why' => 'agent_token voice queue purge jobs+media (confirm=1)'],
    '/agent/edge-hosts' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token edge workers host registry (confirm=1 on POST)'],
    '/agent/audio_dicts/scripts' => ['methods' => ['GET'], 'why' => 'agent_token audio scripts list'],
    '/agent/audio_dicts/script' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token audio script get/save'],
    '/agent/audio_dicts/script/part' => ['methods' => ['POST'], 'why' => 'agent_token audio script part upsert'],
    '/agent/audio_dicts/script/part/delete' => ['methods' => ['POST'], 'why' => 'agent_token audio script part delete'],
    '/agent/audio_dicts/script/versions' => ['methods' => ['GET'], 'why' => 'agent_token audio script versions list'],
    '/agent/audio_dicts/script/publish' => ['methods' => ['POST'], 'why' => 'agent_token audio script publish/save-into'],
    '/agent/audio_dicts/script/restore' => ['methods' => ['POST'], 'why' => 'agent_token audio script restore version'],
    '/agent/audio_dicts/script/valid-from' => ['methods' => ['POST'], 'why' => 'agent_token audio script version valid_from'],
    '/agent/audio_dicts/script/open' => ['methods' => ['POST'], 'why' => 'agent_token audio script open version into working tree'],
    '/agent/audio_dicts/dicts' => ['methods' => ['GET'], 'why' => 'agent_token audio dicts list'],
    '/agent/audio_dicts/dict' => ['methods' => ['GET'], 'why' => 'agent_token audio dict get'],
    '/agent/audio_dicts/keys' => ['methods' => ['GET'], 'why' => 'agent_token audio keys list'],
    '/agent/audio_dicts/key' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token audio key get/save'],
    '/agent/audio_dicts/keys/check-overlap' => ['methods' => ['GET'], 'why' => 'agent_token audio key overlap check'],
    '/agent/audio_dicts/key/delete' => ['methods' => ['POST'], 'why' => 'agent_token audio key delete'],
    '/agent/audio_reports/day-report' => ['methods' => ['GET'], 'why' => 'agent_token audio day rating report'],
    '/agent/bi/legend' => ['methods' => ['GET'], 'why' => 'agent_token BI legend'],
    '/agent/bi/families' => ['methods' => ['GET'], 'why' => 'agent_token BI families list'],
    '/agent/bi/family' => ['methods' => ['GET'], 'why' => 'agent_token BI family get'],
    '/agent/bi/family/validate' => ['methods' => ['POST'], 'why' => 'agent_token BI family validate'],
    '/agent/bi/family/save' => ['methods' => ['POST'], 'why' => 'agent_token BI family save'],
    '/agent/bi/family/delete' => ['methods' => ['POST'], 'why' => 'agent_token BI family delete'],
    '/agent/bi/run' => ['methods' => ['POST'], 'why' => 'agent_token BI report run'],
    '/agent/sites/hosts' => ['methods' => ['GET'], 'why' => 'agent_token storefront hosts + themes'],
    '/agent/sites/hosts/theme' => ['methods' => ['POST'], 'why' => 'agent_token switch host theme'],
    '/agent/gcal/status' => ['methods' => ['GET'], 'why' => 'agent_token gcal status'],
    '/agent/gcal/settings' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token gcal settings'],
    '/agent/gcal/queue/drain' => ['methods' => ['POST'], 'why' => 'agent_token gcal drain'],
    '/agent/funds/status' => ['methods' => ['GET'], 'why' => 'agent_token funds status'],
    '/agent/funds/tree' => ['methods' => ['GET'], 'why' => 'agent_token funds tree'],
    '/agent/funds/rules' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token funds accrual rules'],
    '/agent/funds/rules/toggle' => ['methods' => ['POST'], 'why' => 'agent_token funds rule toggle'],
    '/agent/funds/rules/delete' => ['methods' => ['POST'], 'why' => 'agent_token funds rule delete'],
    '/agent/funds/accrue' => ['methods' => ['POST'], 'why' => 'agent_token funds accrual run'],
    '/agent/funds/backfill' => ['methods' => ['POST'], 'why' => 'agent_token funds expense backfill'],
    '/agent/funds/type-map' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token funds type map'],
    '/agent/funds/type-map/delete' => ['methods' => ['POST'], 'why' => 'agent_token funds type map delete'],
    '/agent/funds/statement' => ['methods' => ['GET'], 'why' => 'agent_token funds statement'],
    '/agent/funds/transfer' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token funds transfer'],
    '/agent/funds/movements' => ['methods' => ['GET'], 'why' => 'agent_token funds movements'],
    '/agent/funds/settings' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token funds settings (overdraft_mode)'],
    '/agent/budget/status' => ['methods' => ['GET'], 'why' => 'agent_token budget status'],
    '/agent/budget/articles' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token budget articles'],
    '/agent/budget/articles/delete' => ['methods' => ['POST'], 'why' => 'agent_token budget article delete'],
    '/agent/budget/be' => ['methods' => ['GET'], 'why' => 'agent_token budget break-even'],
    '/agent/budget/plan' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token budget month plan'],
    '/agent/budget/history' => ['methods' => ['GET'], 'why' => 'agent_token budget plan-fact history'],
    '/agent/budget/analytics' => ['methods' => ['GET'], 'why' => 'agent_token budget analytics'],
    '/agent/budget/settings' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token budget settings'],
    '/agent/budget/income' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token budget income plan'],
    '/agent/llm/status' => ['methods' => ['GET'], 'why' => 'agent_token llm status'],
    '/agent/llm/tokens' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token llm tokens'],
    '/agent/llm/tokens/delete' => ['methods' => ['POST'], 'why' => 'agent_token llm token delete'],
    '/agent/llm/ping' => ['methods' => ['POST'], 'why' => 'agent_token llm ping'],
    '/agent/llm/usage' => ['methods' => ['GET'], 'why' => 'agent_token llm spending, read only'],
    '/agent/backups/check' => ['methods' => ['GET'], 'why' => 'agent_token backups host readiness'],
    '/agent/backups/cdc' => ['methods' => ['GET'], 'why' => 'agent_token backups CDC status'],
    '/agent/backups/cdc/install' => ['methods' => ['POST'], 'why' => 'agent_token backups CDC install'],
    '/agent/backups/cdc/uninstall' => ['methods' => ['POST'], 'why' => 'agent_token backups CDC uninstall'],
    '/agent/backups/standby' => ['methods' => ['GET'], 'why' => 'agent_token backups standby status'],
    '/agent/backups/standby/sync' => ['methods' => ['POST'], 'why' => 'agent_token backups standby sync'],
    // Replica pull crumbs after wipe (tick_token gated; session user is gone)
    '/backups/replica/tick' => ['methods' => ['POST'], 'why' => 'replica pull job tick_token after base_* wipe'],
    '/agent/banks/status' => ['methods' => ['GET'], 'why' => 'agent_token banks status'],
    '/agent/banks/settings' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token banks settings'],
    '/agent/banks/certs' => ['methods' => ['POST'], 'why' => 'agent_token banks mTLS upload'],
    '/agent/banks/probe' => ['methods' => ['POST'], 'why' => 'agent_token banks OAuth probe'],
    '/agent/banks/csr' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token banks Alfa CSR'],
    '/agent/banks/setup' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token banks setup wizard'],
    '/agent/banks/integrations' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token banks integrations'],
    '/agent/banks/integrations/connect' => ['methods' => ['POST'], 'why' => 'agent_token banks integration connect'],
    '/agent/banks/integrations/probe-scopes' => ['methods' => ['POST'], 'why' => 'agent_token banks scope probe'],

    '/agent/video/status' => ['methods' => ['GET'], 'why' => 'agent_token video status'],
    '/agent/video/settings' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token video settings'],
    '/agent/video/setup' => ['methods' => ['POST'], 'why' => 'agent_token video setup'],
    '/agent/video/alerts' => ['methods' => ['GET'], 'why' => 'agent_token video alerts + appeals'],
    '/agent/video/presence' => ['methods' => ['GET'], 'why' => 'agent_token video camera absence report'],
    '/agent/video/enqueue' => ['methods' => ['POST'], 'why' => 'agent_token video enqueue'],
    '/agent/video/session' => ['methods' => ['POST'], 'why' => 'agent_token video interactive train session'],
    '/agent/audio/video-effects' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token audio video absence effects settings'],

    '/agent/video-label/projects' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token video_label projects'],
    '/agent/video-label/project' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token video_label project get/update'],
    '/agent/video-label/ingest' => ['methods' => ['POST'], 'why' => 'agent_token video_label zip/frames ingest'],
    '/agent/video-label/images' => ['methods' => ['GET'], 'why' => 'agent_token video_label images list'],
    '/agent/pos/ingest' => ['methods' => ['POST'], 'why' => 'agent_token POS/MIS JSON ingest (import hub)'],
    '/agent/pos/rollback' => ['methods' => ['POST'], 'why' => 'agent_token import batch rollback'],
    '/agent/pos/batch' => ['methods' => ['GET'], 'why' => 'agent_token import batch status'],
    '/agent/import/mode' => ['methods' => ['GET'], 'why' => 'agent_token import data mode status'],
    '/agent/import/mode/enter' => ['methods' => ['POST'], 'why' => 'agent_token switch to pseudonymized data mode'],
    '/agent/import/mode/exit' => ['methods' => ['POST'], 'why' => 'agent_token purge pseudonymized data and leave the mode (confirm=purge)'],
    '/agent/import/mode/rotate-key' => ['methods' => ['POST'], 'why' => 'agent_token add a pseudonymization key'],
    '/agent/import/mode/settings' => ['methods' => ['POST'], 'why' => 'agent_token import data mode settings'],

    // OAuth / MCP (llm)
    '/oauth/authorize' => ['methods' => ['GET', 'POST'], 'why' => 'OAuth authorize'],
    '/oauth/token' => ['methods' => ['POST', 'OPTIONS'], 'why' => 'OAuth token'],
    '/oauth/register' => ['methods' => ['POST', 'OPTIONS'], 'why' => 'OAuth dynamic client'],
    '/oauth/revoke' => ['methods' => ['POST', 'OPTIONS'], 'why' => 'OAuth revoke'],
    '/llm/mcp' => ['methods' => ['GET', 'POST', 'DELETE', 'OPTIONS'], 'why' => 'MCP endpoint'],
    '/llm/openapi.json' => ['methods' => ['GET', 'OPTIONS'], 'why' => 'OpenAPI for MCP tools'],
    '/llm/api/tools' => ['methods' => ['GET', 'OPTIONS'], 'why' => 'tools list'],
    '/llm/api/tools/call' => ['methods' => ['POST', 'OPTIONS'], 'why' => 'tools call'],

    // Digital employee self API (fsae_* bearer; adapter Knowledge Pack sync + MCP)
    '/ai-employees/api/approvals' => ['methods' => ['GET', 'POST'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/context' => ['methods' => ['GET'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/goals' => ['methods' => ['GET'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/goals/{id}/progress' => ['methods' => ['POST'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/heartbeat' => ['methods' => ['POST'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/instructions' => ['methods' => ['GET'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/journal' => ['methods' => ['GET', 'POST'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/kb' => ['methods' => ['POST'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/kb/search' => ['methods' => ['GET'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/kb/{id}' => ['methods' => ['GET'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/knowledge/pack' => ['methods' => ['GET'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/knowledge/search' => ['methods' => ['GET'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/memory' => ['methods' => ['POST'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/memory/by-entity' => ['methods' => ['GET'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/memory/changes' => ['methods' => ['GET'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/memory/merge' => ['methods' => ['POST'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/memory/search' => ['methods' => ['GET'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/memory/top' => ['methods' => ['GET'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/memory/{id}' => ['methods' => ['GET'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/memory/{id}/archive' => ['methods' => ['POST'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/memory/{id}/update' => ['methods' => ['POST'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/persona' => ['methods' => ['GET', 'POST'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/skills' => ['methods' => ['POST'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/skills/import' => ['methods' => ['POST'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/skills/search' => ['methods' => ['GET'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/skills/{id}' => ['methods' => ['GET'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/skills/{id}/export' => ['methods' => ['GET'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/skills/{id}/update' => ['methods' => ['POST'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/tasks' => ['methods' => ['GET'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/tasks/claim' => ['methods' => ['POST'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/tasks/{id}/ask' => ['methods' => ['POST'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/tasks/{id}/checkpoint' => ['methods' => ['POST'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/tasks/{id}/complete' => ['methods' => ['POST'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/tasks/{id}/release' => ['methods' => ['POST'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/tasks/{id}/renew' => ['methods' => ['POST'], 'why' => 'ai_employees self API (fsae_ bearer)'],
    '/ai-employees/api/tasks/{id}/usage' => ['methods' => ['POST'], 'why' => 'ai_employees self API (fsae_ bearer; edge usage_report)'],

    '/.well-known/oauth-authorization-server' => ['methods' => ['GET', 'OPTIONS'], 'why' => 'OAuth metadata'],
    '/.well-known/openid-configuration' => ['methods' => ['GET', 'OPTIONS'], 'why' => 'OIDC metadata'],
    '/.well-known/oauth-protected-resource' => ['methods' => ['GET', 'OPTIONS'], 'why' => 'OAuth resource metadata'],
    '/.well-known/freesaas-client.json' => ['methods' => ['GET', 'OPTIONS'], 'why' => 'card of this installation for another FreeSaaS'],
    '/.well-known/oauth-protected-resource/llm/mcp' => ['methods' => ['GET', 'OPTIONS'], 'why' => 'MCP resource metadata'],

    // Public client MCP (client_mcp); anonymous by design, 404/503 unless enabled for the request host
    '/mcp' => ['methods' => ['GET', 'POST', 'DELETE', 'OPTIONS'], 'why' => 'client MCP endpoint (per storefront host)'],
    '/mcp/server-card' => ['methods' => ['GET', 'OPTIONS'], 'why' => 'MCP server card (per storefront host)'],
    // Domain AI catalog (sites aggregator; entries via EventBus sites.ai_catalog, 404 when empty)
    '/.well-known/ai-catalog.json' => ['methods' => ['GET', 'OPTIONS'], 'why' => 'AI catalog (agent discovery)'],
    '/llms.txt' => ['methods' => ['GET'], 'why' => 'site card for LLM readers (llmstxt.org)'],

    // ASR / audio pipeline workers (worker_token in handler)
    '/asr/voice-transcribe/worker' => ['methods' => ['GET', 'POST'], 'why' => 'ASR worker claim'],
    '/asr/voice-transcribe/file' => ['methods' => ['GET', 'POST'], 'why' => 'ASR worker file'],
    '/audio/voice-transcribe/worker' => ['methods' => ['GET', 'POST'], 'why' => 'legacy ASR worker alias'],
    '/audio/voice-transcribe/file' => ['methods' => ['GET', 'POST'], 'why' => 'legacy ASR file alias'],
    '/audio/jobs/ingest' => ['methods' => ['GET', 'POST'], 'why' => 'audio ingest enqueue'],
    '/audio/jobs/ingest/run' => ['methods' => ['GET', 'POST'], 'why' => 'audio ingest sync processor'],
    '/audio/jobs/stem' => ['methods' => ['GET', 'POST'], 'why' => 'audio stem enqueue'],
    '/audio/jobs/stem/run' => ['methods' => ['GET', 'POST'], 'why' => 'audio stem sync processor'],
    '/audio/jobs/collect' => ['methods' => ['GET', 'POST'], 'why' => 'audio collect worker'],
    '/audio/asr/claim' => ['methods' => ['GET', 'POST'], 'why' => 'audio ASR claim'],
    '/audio/asr/result' => ['methods' => ['GET', 'POST'], 'why' => 'audio ASR result'],
    '/audio/asr/chunk-claim' => ['methods' => ['GET', 'POST'], 'why' => 'audio ASR chunk claim'],
    '/audio/asr/chunk-result' => ['methods' => ['GET', 'POST'], 'why' => 'audio ASR chunk result'],
    '/audio/asr/diarize-claim' => ['methods' => ['GET', 'POST'], 'why' => 'audio diarize claim'],
    '/audio/asr/diarize-status' => ['methods' => ['GET', 'POST'], 'why' => 'audio diarize readiness'],
    '/audio/asr/embed-sample-claim' => ['methods' => ['GET', 'POST'], 'why' => 'voice sample embed claim'],
    '/audio/asr/embed-sample-result' => ['methods' => ['GET', 'POST'], 'why' => 'voice sample embed result'],
    '/audio/asr/diarize-result' => ['methods' => ['GET', 'POST'], 'why' => 'audio diarize result'],
    '/audio/asr/asr-dia-status' => ['methods' => ['GET', 'POST'], 'why' => 'asr_dia profiles pack'],
    '/audio/asr/asr-dia-result' => ['methods' => ['GET', 'POST'], 'why' => 'asr_dia result'],

    // Video Mac worker (X-Video-Token)
    '/video/worker/hello' => ['methods' => ['GET', 'POST'], 'why' => 'video worker heartbeat'],
    '/video/worker/claim' => ['methods' => ['GET', 'POST'], 'why' => 'video worker claim'],
    '/video/worker/result' => ['methods' => ['GET', 'POST'], 'why' => 'video worker result'],
    '/video/worker/file' => ['methods' => ['GET', 'POST'], 'why' => 'video worker media download'],
    '/video/worker/frame' => ['methods' => ['GET', 'POST'], 'why' => 'video worker live frame push'],
    '/video/worker/dataset-ingest' => ['methods' => ['GET', 'POST'], 'why' => 'video worker dataset zip ingest'],

    // EGISZ Mac worker (X-Egisz-Token) — N3 SOAP via OpenVPN, disableable
    '/egisz/worker/hello' => ['methods' => ['GET', 'POST'], 'why' => 'egisz worker heartbeat'],
    '/egisz/worker/claim' => ['methods' => ['GET', 'POST'], 'why' => 'egisz worker claim'],
    '/egisz/worker/result' => ['methods' => ['GET', 'POST'], 'why' => 'egisz worker result'],

    // Integration workers / OAuth callbacks
    '/banks/jobs/sync' => ['methods' => ['POST', 'GET'], 'why' => 'banks sync worker'],
    '/terminals/jobs/load' => ['methods' => ['POST', 'GET'], 'why' => 'terminals load worker'],
    '/terminals/jobs/tickets' => ['methods' => ['POST', 'GET'], 'why' => 'terminals tickets worker'],
    '/clientics/jobs/import-clients' => ['methods' => ['POST', 'GET'], 'why' => 'clientics import clients'],
    '/clientics/jobs/import-appointments' => ['methods' => ['POST', 'GET'], 'why' => 'clientics import appointments'],
    '/clientics/jobs/import-refs' => ['methods' => ['POST', 'GET'], 'why' => 'clientics import refs'],
    '/clientics/jobs/outbox' => ['methods' => ['POST', 'GET'], 'why' => 'clientics outbox flush'],
    '/clientics/jobs/inventory' => ['methods' => ['POST', 'GET'], 'why' => 'clientics API inventory'],
    '/clientics/jobs/ping' => ['methods' => ['POST', 'GET'], 'why' => 'clientics ping'],
    '/clientics/webhook' => ['methods' => ['POST', 'GET'], 'why' => 'clientics webhook'],
    '/prodoctorov/webhook' => ['methods' => ['POST'], 'why' => 'ProDoctorov / MedFlex inbound booking webhook (secret-gated)'],
    '/yandex-maps/feed.xml' => ['methods' => ['GET'], 'why' => 'Yandex Business public YML price-list feed (optional token)'],
    '/yandex-maps/webhook' => ['methods' => ['POST'], 'why' => 'Yandex Business Partner API inbound booking webhook (secret-gated)'],
    '/twogis/feed.xml' => ['methods' => ['GET'], 'why' => '2GIS Pro public YML price-list feed (optional token)'],
    '/twogis/webhook' => ['methods' => ['POST'], 'why' => '2GIS Partner API inbound booking webhook (secret-gated)'],
    '/intake/hook/{code}' => ['methods' => ['POST'], 'why' => 'Webhook intake lead (per-source secret: X-Intake-Secret or ?secret=)'],
    '/google-ads/ingest' => ['methods' => ['POST'], 'why' => 'Google Ads Script push (ingest secret or agent token)'],
    '/webanalytics/collect' => ['methods' => ['POST', 'OPTIONS'], 'why' => 'Cookieless web analytics collect (public site key + Origin allowlist)'],
    '/webanalytics/t.js' => ['methods' => ['GET'], 'why' => 'Web analytics tracker script'],
    '/sberzdorovye/api/{action}' => ['methods' => ['GET', 'POST'], 'why' => 'SberZdorovye Partner pull JSON API (token-gated)'],
    '/bitrix/jobs/import' => ['methods' => ['POST', 'GET'], 'why' => 'bitrix import'],
    '/bitrix/jobs/outbox' => ['methods' => ['POST', 'GET'], 'why' => 'bitrix outbox'],
    '/bitrix/jobs/ping' => ['methods' => ['POST', 'GET'], 'why' => 'bitrix ping'],
    '/bitrix/webhook' => ['methods' => ['POST', 'GET'], 'why' => 'bitrix webhook'],
    '/amocrm/jobs/import' => ['methods' => ['POST', 'GET'], 'why' => 'amocrm import'],
    '/amocrm/jobs/outbox' => ['methods' => ['POST', 'GET'], 'why' => 'amocrm outbox'],
    '/amocrm/jobs/ping' => ['methods' => ['POST', 'GET'], 'why' => 'amocrm ping'],
    '/amocrm/webhook' => ['methods' => ['POST', 'GET'], 'why' => 'amocrm webhook'],
    '/yclients/jobs/import-clients' => ['methods' => ['POST', 'GET'], 'why' => 'yclients import'],
    '/yclients/jobs/ping' => ['methods' => ['POST', 'GET'], 'why' => 'yclients ping'],
    '/gcal/oauth' => ['methods' => ['GET'], 'why' => 'Google Calendar OAuth callback'],

    // Respondent questionnaire by personal link (24-char random code; CSRF on POST)
    '/q/{code}' => ['methods' => ['GET', 'POST'], 'why' => 'poll invite public fill'],

    // Needs configurator: site widget (host switch, CSRF + per-IP limit on POST) and signed deal link
    '/configurator' => ['methods' => ['GET'], 'why' => 'configurator ready page (storefront host with the switch on; staff preview otherwise 404)'],
    '/configurator/catalog.json' => ['methods' => ['GET'], 'why' => 'configurator customer catalog (storefront host with the switch on, or staff)'],
    '/configurator/request' => ['methods' => ['POST'], 'why' => 'configurator site request → intake lead (CSRF, throttle, honeypot, consent)'],
    '/configurator/d/{token}' => ['methods' => ['GET', 'POST'], 'why' => 'configurator personal deal link (HMAC-signed token; CSRF + throttle on POST)'],

    // Client portal (storefront personal cabinet)
    '/cabinet/login' => ['methods' => ['GET', 'POST'], 'why' => 'client portal login'],
    '/cabinet/logout' => ['methods' => ['GET', 'POST'], 'why' => 'client portal logout'],
    '/cabinet/forgot' => ['methods' => ['GET'], 'why' => 'client portal password forgot (open bots)'],
    '/cabinet/reset' => ['methods' => ['GET', 'POST'], 'why' => 'client portal password reset'],
    '/cabinet' => ['methods' => ['GET', 'POST'], 'why' => 'client portal home'],
    '/cabinet/{section}' => ['methods' => ['GET', 'POST'], 'why' => 'client portal section'],

    // Online acquiring (checkout + provider webhooks)
    '/acquiring/checkout' => ['methods' => ['GET', 'POST'], 'why' => 'create/stub online payment'],
    '/acquiring/webhook/{provider}' => ['methods' => ['POST'], 'why' => 'acquiring provider webhook'],

    // LikeSpa legacy QR landing: messenger bots + staff tip links (storefront, read-only)
    '/m' => ['methods' => ['GET'], 'why' => 'likespa /m messenger + staff tips (legacy QR)'],

    // Course media HMAC download (enrollment-gated in handler)
    '/courses/media/{assetId}' => ['methods' => ['GET'], 'why' => 'signed course media proxy'],
    '/media/o/{id}/{token}' => ['methods' => ['GET'], 'why' => 'public media object stream (token)'],
    '/agent/media/owners' => ['methods' => ['GET'], 'why' => 'agent_token media owners catalog'],
    '/agent/media/for-owner' => ['methods' => ['GET'], 'why' => 'agent_token media list for owner'],
    '/agent/media/upload' => ['methods' => ['POST'], 'why' => 'agent_token media image upload'],
    '/agent/media/meta' => ['methods' => ['POST'], 'why' => 'agent_token media attachment meta patch'],

    // Module agent HTTP (agent_token gated in app/agent_http.php): ai_employees hierarchy, mail MX/pilot, social editorial hub

    // Module agent HTTP (agent_token gated in app/agent_http.php): ai_employees hierarchy, mail MX/pilot, social editorial hub
    '/agent/ai-employees/hierarchy' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token ai_employees ai-employees hierarchy'],
    '/agent/ai-employees/provision' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token ai_employees edge host provision'],
    '/agent/mail/mx' => ['methods' => ['GET'], 'why' => 'agent_token mail mail mx'],
    '/agent/mail/pilot-repair' => ['methods' => ['POST'], 'why' => 'agent_token mail mail pilot-repair'],
    '/agent/social/assets' => ['methods' => ['GET'], 'why' => 'agent_token social social assets'],
    '/agent/social/channels' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token social social channels'],
    '/agent/social/hashtags' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token social social hashtags'],
    '/agent/social/hashtags/update' => ['methods' => ['POST'], 'why' => 'agent_token social hashtags update'],
    '/agent/social/journal' => ['methods' => ['GET'], 'why' => 'agent_token social social journal'],
    '/agent/social/materials' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token social social materials'],
    '/agent/social/materials/batch-get' => ['methods' => ['POST'], 'why' => 'agent_token social social materials batch-get'],
    '/agent/social/materials/bulk-update' => ['methods' => ['POST'], 'why' => 'agent_token social social materials bulk-update'],
    '/agent/social/materials/get' => ['methods' => ['GET'], 'why' => 'agent_token social social materials get'],
    '/agent/social/materials/moderate' => ['methods' => ['POST'], 'why' => 'agent_token social social materials moderate'],
    '/agent/social/materials/summary' => ['methods' => ['GET'], 'why' => 'agent_token social social materials summary'],
    '/agent/social/materials/update' => ['methods' => ['POST'], 'why' => 'agent_token social social materials update'],
    '/agent/social/outbox' => ['methods' => ['GET'], 'why' => 'agent_token social social outbox'],
    '/agent/social/outbox/mark-posted' => ['methods' => ['POST'], 'why' => 'agent_token social social outbox mark-posted'],
    '/agent/social/outbox/retry' => ['methods' => ['POST'], 'why' => 'agent_token social social outbox retry'],
    '/agent/social/policy' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token social social policy'],
    '/agent/social/posts' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token social social posts'],
    '/agent/social/posts/adapt' => ['methods' => ['POST'], 'why' => 'agent_token social social posts adapt'],
    '/agent/social/posts/approve' => ['methods' => ['POST'], 'why' => 'agent_token social social posts approve'],
    '/agent/social/posts/get' => ['methods' => ['GET'], 'why' => 'agent_token social social posts get'],
    '/agent/social/posts/publish' => ['methods' => ['POST'], 'why' => 'agent_token social social posts publish'],
    '/agent/social/posts/schedule' => ['methods' => ['POST'], 'why' => 'agent_token social social posts schedule'],
    '/agent/social/posts/unschedule' => ['methods' => ['POST'], 'why' => 'agent_token social social posts unschedule'],
    '/agent/social/posts/preview' => ['methods' => ['POST'], 'why' => 'agent_token social social posts preview'],
    '/agent/social/posts/preview-link' => ['methods' => ['POST'], 'why' => 'agent_token social social posts preview-link'],
    '/social/preview/{token}' => ['methods' => ['GET'], 'why' => 'public publication preview by signed share-link token (one post, expiring, noindex/no-store)'],
    '/agent/social/posts/update' => ['methods' => ['POST'], 'why' => 'agent_token social social posts update'],
    '/agent/social/relations' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token social social relations'],
    '/agent/social/relations/bulk-create' => ['methods' => ['POST'], 'why' => 'agent_token social social relations bulk-create'],
    '/agent/social/relations/delete' => ['methods' => ['POST'], 'why' => 'agent_token social social relations delete'],
    '/agent/social/series' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token social social series'],
    '/agent/social/series/delete' => ['methods' => ['POST'], 'why' => 'agent_token social social series delete'],
    '/agent/social/series/get' => ['methods' => ['GET'], 'why' => 'agent_token social social series get'],
    '/agent/social/series/update' => ['methods' => ['POST'], 'why' => 'agent_token social social series update'],
    '/agent/social/status' => ['methods' => ['GET'], 'why' => 'agent_token social social status'],
    '/agent/social/tags' => ['methods' => ['GET', 'POST'], 'why' => 'agent_token social social tags'],
    '/agent/social/tags/delete' => ['methods' => ['POST'], 'why' => 'agent_token social social tags delete'],
    '/agent/social/tags/merge' => ['methods' => ['POST'], 'why' => 'agent_token social social tags merge'],
    '/agent/social/tags/update' => ['methods' => ['POST'], 'why' => 'agent_token social social tags update'],
];

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    echo ($ok ? 'OK  ' : 'FAIL ') . $msg . "\n";
    if (!$ok) {
        $failed++;
    }
};

$routes = ModuleManager::routes();

// Named lock: /db must never be public
$dbRoute = $routes['/db'] ?? null;
$assert(!(is_array($dbRoute) && !empty($dbRoute['public'])), '/db is not public');

// Named lock: bot webhooks POST-only when public
foreach (['/bots/webhook/telegram/{channel}', '/bots/webhook/max/{channel}', '/assistant-groups/webhook/max'] as $wh) {
    $r = $routes[$wh] ?? null;
    if (!is_array($r) || empty($r['public'])) {
        continue;
    }
    $methods = array_map('strtoupper', $r['methods'] ?? ['GET']);
    $assert($methods === ['POST'], $wh . ' public methods must be POST-only (got ' . implode(',', $methods) . ')');
}

$public = [];
$skippedPrivate = 0;
foreach ($routes as $path => $route) {
    if (!is_array($route) || empty($route['public'])) {
        continue;
    }
    $mod = (string)($route['module'] ?? '');
    if ($mod !== '' && isset($privateModules[$mod])) {
        $skippedPrivate++;
        continue;
    }
    $methods = array_map('strtoupper', $route['methods'] ?? ['GET']);
    sort($methods);
    $public[$path] = $methods;
}

ksort($public);
$violations = [];

foreach ($public as $path => $methods) {
    if (!isset($allowed[$path])) {
        $violations[] = $path . ' public but not in allow-list (methods=' . implode(',', $methods) . ')';
        continue;
    }
    $want = array_map('strtoupper', $allowed[$path]['methods']);
    sort($want);
    foreach ($methods as $m) {
        if (!in_array($m, $want, true)) {
            $violations[] = $path . ' public method ' . $m . ' not allowed (allow=' . implode(',', $want) . ')';
        }
    }
}

foreach ($violations as $v) {
    $assert(false, $v);
}

$stale = [];
foreach ($allowed as $path => $meta) {
    if (!isset($public[$path])) {
        $stale[] = $path;
    }
}

echo 'public routes: ' . count($public) . "\n";
echo 'allow-list: ' . count($allowed) . "\n";
echo 'violations: ' . count($violations) . "\n";
if ($skippedPrivate > 0) {
    echo 'skipped private-module public routes: ' . $skippedPrivate . "\n";
}
if ($stale !== []) {
    echo 'allow-list entries not currently public (module off or removed): ' . count($stale) . "\n";
    foreach (array_slice($stale, 0, 20) as $p) {
        echo '  stale: ' . $p . "\n";
    }
}

if ($failed > 0) {
    echo "FAILED ($failed)\n";
    exit(1);
}
echo "OK\n";
exit(0);
