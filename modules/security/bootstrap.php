<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/SecurityEventsRepository.php';
require_once __DIR__ . '/lib/SecurityPosture.php';
require_once __DIR__ . '/lib/DataClass.php';
require_once __DIR__ . '/lib/DataPatterns.php';
require_once __DIR__ . '/lib/DataMap.php';
require_once __DIR__ . '/lib/AiEgress.php';
require_once __DIR__ . '/lib/SecurityListeners.php';
require_once __DIR__ . '/lib/SecurityProfiles.php';
require_once __DIR__ . '/lib/SecurityAudit.php';
require_once __DIR__ . '/lib/SecurityReport.php';
require_once __DIR__ . '/lib/SecurityAccess.php';
require_once __DIR__ . '/lib/SecurityAdvisor.php';

Assets::register('security', [
    'css' => ['security.css'],
]);

ModuleManager::registerRoute('/security', [
    'module' => 'security',
    'methods' => ['GET'],
    'permission' => 'security.view',
    'handler' => static function (): void {
        require base_path('modules/security/pages/events.php');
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

ModuleManager::registerRoute('/security/audit', [
    'module' => 'security',
    'methods' => ['GET'],
    'permission' => 'security.view',
    'handler' => static function (): void {
        require base_path('modules/security/pages/audit.php');
    },
]);

ModuleManager::registerRoute('/security/access', [
    'module' => 'security',
    'methods' => ['GET'],
    'permission' => 'security.view',
    'handler' => static function (): void {
        require base_path('modules/security/pages/access.php');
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

// Generic facts announced by the platform and modules (see module.json hooks).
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

Cron::register('security.purge', [
    'module' => 'security',
    'label' => 'security.cron.purge',
    'daily_at' => '03:50',
    'handler' => static function (): array {
        $n = SecurityEventsRepository::purge();

        return ['ok' => true, 'processed' => $n];
    },
]);
