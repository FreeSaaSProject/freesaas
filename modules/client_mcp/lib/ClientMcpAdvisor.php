<?php
declare(strict_types=1);

/** Advisor provider: public client MCP reports whether any storefront host actually serves it. */
final class ClientMcpAdvisor
{
    /**
     * @param mixed $payload
     * @return mixed
     */
    public static function collect($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        try {
            if (ClientMcpHostsRepository::tableReady()) {
                if (ClientMcpHostsRepository::countEnabled() === 0) {
                    $items[] = [
                        'id' => 'client_mcp.no_host',
                        'owner' => 'client_mcp',
                        'severity' => 'info',
                        'title' => t('client_mcp.advisor.no_host.title'),
                        'detail' => t('client_mcp.advisor.no_host.detail'),
                        'why' => t('client_mcp.advisor.no_host.why'),
                        'risk' => t('client_mcp.advisor.no_host.risk'),
                        'href' => '/client-mcp/settings',
                    ];
                } else {
                    $items[] = [
                        'id' => 'client_mcp.hosts_ok',
                        'owner' => 'client_mcp',
                        'severity' => 'ok',
                        'title' => t('client_mcp.advisor.hosts_ok.title', ['n' => (string)ClientMcpHostsRepository::countEnabled()]),
                        'href' => '/client-mcp/settings',
                    ];
                }
            }
        } catch (Throwable $e) {
            error_log('[client_mcp advisor] ' . $e->getMessage());
        }
        $payload['items'] = $items;
        return $payload;
    }
}
