<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/AppLog.php';
require_once __DIR__ . '/Secrets.php';
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/SecretsSweep.php';
require_once __DIR__ . '/AppRuntime.php';
require_once __DIR__ . '/EntityLinks.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/EventBus.php';
require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/I18n.php';
require_once __DIR__ . '/ModuleManager.php';
require_once __DIR__ . '/Router.php';
require_once __DIR__ . '/View.php';
require_once __DIR__ . '/Assets.php';
require_once __DIR__ . '/ListQuery.php';
require_once __DIR__ . '/NavContext.php';
require_once __DIR__ . '/BulkActions.php';
require_once __DIR__ . '/EntityDelete.php';
require_once __DIR__ . '/SchemaMigrator.php';
require_once __DIR__ . '/Db/_load.php';
require_once __DIR__ . '/DbTools.php';
require_once __DIR__ . '/LongJob/_load.php';
require_once __DIR__ . '/LongJob.php';
require_once __DIR__ . '/StreamProgress.php';
require_once __DIR__ . '/DataMigrator.php';
require_once __DIR__ . '/StageTiming.php';
require_once __DIR__ . '/Cli.php';
require_once __DIR__ . '/Health.php';
require_once __DIR__ . '/AgentCoverage.php';
require_once __DIR__ . '/Cron.php';
require_once __DIR__ . '/FtpClient.php';
require_once __DIR__ . '/ModuleValidator.php';
require_once __DIR__ . '/ModuleCatalog.php';
require_once __DIR__ . '/ModuleIcons.php';
require_once __DIR__ . '/ModuleScaffold.php';
require_once __DIR__ . '/AgentOps.php';
require_once __DIR__ . '/SetupKey.php';
require_once __DIR__ . '/Csrf.php';
require_once __DIR__ . '/SafeHttp.php';
require_once __DIR__ . '/EdgeHostClient.php';
require_once __DIR__ . '/EdgeHosts.php';
require_once __DIR__ . '/AgentAuth.php';
// Thin demo guards only (readonly / auto-login / fail-closed modules). Fat seed lives in modules/demo.
require_once __DIR__ . '/DemoMode.php';
require_once __DIR__ . '/StandbyMode.php';

require_once __DIR__ . '/AgentHttpCaptureSignal.php';
require_once __DIR__ . '/AgentHttp.php';
require_once __DIR__ . '/Update/_load.php';
require_once __DIR__ . '/UpdateEngine.php';

// Status flags registry used by product modules during boot (before core routes).
require_once dirname(__DIR__) . '/modules/core/lib/StatusesRepository.php';
require_once dirname(__DIR__) . '/modules/core/lib/UsersRepository.php';

StageTiming::reset(microtime(true));

Config::load(base_path('cfg/config.ini'));
AppRuntime::boot();
StageTiming::mark('Config');

$tz = (string)Config::get('app', 'timezone', 'UTC');
@date_default_timezone_set($tz);

Auth::startSession();
I18n::bootFromRequest();
ModuleManager::discover();
ModuleManager::bootEnabled();
StageTiming::mark('Bootstrap & modules');

try {
    if (Database::tableExists('base_modules')) {
        ModuleManager::syncRegistry();
    }
} catch (Throwable $e) {
    // DB may not be ready before first schema migrate / static CI without MySQL.
    $msg = $e->getMessage();
    if (stripos($msg, '2002') === false && stripos($msg, 'Connection refused') === false) {
        AppLog::warn('bootstrap', $msg);
    }
}

// Demo stands only (app.demo_auto_login); no-op when flags off / CLI / already signed in.
try {
    DemoMode::maybeAutoLogin();
} catch (Throwable $e) {
    AppLog::warn('demo', 'auto-login: ' . $e->getMessage());
}
