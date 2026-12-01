<?php
declare(strict_types=1);

/**
 * Connection pack: a self-contained starter for an external runtime (Hermes Agent, OpenClaw, any MCP
 * client). It holds endpoints, an MCP server block with a token PLACEHOLDER, a bootstrap note and a
 * recovery prompt. Tokens are never included: the manager pastes the one-time token issued in the card.
 */
final class AiEmpConnectionPack
{
    public const FORMAT = 'freesaas.ai_employee.connection_pack.v1';
    public const TOKEN_PLACEHOLDER = '<FSAE_TOKEN>';

    /** @param array<string,mixed> $emp @return array<string,mixed> */
    public static function build(array $emp): array
    {
        $base = (string)OAuthServer::publicBaseUrl();
        $mcpUrl = $base !== '' ? $base . '/llm/mcp' : '/llm/mcp';
        $toolsUrl = $base !== '' ? $base . '/llm/api/tools/call' : '/llm/api/tools/call';
        $name = trim((string)($emp['user_name'] ?? '')) !== '' ? (string)$emp['user_name'] : 'employee-' . (string)$emp['UID'];
        $serverKey = 'freesaas-' . preg_replace('/[^a-z0-9]+/', '-', strtolower((string)$emp['UID']));
        $vars = [
            'name' => $name,
            'uid' => (string)$emp['UID'],
            'mcp_url' => $mcpUrl,
            'tools_url' => $toolsUrl,
            'token' => self::TOKEN_PLACEHOLDER,
        ];

        return [
            'format' => self::FORMAT,
            'generated_at' => AiEmpSupport::now(),
            'employee' => ['uid' => (string)$emp['UID'], 'name' => $name],
            'base_url_configured' => $base !== '',
            'endpoints' => [
                'mcp' => $mcpUrl,
                'tools_call' => $toolsUrl,
                'brief' => ($base !== '' ? $base : '') . '/ai-employees/api/context',
            ],
            // Neutral MCP block: runtimes adapt it to their own config file (Hermes `mcp_servers`, OpenClaw, etc.).
            'mcp_servers' => [
                $serverKey => [
                    'url' => $mcpUrl,
                    'headers' => ['Authorization' => 'Bearer ' . self::TOKEN_PLACEHOLDER],
                ],
            ],
            'bootstrap_md' => t('ai_employees.pack.bootstrap', $vars),
            'recovery_prompt' => t('ai_employees.pack.recovery_prompt', $vars),
            'token_note' => t('ai_employees.pack.token_note'),
            'excluded' => ['runtime_tokens', 'secrets'],
        ];
    }
}
