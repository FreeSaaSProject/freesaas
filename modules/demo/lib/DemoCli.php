<?php
declare(strict_types=1);

/** Demo stand CLI (requires app.demo_readonly=1). */
final class DemoCli
{
    public static function register(): void
    {
        Cli::register('demo', [
            'module' => 'demo',
            'help' => [
                'demo provision [--login=demo] [--password=demodemo] [--name=…] [--format=json]',
                'demo seed [--locale=ru|en] [--profile=spa|clinic] [--reset] [--clients=N] [--only=…] [--force] [--format=json]',
                'demo claim [--existing] [--format=json]',
                'demo status [--format=json]',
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
        if (!in_array($sub, ['seed', 'provision', 'claim', 'status'], true)) {
            Cli::usage(
                "Usage:\n  demo provision [--login=demo] [--password=demodemo] [--name=Demo] [--format=json]\n"
                . "  demo seed [--locale=ru|en] [--profile=spa|clinic] [--reset] [--clients=N] [--only=stages] [--force] [--anchor=\"Y-m-d H:i\"] [--format=json]\n"
                . "  demo claim [--existing] [--format=json]\n"
                . '  demo status [--format=json]'
            );
        }
        if (!class_exists('DemoMode', false) || !DemoMode::readonly()) {
            Cli::fail(
                'demo ' . $sub . ' refused: set app.demo_readonly=1 in cfg/config.ini first (see modules/demo/docs/agent.md)',
                Cli::EXIT_FAIL
            );
        }
        try {
            if ($sub === 'claim') {
                Cli::emitOps(DemoStand::claim(
                    I18n::normalize((string)Config::get('app', 'locale', 'ru')) ?? 'ru',
                    !empty($opts['existing'])
                ));
            }
            if ($sub === 'status') {
                $schedule = DemoSchedule::load();
                Cli::emitOps([
                    'ok' => true,
                    'stand_id' => DemoStand::configuredId(),
                    'profile' => DemoSeed::resolveProfile([]),
                    'http_lock' => DemoMode::httpLock(),
                    'marker' => DemoStand::get(),
                    'module_version' => DemoStand::moduleVersion(),
                    'domain_counts' => DemoStand::domainCounts(),
                    'preflight' => DemoSeed::preflight(),
                    'schedule' => $schedule,
                    'cron_token_configured' => AgentAuth::isCronTokenConfigured(),
                ]);
            }
            if ($sub === 'seed') {
                $only = [];
                if (isset($opts['only']) && is_string($opts['only']) && $opts['only'] !== '') {
                    $only = array_values(array_filter(array_map('trim', explode(',', (string)$opts['only']))));
                }
                $seedOpts = [
                    'locale' => isset($opts['locale']) ? (string)$opts['locale'] : I18n::locale(),
                    'profile' => (string)($opts['profile'] ?? Config::get('demo', 'profile', 'spa')),
                    'reset' => !empty($opts['reset']),
                    'force' => !empty($opts['force']),
                    'days' => (int)($opts['days'] ?? 0),
                    'audio_days' => (int)($opts['audio-days'] ?? $opts['audio_days'] ?? 0),
                    'anchor' => isset($opts['anchor']) && is_string($opts['anchor']) ? (string)$opts['anchor'] : '',
                ];
                if ($only !== []) {
                    $seedOpts['only'] = $only;
                }
                if (isset($opts['clients']) && (int)$opts['clients'] > 0) {
                    $seedOpts['clients'] = (int)$opts['clients'];
                }
                Cli::emitOps(DemoSeed::run($seedOpts));
            }
            Cli::emitOps(DemoProvision::run([
                'login' => (string)($opts['login'] ?? 'demo'),
                'password' => (string)($opts['password'] ?? 'demodemo'),
                'name' => isset($opts['name']) ? (string)$opts['name'] : '',
            ]));
        } catch (Throwable $e) {
            Cli::fail($e->getMessage(), Cli::EXIT_FAIL);
        }
    }
}
