<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/SecurityAuditFile.php';
require_once __DIR__ . '/lib/JournalStore.php';
require_once __DIR__ . '/lib/SecurityEventsRepository.php';
require_once __DIR__ . '/lib/SecurityEventLabels.php';
require_once __DIR__ . '/lib/SecurityJournal.php';
require_once __DIR__ . '/lib/SecurityPosture.php';
require_once __DIR__ . '/lib/DataClass.php';
require_once __DIR__ . '/lib/DataPatterns.php';
require_once __DIR__ . '/lib/DataMap.php';
require_once __DIR__ . '/lib/AiEgress.php';
require_once __DIR__ . '/lib/SecurityListeners.php';
require_once __DIR__ . '/lib/SecurityProfiles.php';
require_once __DIR__ . '/lib/SecurityAudit.php';
require_once __DIR__ . '/lib/SecurityReport.php';
require_once __DIR__ . '/lib/SecurityCli.php';
require_once __DIR__ . '/lib/SecurityAccess.php';
require_once __DIR__ . '/lib/SecurityAdvisor.php';
require_once __DIR__ . '/lib/SecurityHub.php';
require_once __DIR__ . '/lib/AgentJournal.php';
require_once __DIR__ . '/lib/ActivityConfig.php';
require_once __DIR__ . '/lib/ActivityTargets.php';
require_once __DIR__ . '/lib/ActivityRollup.php';
require_once __DIR__ . '/lib/ActivityCollector.php';
require_once __DIR__ . '/lib/ActivityRepository.php';
require_once __DIR__ . '/lib/ActivityBiContrib.php';

ActivityConfig::adoptLegacy();

Assets::register('security', [
    'css' => ['security.css', 'activity.css'],
]);

ModuleManager::registerRoute('/security', [
    'module' => 'security',
    'methods' => ['GET'],
    'permission' => 'security.view',
    'handler' => static function (): void {
        require base_path('modules/security/pages/events.php');
    },
]);

ModuleManager::registerRoute('/security/workday', [
    'module' => 'security',
    'methods' => ['GET'],
    'permission' => 'security.view',
    'handler' => static function (): void {
        require base_path('modules/security/pages/workday.php');
    },
]);

ModuleManager::registerRoute('/security/workday/day', [
    'module' => 'security',
    'methods' => ['GET'],
    'permission' => 'security.view',
    'handler' => static function (): void {
        require base_path('modules/security/pages/workday_day.php');
    },
]);

ModuleManager::registerRoute('/security/settings', [
    'module' => 'security',
    'methods' => ['GET', 'POST'],
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require base_path('modules/security/pages/settings.php');
    },
]);

ModuleManager::registerRoute('/security/patterns', [
    'module' => 'security',
    'methods' => ['GET', 'POST'],
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require base_path('modules/security/pages/patterns.php');
    },
]);

ModuleManager::registerRoute('/security/data', [
    'module' => 'security',
    'methods' => ['GET'],
    'permission' => 'security.view',
    'handler' => static function (): void {
        require base_path('modules/security/pages/data.php');
    },
]);

ModuleManager::registerRoute('/security/profile', [
    'module' => 'security',
    'methods' => ['POST'],
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require base_path('modules/security/pages/profile.php');
    },
]);

SecurityJournal::reconcile();
Health::register('security.audit_file', 'security', [SecurityJournal::class, 'health'], 'security.health.audit_file');

EventBus::on('security.event', [SecurityListeners::class, 'onSecurityEvent']);
EventBus::on('core.auth.after_login', [SecurityListeners::class, 'onLogin']);
EventBus::on('core.auth.before_logout', [SecurityListeners::class, 'onLogout']);
EventBus::on('core.auth.login_failed', [SecurityListeners::class, 'onLoginFailed']);
EventBus::on('core.auth.epoch_bumped', [SecurityListeners::class, 'onEpochBumped']);
EventBus::on('core.agent.auth_failed', [SecurityListeners::class, 'onAgentAuthFailed']);
EventBus::on('core.config.changed', [SecurityListeners::class, 'onConfigChanged']);
EventBus::on('core.module.toggled', [SecurityListeners::class, 'onModuleToggled']);
EventBus::on('core.module.validate', [SecurityListeners::class, 'onModuleValidate']);
EventBus::on('llm.oauth.client_registered', [SecurityListeners::class, 'onOauthRegistered']);
EventBus::on('llm.oauth.dcr_denied', [SecurityListeners::class, 'onDcrDenied']);
EventBus::on('llm.oauth.client_denied', [SecurityListeners::class, 'onClientDenied']);
EventBus::on('llm.oauth.refresh_reused', [SecurityListeners::class, 'onRefreshReused']);
EventBus::on('llm.oauth.tool_denied', [SecurityListeners::class, 'onToolDenied']);
EventBus::on('llm.request.guard', [SecurityListeners::class, 'onLlmGuard']);
EventBus::on('advisor.collect', [SecurityAdvisor::class, 'collect']);
EventBus::on('advisor.deep_steps', [SecurityAdvisor::class, 'deepSteps']);
EventBus::on('advisor.hub', [SecurityHub::class, 'onHub']);
EventBus::on('agent.tool.executed', [AgentJournal::class, 'onToolExecuted']);
EventBus::on('bi.datasets', [ActivityBiContrib::class, 'onDatasets']);
EventBus::on('bi.recipes', [ActivityBiContrib::class, 'onRecipes']);

ActivityCollector::register();

Cron::register('security.purge', [
    'module' => 'security',
    'label' => 'security.cron.purge',
    'daily_at' => '03:50',
    'handler' => static function (): array {
        $n = SecurityEventsRepository::purge();
        $n += JournalStore::purgeStream('agent', AgentJournal::retentionDays());

        return ['ok' => true, 'processed' => $n];
    },
]);

Cron::register('security.activity_rollup', [
    'module' => 'security',
    'label' => 'activity.cron.rollup',
    'every' => 30,
    'handler' => [ActivityRollup::class, 'cronRollup'],
]);

Cron::register('security.activity_prune', [
    'module' => 'security',
    'label' => 'activity.cron.prune',
    'daily_at' => '03:40',
    'handler' => [ActivityRollup::class, 'cronPrune'],
]);

SecurityCli::register();
