<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/oauth/authorize' => ["methods" => ['GET', 'POST'], "why" => 'OAuth authorize'],
    '/oauth/token' => ["methods" => ['POST', 'OPTIONS'], "why" => 'OAuth token'],
    '/oauth/register' => ["methods" => ['POST', 'OPTIONS'], "why" => 'OAuth dynamic client'],
    '/oauth/revoke' => ["methods" => ['POST', 'OPTIONS'], "why" => 'OAuth revoke'],
    '/llm/mcp' => ["methods" => ['GET', 'POST', 'DELETE', 'OPTIONS'], "why" => 'MCP endpoint'],
    '/llm/openapi.json' => ["methods" => ['GET', 'OPTIONS'], "why" => 'OpenAPI for MCP tools'],
    '/llm/api/tools' => ["methods" => ['GET', 'OPTIONS'], "why" => 'tools list'],
    '/llm/api/tools/call' => ["methods" => ['POST', 'OPTIONS'], "why" => 'tools call'],
    '/.well-known/oauth-authorization-server' => ["methods" => ['GET', 'OPTIONS'], "why" => 'OAuth metadata'],
    '/.well-known/openid-configuration' => ["methods" => ['GET', 'OPTIONS'], "why" => 'OIDC metadata'],
    '/.well-known/oauth-protected-resource' => ["methods" => ['GET', 'OPTIONS'], "why" => 'OAuth resource metadata'],
    '/.well-known/freesaas-client.json' => ["methods" => ['GET', 'OPTIONS'], "why" => 'card of this installation for another FreeSaaS'],
    '/.well-known/oauth-protected-resource/llm/mcp' => ["methods" => ['GET', 'OPTIONS'], "why" => 'MCP resource metadata'],
    '/agent/llm/status' => ["methods" => ['GET'], "why" => 'agent_token llm status'],
    '/agent/llm/tokens' => ["methods" => ['GET', 'POST'], "why" => 'agent_token llm tokens'],
    '/agent/llm/tokens/delete' => ["methods" => ['POST'], "why" => 'agent_token llm token delete'],
    '/agent/llm/ping' => ["methods" => ['POST'], "why" => 'agent_token llm ping'],
    '/agent/llm/usage' => ["methods" => ['GET'], "why" => 'agent_token llm spending, read only'],
];
