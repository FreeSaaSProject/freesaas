<?php
declare(strict_types=1);

/**
 * Digital employees: portable export/import, connection pack, starter presets.
 * Writes run as the staff user given by --as=<login>.
 */
final class AiEmpCli
{
    public static function register(): void
    {
        Cli::register('ai-employees', [
            'module' => 'ai_employees',
            'help' => [
                'ai-employees export --employee=<id|uid> [--out=<file.json>]',
                'ai-employees pack --employee=<id|uid> [--out=<file.json>]',
                'ai-employees import --employee=<id|uid> --file=<bundle.json> --as=<login> [--format=json]',
                'ai-employees preset-list [--format=json]',
                'ai-employees preset-apply --employee=<id|uid> --preset=<id> --as=<login> [--format=json]',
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
        $usage = "Usage:\n  ai-employees export|pack --employee=<id|uid> [--out=<file.json>]\n"
            . "  ai-employees import --employee=<id|uid> --file=<bundle.json> --as=<login> [--format=json]\n"
            . "  ai-employees preset-list [--format=json]\n"
            . '  ai-employees preset-apply --employee=<id|uid> --preset=<id> --as=<login> [--format=json]';
        if (!in_array($sub, ['export', 'pack', 'import', 'preset-list', 'preset-apply'], true)) {
            Cli::usage($usage);
        }
        if ($sub === 'preset-list') {
            Cli::emit(['presets' => AiEmpPresets::list()]);
        }

        $ref = isset($opts['employee']) && is_string($opts['employee']) ? trim($opts['employee']) : '';
        if ($ref === '') {
            Cli::usage($usage);
        }
        $emp = ctype_digit($ref)
            ? AiEmpEmployees::find((int)$ref)
            : (static function (string $uid): ?array {
                $st = Database::pdo()->prepare('SELECT ID FROM base_ai_employees WHERE UID = ? LIMIT 1');
                $st->execute([$uid]);
                $id = $st->fetchColumn();
                return $id === false ? null : AiEmpEmployees::find((int)$id);
            })($ref);
        if ($emp === null) {
            Cli::fail('ai employee not found: ' . $ref, Cli::EXIT_FAIL);
        }
        $employeeId = (int)$emp['ID'];

        $actorLogin = isset($opts['as']) && is_string($opts['as']) ? trim($opts['as']) : '';
        $actorId = 0;
        if ($actorLogin !== '') {
            $user = UsersRepository::findByLogin($actorLogin);
            if ($user === null) {
                Cli::fail('user not found: ' . $actorLogin, Cli::EXIT_FAIL);
            }
            $actorId = (int)($user['ID'] ?? $user['id'] ?? 0);
        }

        $outFile = isset($opts['out']) && is_string($opts['out']) ? trim($opts['out']) : '';
        if ($sub === 'export' || $sub === 'pack') {
            $payload = $sub === 'export'
                ? AiEmpPortability::bundle($emp)
                : AiEmpConnectionPack::build($emp);
            $json = AiEmpSupport::json($payload) . "\n";
            if ($outFile !== '') {
                if (file_put_contents($outFile, $json) === false) {
                    Cli::fail('cannot write: ' . $outFile, Cli::EXIT_FAIL);
                }
                Cli::emit(['ok' => true, 'file' => $outFile, 'bytes' => strlen($json)]);
            }
            echo $json;
            exit(Cli::EXIT_OK);
        }

        if ($actorId === 0) {
            Cli::usage($usage . "\n(--as=<login> is required)");
        }
        if ($sub === 'import') {
            $file = isset($opts['file']) && is_string($opts['file']) ? trim($opts['file']) : '';
            if ($file === '' || !is_file($file) || filesize($file) > 5 * 1024 * 1024) {
                Cli::fail('bundle file missing or larger than 5 MB: ' . $file, Cli::EXIT_FAIL);
            }
            $bundle = json_decode((string)file_get_contents($file), true);
            if (!is_array($bundle)) {
                Cli::fail('bundle is not valid JSON', Cli::EXIT_FAIL);
            }
            $counts = AiEmpPortability::importInto($employeeId, $bundle, $actorId);
            Cli::emit(['ok' => true, 'employee' => (string)$emp['UID'], 'imported' => $counts]);
        }
        $preset = isset($opts['preset']) && is_string($opts['preset']) ? trim($opts['preset']) : '';
        Cli::emit(['ok' => true, 'employee' => (string)$emp['UID']] + AiEmpPresets::apply($employeeId, $preset, $actorId));
    }
}
