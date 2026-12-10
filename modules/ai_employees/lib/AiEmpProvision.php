<?php
declare(strict_types=1);

/**
 * Push-based auto-provisioning of a digital employee onto an edge host running `agent_host`.
 *
 * Uses the existing `/edge-hosts` TLS+HMAC gateway (`POST /v1/agent/employees/provision`) so the
 * worker stays passive (no polling, no master FreeSaaS token on the edge machine).
 */
final class AiEmpProvision
{
    private const TIMEOUT = 15;

    /** @return list<array<string,mixed>> */
    public static function availableHosts(): array
    {
        if (!class_exists('EdgeHosts') || !EdgeHosts::available()) {
            return [];
        }
        $out = [];
        foreach (EdgeHosts::forService(AiEmpWake::SERVICE) as $h) {
            if (!empty($h['ENABLED'])) {
                $out[] = $h;
            }
        }
        return $out;
    }

    /**
     * Provision or update `employeeId` on edge host `hostId` (0 = first enabled `agent` host).
     *
     * @param array<string,mixed> $opts  rotate_token (bool), token_days (int), mcp_server (string)
     * @return array<string,mixed>
     */
    public static function provision(int $employeeId, int $hostId, int $actorUserId, array $opts = []): array
    {
        $emp = AiEmpEmployees::find($employeeId);
        if ($emp === null) {
            throw new InvalidArgumentException('employee_not_found');
        }
        $hosts = self::availableHosts();
        if ($hosts === []) {
            throw new RuntimeException('edge_host_unavailable');
        }
        $host = null;
        if ($hostId > 0) {
            foreach ($hosts as $h) {
                if ((int)$h['ID'] === $hostId) {
                    $host = $h;
                    break;
                }
            }
            if ($host === null) {
                throw new InvalidArgumentException('edge_host_not_found');
            }
        } else {
            $host = $hosts[0];
        }

        $path = EdgeHosts::path($host, AiEmpWake::SERVICE, '/employees/provision');
        if ($path === null) {
            throw new RuntimeException('edge_host_path_unavailable');
        }

        $hostName = (string)($host['NAME'] ?? ('host-' . (int)$host['ID']));
        $label = 'edge:' . $hostName;
        $rotate = !empty($opts['rotate_token']);
        $days = max(1, min(3650, (int)($opts['token_days'] ?? 365)));

        // Issue a fresh runtime token when rotating or when the employee has no active token yet.
        $plainToken = '';
        $issuedTokenId = 0;
        if ($rotate || !AiEmpTokens::hasActive($employeeId)) {
            if ($rotate) {
                foreach (AiEmpTokens::listFor($employeeId) as $tok) {
                    if (empty($tok['REVOKED_AT']) && (string)($tok['LABEL'] ?? '') === $label) {
                        AiEmpTokens::revoke($employeeId, (int)$tok['ID'], $actorUserId);
                    }
                }
            }
            $issued = AiEmpTokens::issue(
                $employeeId,
                (int)$emp['USER_ID'],
                $label,
                $days,
                'ops.read ops.write',
                $actorUserId
            );
            $plainToken = (string)($issued['token'] ?? '');
            $issuedTokenId = (int)($issued['id'] ?? 0);
        }

        $mcpUrl = self::resolveMcpUrl();
        $inference = AiEmpSupport::decode((string)($emp['INFERENCE_JSON'] ?? ''));
        $payload = [
            'v' => 1,
            'uid' => (string)$emp['UID'],
            'name' => (string)($emp['DISPLAY_NAME'] ?? $emp['NAME'] ?? ''),
            'mcp_url' => $mcpUrl,
            'llm_env' => AiEmpConfig::runtimeLlmEnv(),
        ];
        if ($plainToken !== '') {
            $payload['runtime_token'] = $plainToken;
        }
        if (!empty($opts['mcp_server'])) {
            $payload['mcp_server'] = (string)$opts['mcp_server'];
        }
        if ($inference !== []) {
            $payload['inference'] = $inference;
        }

        $res = EdgeHostClient::call($host, 'POST', $path, $payload, self::TIMEOUT);
        if (!$res['ok']) {
            $err = 'edge_http_' . (int)$res['http'] . ':' . AiEmpSupport::str((string)($res['error'] ?? ''), 120);
            throw new RuntimeException($err);
        }
        $data = is_array($res['data'] ?? null) ? $res['data'] : [];
        if (empty($data['ok'])) {
            throw new RuntimeException('edge_provision_failed:' . AiEmpSupport::str((string)($data['error'] ?? 'unknown'), 120));
        }

        AiEmpJournal::add(
            $employeeId,
            'state_note',
            'Provisioned on edge host ' . $hostName,
            'uid=' . (string)$emp['UID']
                . ', created=' . (!empty($data['created']) ? '1' : '0')
                . ', token_issued=' . ($issuedTokenId > 0 ? '1' : '0'),
            '',
            0,
            $actorUserId
        );

        return [
            'ok' => true,
            'employee_id' => $employeeId,
            'uid' => (string)$emp['UID'],
            'host_id' => (int)$host['ID'],
            'host_name' => $hostName,
            'created' => !empty($data['created']),
            'hermes_home' => (string)($data['hermes_home'] ?? ''),
            'updated_env_keys' => is_array($data['updated_env_keys'] ?? null) ? $data['updated_env_keys'] : [],
            'mcp_url_updated' => !empty($data['mcp_url_updated']),
            'token_issued' => $issuedTokenId > 0,
        ];
    }

    private static function resolveMcpUrl(): string
    {
        $base = trim((string)Config::get('app', 'url', ''));
        if ($base === '' && !empty($_SERVER['HTTP_HOST'])) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $base = $scheme . '://' . (string)$_SERVER['HTTP_HOST'];
        }
        $base = rtrim($base, '/');
        return $base !== '' ? ($base . '/llm/mcp') : '';
    }
}
