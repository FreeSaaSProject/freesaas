<?php
declare(strict_types=1);

/** CLI twin of /agent/import/mode*. */
final class ImportCli
{
    public static function register(): void
    {
        Cli::register('import', [
            'module' => 'import',
            'help' => [
                'import mode get|enter|rotate-key [--format=json]',
                'import mode exit --confirm=purge [--format=json]',
                'import mode settings [--keep-staff-names=0|1] [--purge-extra=table:column,…] [--format=json]',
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
        $usage = "Usage:\n  import mode get|enter|rotate-key [--format=json]\n"
            . "  import mode exit --confirm=purge [--format=json]   (purge pseudonymized data, return to identified mode)\n"
            . '  import mode settings [--keep-staff-names=0|1] [--purge-extra=table:column,…] [--format=json]';
        $action = $args[2] ?? 'get';
        if ($sub !== 'mode' || !in_array($action, ['get', 'status', 'enter', 'exit', 'rotate-key', 'settings'], true)) {
            Cli::usage($usage);
        }
        if ($action === 'enter') {
            Cli::emitOps(ImportAgentOps::modeEnter());
        }
        if ($action === 'exit') {
            $in = ['confirm' => isset($opts['confirm']) ? (string)$opts['confirm'] : ''];
            Cli::emitOps(AgentOps::runCliHandler([ImportAgentOps::class, 'modeExit'], $in));
        }
        if ($action === 'rotate-key') {
            Cli::emitOps(ImportAgentOps::modeRotateKey());
        }
        if ($action === 'settings') {
            $in = [];
            if (isset($opts['keep-staff-names'])) {
                $in['keep_staff_names'] = (string)$opts['keep-staff-names'];
            }
            if (isset($opts['purge-extra'])) {
                $in['purge_extra_tables'] = (string)$opts['purge-extra'];
            }
            Cli::emitOps(AgentOps::runCliHandler([ImportAgentOps::class, 'modeSettings'], $in));
        }
        Cli::emitOps(ImportAgentOps::modeStatus());
    }
}
