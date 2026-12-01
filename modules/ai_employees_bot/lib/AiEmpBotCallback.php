<?php
declare(strict_types=1);

/**
 * callback_data grammar of the manager bot: `aie:<action>[:<n>[:<x>]]` (<= 64 bytes, Telegram limit).
 * n = numeric id or page, x = short token (decision letter, urgency flag).
 */
final class AiEmpBotCallback
{
    public const PREFIX = 'aie:';

    /** action => whether n is required. */
    public const ACTIONS = [
        'home' => false,   // cabinet
        'l' => false,      // employees list, n = page
        'e' => true,       // employee card, n = employee id
        't' => false,      // tasks, n = employee id (0 = all), x = page
        'td' => true,      // task detail, n = task id
        'j' => true,       // journal, n = employee id, x = page
        'jd' => true,      // journal entry, n = journal id
        'in' => false,     // inbox, n = employee id (0 = all)
        'ap' => true,      // approval detail, n = approval id
        'ad' => true,      // approval decide, n = approval id, x = a|r
        'qa' => true,      // answer prompt, n = task id
        'tr' => true,      // uncertain op resolve, n = task id, x = r|c
        'tc' => true,      // task cancel prompt, n = task id
        'tcy' => true,     // task cancel confirmed
        'st' => true,      // status toggle, n = employee id, x = p|a
        'es' => true,      // emergency stop prompt, n = employee id
        'esy' => true,     // emergency stop confirmed
        'g' => false,      // give task: n = employee id (0 = pick one)
        'gs' => true,      // give task: skip description
        'gc' => true,      // give task: create, x = n|u
        'c' => true,       // chat with an employee, n = employee id
        'cw' => true,      // chat: send the pending text to employee n (picked from the list)
        'dlog' => false,   // debug chat log: n = 0 stop, 1 resume
        'x' => false,      // cancel input, back to cabinet
    ];

    public static function build(string $action, ?int $n = null, string $x = ''): string
    {
        $s = self::PREFIX . $action;
        if ($n !== null) {
            $s .= ':' . $n;
            if ($x !== '') {
                $s .= ':' . $x;
            }
        }
        return $s;
    }

    /**
     * @return array{action:string,n:int,x:string}|null null when the data is not ours or malformed
     */
    public static function parse(string $data): ?array
    {
        if (strpos($data, self::PREFIX) !== 0 || strlen($data) > 64) {
            return null;
        }
        if (preg_match('/^aie:([a-z]{1,4})(?::(\d{1,12})(?::([A-Za-z0-9]{1,8}))?)?$/D', $data, $m) !== 1) {
            return null;
        }
        $action = $m[1];
        if (!array_key_exists($action, self::ACTIONS)) {
            return null;
        }
        $hasN = isset($m[2]) && $m[2] !== '';
        if (self::ACTIONS[$action] && !$hasN) {
            return null;
        }
        return ['action' => $action, 'n' => $hasN ? (int)$m[2] : 0, 'x' => $m[3] ?? ''];
    }
}
