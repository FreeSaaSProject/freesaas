<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/ProjectsRepository.php';
require_once __DIR__ . '/lib/ProjectMembersRepository.php';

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
