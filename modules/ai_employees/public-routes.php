<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/ai-employees/api/approvals' => ["methods" => ['GET', 'POST'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/context' => ["methods" => ['GET'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/goals' => ["methods" => ['GET'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/goals/{id}/progress' => ["methods" => ['POST'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/heartbeat' => ["methods" => ['POST'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/instructions' => ["methods" => ['GET'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/journal' => ["methods" => ['GET', 'POST'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/kb' => ["methods" => ['POST'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/kb/search' => ["methods" => ['GET'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/kb/{id}' => ["methods" => ['GET'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/knowledge/pack' => ["methods" => ['GET'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/knowledge/search' => ["methods" => ['GET'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/memory' => ["methods" => ['POST'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/memory/by-entity' => ["methods" => ['GET'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/memory/changes' => ["methods" => ['GET'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/memory/merge' => ["methods" => ['POST'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/memory/search' => ["methods" => ['GET'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/memory/top' => ["methods" => ['GET'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/memory/{id}' => ["methods" => ['GET'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/memory/{id}/archive' => ["methods" => ['POST'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/memory/{id}/update' => ["methods" => ['POST'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/persona' => ["methods" => ['GET', 'POST'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/skills' => ["methods" => ['POST'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/skills/import' => ["methods" => ['POST'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/skills/search' => ["methods" => ['GET'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/skills/{id}' => ["methods" => ['GET'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/skills/{id}/export' => ["methods" => ['GET'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/skills/{id}/update' => ["methods" => ['POST'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/tasks' => ["methods" => ['GET'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/tasks/claim' => ["methods" => ['POST'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/tasks/{id}/ask' => ["methods" => ['POST'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/tasks/{id}/checkpoint' => ["methods" => ['POST'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/tasks/{id}/complete' => ["methods" => ['POST'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/tasks/{id}/release' => ["methods" => ['POST'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/tasks/{id}/renew' => ["methods" => ['POST'], "why" => 'public route of ai_employees'],
    '/ai-employees/api/tasks/{id}/usage' => ["methods" => ['POST'], "why" => 'public route of ai_employees'],
    '/agent/ai-employees/settings' => ["methods" => ['GET', 'POST'], "why" => 'agent_token ai_employees OpenRouter/QA budget settings'],
    '/agent/ai-employees/hierarchy' => ["methods" => ['GET', 'POST'], "why" => 'agent_token ai_employees ai-employees hierarchy'],
    '/agent/ai-employees/provision' => ["methods" => ['GET', 'POST'], "why" => 'agent_token ai_employees edge host provision'],
];
