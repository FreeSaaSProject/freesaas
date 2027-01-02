<?php
declare(strict_types=1);

/** CLI twin of /agent/sites/hosts*. */
final class SitesCli
{
    public static function register(): void
    {
        Cli::register('sites', [
            'module' => 'sites',
            'help' => [
                'sites hosts [--format=json]',
                'sites theme --theme=<id> (--host=<domain|id> | --all) [--format=json]',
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
        $usage = "Usage:\n  sites hosts [--format=json]\n"
            . '  sites theme --theme=<id> (--host=<domain|id> | --all) [--format=json]';
        if ($sub === 'hosts') {
            Cli::emitOps(SitesAgentOps::hosts());
        }
        if ($sub === 'theme') {
            $theme = isset($opts['theme']) && is_string($opts['theme']) ? trim($opts['theme']) : '';
            $host = isset($opts['host']) && is_string($opts['host']) ? trim($opts['host']) : '';
            $all = !empty($opts['all']);
            if ($theme === '' || ($host === '' && !$all)) {
                Cli::usage($usage);
            }
            Cli::emitOps(SitesAgentOps::setTheme([
                'theme' => $theme,
                'host' => $host,
                'all' => $all,
            ]));
        }
        Cli::usage($usage);
    }
}
