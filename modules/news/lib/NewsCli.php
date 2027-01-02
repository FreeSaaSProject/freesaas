<?php
declare(strict_types=1);

/** News CLI: my-tasks habit reminders. */
final class NewsCli
{
    public static function register(): void
    {
        Cli::register('news', [
            'module' => 'news',
            'help' => [
                'news habits-reminders [--simulate] [--format=json]',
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
        if ($sub !== 'habits-reminders') {
            Cli::usage('Usage: news habits-reminders [--simulate] [--format=json]');
        }
        $simulate = !empty($opts['simulate']);
        $r = MyTasksHabits::cronSendDueReminders($simulate);
        Cli::emitOps([
            'ok' => true,
            'job' => 'habits-reminders',
            'ymd' => $r['ymd'],
            'checked' => $r['checked'],
            'sent' => $r['sent'],
            'simulate' => $simulate,
            'log' => $r['log'],
        ]);
    }
}
