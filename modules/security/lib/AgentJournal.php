<?php
declare(strict_types=1);

/**
 * Agent / MCP / assistant tool calls, stored in the unified journal stream `agent`.
 */
final class AgentJournal
{
    public static function retentionDays(): int
    {
        $d = (int)Config::get('security', 'agentlog_retention_days', '90');

        return ($d >= 7 && $d <= 365) ? $d : 90;
    }

    /** EventBus listener for `agent.tool.executed`. */
    public static function onToolExecuted($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        try {
            $channel = (string)($payload['channel'] ?? '');
            $clientId = (string)($payload['client_id'] ?? '');
            $label = $channel === 'mcp' ? self::mcpClientLabel($clientId) : ($channel !== '' ? $channel : 'assistant');
            $error = trim((string)($payload['error'] ?? ''));
            $meta = [
                'channel' => $channel,
                'client_id' => $clientId,
                'scope' => (string)($payload['scope'] ?? ''),
                'arg_keys' => is_array($payload['arg_keys'] ?? null) ? array_values($payload['arg_keys']) : [],
            ];
            if ($error !== '') {
                $meta['error'] = self::cut($error, 500);
            }
            $metaJson = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $ok = !empty($payload['ok']);
            $side = strtolower((string)($payload['side_effect'] ?? 'read')) === 'write' ? 'write' : 'read';
            JournalStore::insert([
                'stream' => 'agent',
                'actor' => 'agent',
                'user_id' => max(0, (int)($payload['user_id'] ?? 0)),
                'type' => 'agent.tool',
                'severity' => $ok ? 'info' : 'warn',
                'ok' => $ok ? 1 : 0,
            ], [
                'agent_label' => self::cut($label, 190),
                'op_id' => self::cut((string)($payload['op_id'] ?? ''), 190),
                'method' => self::cut(strtoupper((string)($payload['method'] ?? '')), 10),
                'path' => self::cut((string)($payload['path'] ?? ''), 255),
                'side_effect' => $side,
                'error_code' => $error === '' ? '' : self::errorCode($error),
                'meta_json' => is_string($metaJson) ? $metaJson : null,
                'duration_ms' => max(0, (int)($payload['duration_ms'] ?? 0)),
                'subject' => self::cut((string)($payload['op_id'] ?? ''), 190),
            ]);
        } catch (Throwable $e) {
            // Journaling must not break the tool call.
        }

        return $payload;
    }

    private static function mcpClientLabel(string $clientId): string
    {
        if ($clientId === '') {
            return 'mcp';
        }
        try {
            if (class_exists('OAuthClientsRepository', false)) {
                $c = OAuthClientsRepository::findByClientId($clientId);
                $name = is_array($c) ? trim((string)($c['name'] ?? $c['client_name'] ?? '')) : '';
                if ($name !== '') {
                    return 'mcp:' . $name;
                }
            }
        } catch (Throwable $e) {
            // fall through
        }

        return 'mcp:' . $clientId;
    }

    private static function errorCode(string $error): string
    {
        if (preg_match('/^(Missing permission|Missing capability|Tool not permitted or unknown|Route not registered|Missing path argument)/i', $error, $m)) {
            return strtolower(str_replace(' ', '_', $m[1]));
        }

        return 'error';
    }

    private static function cut(string $s, int $max): string
    {
        return function_exists('mb_substr') ? mb_substr($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
    }
}
