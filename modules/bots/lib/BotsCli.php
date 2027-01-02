<?php
declare(strict_types=1);

/** CLI twin of /agent/bots/* plus CLI-only auth-log. */
final class BotsCli
{
    public static function register(): void
    {
        Cli::register('bots', [
            'module' => 'bots',
            'help' => [
                'bots list [--format=json]',
                'bots add --code=<code> --platform=telegram|max [--audience=staff|client] [--title=…] [--purposes=a,b] [--token=…] [--format=json]',
                'bots delete --code=<code> --platform=telegram|max [--format=json]',
                'bots subscribe --code=staff|client|<registry code> --platform=telegram|max [--url=https://…] [--format=json]',
                'bots link-code <login|client:<id>> [--ttl=600] [--format=json]',
                'bots unlink <login|client:<id>> [--platform=telegram|max] [--format=json]',
                'bots auth-log [--limit=50] [--format=json]',
            ],
            'handler' => [self::class, 'run'],
        ]);
    }

    /**
     * @param list<string> $args
     * @param array<string, string|bool> $opts
     */
    public static function run(string $sub, array $args, array $opts): void
    {
        $usage = 'Usage: bots list|add|delete|unlink|link-code|auth-log|subscribe …';
        if ($sub === 'list') {
            Cli::emitOps(BotsAgentOps::registryGet());
        }
        if ($sub === 'auth-log') {
            $limit = isset($opts['limit']) ? (int)$opts['limit'] : 50;
            $rows = BotAuthLogRepository::recent($limit);
            if (!Cli::isJson()) {
                if ($rows === []) {
                    echo "(empty — migrate bots if needed, then retry a link attempt)\n";
                    exit(Cli::EXIT_OK);
                }
                foreach ($rows as $row) {
                    $ts = (int)($row['created_at'] ?? 0);
                    echo sprintf(
                        "%s %s/%s %s phone=%s chat=%s %s\n",
                        $ts > 0 ? date('Y-m-d H:i:s', $ts) : '—',
                        (string)($row['audience'] ?? ''),
                        (string)($row['platform'] ?? ''),
                        (string)($row['outcome'] ?? ''),
                        (string)(($row['phone'] ?? '') !== '' ? $row['phone'] : '—'),
                        (string)(($row['chat_id'] ?? '') !== '' ? $row['chat_id'] : '—'),
                        (string)($row['detail'] ?? '')
                    );
                }
                exit(Cli::EXIT_OK);
            }
            Cli::emitOps([
                'ok' => true,
                'items' => $rows,
                'cap' => BotAuthLogRepository::MAX_ROWS,
                'ttl_seconds' => BotAuthLogRepository::TTL_SECONDS,
            ]);
        }
        if ($sub === 'add' || $sub === 'delete') {
            $in = [
                'action' => $sub === 'delete' ? 'delete' : 'save',
                'code' => isset($opts['code']) ? (string)$opts['code'] : '',
                'platform' => isset($opts['platform']) ? (string)$opts['platform'] : '',
            ];
            foreach (['audience', 'title', 'purposes', 'token', 'webhook_secret'] as $k) {
                if (isset($opts[$k])) {
                    $in[$k] = (string)$opts[$k];
                }
            }
            Cli::emitOps(AgentOps::runCliHandler([BotsAgentOps::class, 'registrySave'], $in));
        }
        if ($sub === 'subscribe') {
            $in = [];
            foreach (['code', 'audience', 'platform', 'url'] as $k) {
                if (isset($opts[$k])) {
                    $in[$k] = (string)$opts[$k];
                }
            }
            Cli::emitOps(AgentOps::runCliHandler([BotsAgentOps::class, 'webhookSubscribe'], $in));
        }
        $target = trim((string)($args[2] ?? ''));
        if ($sub === 'unlink' || $sub === 'link-code') {
            if ($target === '') {
                Cli::usage('Usage: bots ' . $sub . ' <login|client:<id>> …');
            }
            $in = ['target' => $target];
            if (isset($opts['platform'])) {
                $in['platform'] = (string)$opts['platform'];
            }
            if (isset($opts['ttl'])) {
                $in['ttl'] = (string)$opts['ttl'];
            }
            $method = $sub === 'unlink' ? 'unlink' : 'linkCode';
            Cli::emitOps(AgentOps::runCliHandler([BotsAgentOps::class, $method], $in));
        }
        Cli::usage($usage);
    }
}
