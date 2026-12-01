<?php
declare(strict_types=1);

/** Diagnostic snapshot for /ai-employees-bot (UI + agent JSON): which bot serves the managers and who gets pushes. */
final class AiEmpBotStatus
{
    /**
     * @return array{
     *   platforms:list<array{platform:string,bot:?string,dedicated:bool,webhook:string,title:string}>,
     *   recipients:list<array{id:int,name:string,max:bool,telegram:bool}>,
     *   employees:int,employees_without_manager:int,cfg:array<string,string>,digest_at:string
     * }
     */
    public static function collect(): array
    {
        $platforms = [];
        foreach (['max', 'telegram'] as $p) {
            $bot = BotRegistry::resolve(AiEmpBotConfig::PURPOSE, $p, 'staff');
            $platforms[] = [
                'platform' => $p,
                'bot' => $bot !== null ? $bot['code'] : null,
                'dedicated' => $bot !== null && !BotRegistry::isGeneric($bot),
                'webhook' => $bot !== null ? BotRegistry::webhookPath($bot['code'], $p) : '',
                'title' => $bot !== null ? (string)$bot['title'] : '',
            ];
        }
        $recipients = [];
        $ids = AiEmpBotAccess::recipients();
        if ($ids !== []) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $st = Database::pdo()->prepare("SELECT id, name FROM base_users WHERE id IN ($in) ORDER BY name ASC");
            $st->execute($ids);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $u) {
                $t = BotIdentity::staffTargets((int)$u['id']);
                $recipients[] = [
                    'id' => (int)$u['id'],
                    'name' => (string)$u['name'],
                    'max' => (string)($t['max'] ?? '') !== '',
                    'telegram' => (string)($t['telegram'] ?? '') !== '',
                ];
            }
        }
        $emps = AiEmpEmployees::list(['limit' => 200])['items'];
        $without = 0;
        foreach ($emps as $e) {
            if ((int)($e['MANAGER_USER_ID'] ?? 0) === 0 && (string)$e['STATUS'] !== 'archived') {
                $without++;
            }
        }
        return [
            'platforms' => $platforms,
            'recipients' => $recipients,
            'employees' => count($emps),
            'employees_without_manager' => $without,
            'cfg' => AiEmpBotConfig::all(),
            'digest_at' => AiEmpBotConfig::digestAt(),
        ];
    }
}
