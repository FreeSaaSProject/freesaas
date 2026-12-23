<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/ProjectsRepository.php';
require_once __DIR__ . '/lib/ProjectMembersRepository.php';
require_once __DIR__ . '/lib/ProjectLinksRepository.php';
require_once __DIR__ . '/lib/ProjectLinksRegistry.php';
require_once __DIR__ . '/lib/ProjectTickets.php';

Assets::register('projects', [
    'css' => ['projects.css'],
]);

ModuleManager::registerMenuGroup('projects.menu.group', 350, '/projects', '📁');

ModuleManager::registerRoute('/projects', [
    'module' => 'projects',
    'methods' => ['GET'],
    'permission' => 'projects.view',
    'handler' => static function (): void {
        require base_path('modules/projects/pages/list.php');
    },
]);

ModuleManager::registerRoute('/projects/new', [
    'module' => 'projects',
    'methods' => ['GET', 'POST'],
    'permission' => 'projects.create',
    'handler' => static function (): void {
        require base_path('modules/projects/pages/edit.php');
    },
]);

ModuleManager::registerRoute('/projects/{id}', [
    'module' => 'projects',
    'methods' => ['GET'],
    'permission' => 'projects.view',
    'handler' => static function (): void {
        require base_path('modules/projects/pages/view.php');
    },
]);

ModuleManager::registerRoute('/projects/{id}/edit', [
    'module' => 'projects',
    'methods' => ['GET', 'POST'],
    'permission' => 'projects.edit',
    'handler' => static function (): void {
        require base_path('modules/projects/pages/edit.php');
    },
]);

ModuleManager::registerRoute('/projects/{id}/members', [
    'module' => 'projects',
    'methods' => ['GET', 'POST'],
    'permission' => 'projects.view',
    'handler' => static function (): void {
        require base_path('modules/projects/pages/members.php');
    },
]);

ModuleManager::registerRoute('/projects/{id}/links', [
    'module' => 'projects',
    'methods' => ['POST'],
    'permission' => 'projects.edit',
    'handler' => static function (): void {
        require base_path('modules/projects/pages/links.php');
    },
]);

ModuleManager::registerRoute('/projects/entity-links', [
    'module' => 'projects',
    'methods' => ['POST'],
    'permission' => 'projects.edit',
    'handler' => static function (): void {
        require base_path('modules/projects/pages/entity_links.php');
    },
]);

// Active-project selector widget in client, CRM company, CRM deal, and calendar event cards (via EventBus).
EventBus::on('clients.view.profile', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $clientId = (int)($payload['id'] ?? $payload['client']['id'] ?? $payload['client']['ID'] ?? $payload['client_id'] ?? 0);
    $html = ProjectLinksRegistry::renderEntityProjectsHtml('client', $clientId, Auth::userId(), '/clients/' . $clientId, 'card');
    if ($html !== '') {
        $payload['html'] = (string)($payload['html'] ?? '') . $html;
    }
    return $payload;
});

EventBus::on('polls.edit.sections', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $pollId = (int)($payload['id'] ?? $payload['poll']['id'] ?? $payload['poll']['ID'] ?? 0);
    $html = ProjectLinksRegistry::renderEntityProjectsHtml('poll', $pollId, Auth::userId(), '/polls/' . $pollId . '/edit', 'card');
    if ($html !== '') {
        $payload['html'] = (string)($payload['html'] ?? '') . $html;
    }
    return $payload;
});

EventBus::on('poll_invites.edit.sections', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $inviteId = (int)($payload['id'] ?? $payload['invite']['id'] ?? $payload['invite']['ID'] ?? 0);
    $html = ProjectLinksRegistry::renderEntityProjectsHtml('poll_invite', $inviteId, Auth::userId(), '/poll-invites/' . $inviteId, 'card');
    if ($html !== '') {
        $payload['html'] = (string)($payload['html'] ?? '') . $html;
    }
    return $payload;
});

EventBus::on('crm.company.sections', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $companyId = (int)($payload['company_id'] ?? $payload['company']['id'] ?? 0);
    $html = ProjectLinksRegistry::renderEntityProjectsHtml('crm_company', $companyId, Auth::userId(), '/crm/companies/' . $companyId, 'crm-panel');
    if ($html !== '') {
        $payload['html'] = (string)($payload['html'] ?? '') . $html;
    }
    return $payload;
});

EventBus::on('crm.deal.sections', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $dealId = (int)($payload['deal_id'] ?? $payload['deal']['id'] ?? 0);
    $html = ProjectLinksRegistry::renderEntityProjectsHtml('crm_deal', $dealId, Auth::userId(), '/crm/deals/' . $dealId, 'crm-panel');
    if ($html !== '') {
        $payload['html'] = (string)($payload['html'] ?? '') . $html;
    }
    return $payload;
});

EventBus::on('calendar.event.sections', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $eventId = (int)($payload['event']['ID'] ?? $payload['event_id'] ?? 0);
    $html = ProjectLinksRegistry::renderEntityProjectsHtml('calendar_event', $eventId, Auth::userId(), '/calendar/events/' . $eventId . '/edit', 'card');
    if ($html !== '') {
        $payload['html'] = (string)($payload['html'] ?? '') . $html;
    }
    return $payload;
});

// Core tickets (base_news TYPE=2) as a project link type.
EventBus::on('projects.link_types.collect', static function ($payload) {
    if (!is_array($payload) || !ProjectTickets::available()) {
        return $payload;
    }
    $payload['types'][] = [
        'type' => ProjectTickets::TYPE,
        'label' => t('projects.links.type.ticket'),
        'module' => 'core',
        'permission' => 'core.news',
        'resolve' => static fn (array $ids): array => ProjectTickets::resolve($ids),
        'search' => static fn (string $q, int $limit): array => ProjectTickets::search($q, $limit),
        'validate' => static fn (int $id): ?string => ProjectTickets::validate($id),
    ];
    return $payload;
});

// Staff activity: the projects module reports its own card actions.
$projectsActivity = static function (string $op) {
    return static function ($p) use ($op) {
        if (!is_array($p)) {
            return $p;
        }
        $id = (int)($p['project_id'] ?? $p['id'] ?? 0);
        if ($id > 0) {
            EventBus::emit('activity.record', [
                'module' => 'projects',
                'entity' => 'project',
                'op' => $op,
                'entity_id' => $id,
            ]);
        }
        return $p;
    };
};
EventBus::on('projects.created', $projectsActivity('create'));
EventBus::on('projects.updated', $projectsActivity('update'));
EventBus::on('projects.status_changed', $projectsActivity('status_change'));

EventBus::on('core.entity_link', static function ($p) {
    if (!is_array($p) || !empty($p['path'])) {
        return $p;
    }
    $id = (int)($p['entity_id'] ?? 0);
    if ($id > 0 && ($p['module'] ?? '') === 'projects' && ($p['entity'] ?? '') === 'project') {
        $p['path'] = '/projects/' . $id;
    }
    return $p;
});
