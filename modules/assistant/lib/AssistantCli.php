<?php
declare(strict_types=1);

/** Assistant eval CLI. */
final class AssistantCli
{
    public static function register(): void
    {
        Cli::register('assistant', [
            'module' => 'assistant',
            'help' => [
                'assistant eval [--live=0|1] [--format=json]',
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
        if ($sub !== 'eval') {
            Cli::usage('Usage: assistant eval [--live=0|1] [--format=json]');
        }
        $live = true;
        if (isset($opts['live'])) {
            $v = $opts['live'];
            if ($v === false || $v === '0' || $v === 'false' || $v === 'no') {
                $live = false;
            }
        }
        $result = AssistantEval::run(['live' => $live]);
        if (!Cli::isJson()) {
            $sum = is_array($result['summary'] ?? null) ? $result['summary'] : [];
            echo 'pass=' . (int)($sum['pass'] ?? 0)
                . ' fail=' . (int)($sum['fail'] ?? 0)
                . ' skip=' . (int)($sum['skip'] ?? 0)
                . ' ms=' . (int)($sum['ms'] ?? 0)
                . "\n";
            foreach (($result['rows'] ?? []) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                echo sprintf(
                    "[%s] %s %s — %s (%dms)\n",
                    (string)($row['status'] ?? ''),
                    (string)($row['layer'] ?? ''),
                    (string)($row['id'] ?? ''),
                    (string)($row['detail'] ?? ''),
                    (int)($row['ms'] ?? 0)
                );
            }
            if (($result['error'] ?? '') !== '') {
                echo 'error: ' . (string)$result['error'] . "\n";
            }
        } else {
            Cli::emitOps([
                'ok' => !empty($result['ok']),
                'summary' => $result['summary'] ?? [],
                'rows' => $result['rows'] ?? [],
                'profile' => $result['profile'] ?? null,
                'error' => (string)($result['error'] ?? ''),
            ]);
        }
        exit(!empty($result['ok']) ? Cli::EXIT_OK : Cli::EXIT_FAIL);
    }
}
