<?php
declare(strict_types=1);

/**
 * Configuration helper for the saby module (cfg/modules/saby.ini).
 */
final class SabyConfig
{
    public const MASK = '••••••••';

    /** @return array<string, mixed> */
    public static function all(): array
    {
        return [
            'app_client_id' => trim((string)Config::get('saby', 'app_client_id', '')),
            'app_secret' => trim((string)Config::get('saby', 'app_secret', '')),
            'secret_key' => trim((string)Config::get('saby', 'secret_key', '')),
            'employee_id' => trim((string)Config::get('saby', 'employee_id', '')),
            'employee_fio' => trim((string)Config::get('saby', 'employee_fio', '')),
            'ticket_id' => max(0, (int)Config::get('saby', 'ticket_id', 0)),
            'status_in_work_id' => max(0, (int)Config::get('saby', 'status_in_work_id', 0)),
            'status_done_id' => max(0, (int)Config::get('saby', 'status_done_id', 0)),
            'poll_minutes' => self::pollMinutes(),
            'last_event_id' => trim((string)Config::get('saby', 'last_event_id', '')),
            'last_event_dt' => trim((string)Config::get('saby', 'last_event_dt', '')),
            'last_doc_id' => trim((string)Config::get('saby', 'last_doc_id', '')),
        ];
    }

    /** @return array<string, mixed> */
    public static function forView(): array
    {
        $cfg = self::all();
        $cfg['app_secret_set'] = $cfg['app_secret'] !== '';
        $cfg['secret_key_set'] = $cfg['secret_key'] !== '';
        $cfg['app_secret'] = $cfg['app_secret_set'] ? self::MASK : '';
        $cfg['secret_key'] = $cfg['secret_key_set'] ? self::MASK : '';
        return $cfg;
    }

    public static function isConfigured(): bool
    {
        $cfg = self::all();
        return $cfg['app_client_id'] !== ''
            && $cfg['app_secret'] !== ''
            && $cfg['secret_key'] !== '';
    }

    public static function pollMinutes(): int
    {
        $m = (int)Config::get('saby', 'poll_minutes', 15);
        return max(5, min(1440, $m));
    }

    /** @param array<string, mixed> $input */
    public static function save(array $input): void
    {
        $cur = self::all();

        $appClientId = trim((string)($input['app_client_id'] ?? $cur['app_client_id']));
        $appSecretIn = trim((string)($input['app_secret'] ?? ''));
        $secretKeyIn = trim((string)($input['secret_key'] ?? ''));

        $appSecret = ($appSecretIn === '' || $appSecretIn === self::MASK) ? $cur['app_secret'] : $appSecretIn;
        $secretKey = ($secretKeyIn === '' || $secretKeyIn === self::MASK) ? $cur['secret_key'] : $secretKeyIn;

        $employeeId = trim((string)($input['employee_id'] ?? $cur['employee_id']));
        $employeeFio = trim((string)($input['employee_fio'] ?? $cur['employee_fio']));
        $ticketId = max(0, (int)($input['ticket_id'] ?? $cur['ticket_id']));
        $statusInWork = max(0, (int)($input['status_in_work_id'] ?? $cur['status_in_work_id']));
        $statusDone = max(0, (int)($input['status_done_id'] ?? $cur['status_done_id']));
        $pollMinutes = max(5, min(1440, (int)($input['poll_minutes'] ?? $cur['poll_minutes'])));

        Config::set('saby', 'app_client_id', $appClientId);
        Config::set('saby', 'app_secret', $appSecret);
        Config::set('saby', 'secret_key', $secretKey);
        Config::set('saby', 'employee_id', $employeeId);
        Config::set('saby', 'employee_fio', $employeeFio);
        Config::set('saby', 'ticket_id', (string)$ticketId);
        Config::set('saby', 'status_in_work_id', (string)$statusInWork);
        Config::set('saby', 'status_done_id', (string)$statusDone);
        Config::set('saby', 'poll_minutes', (string)$pollMinutes);
    }

    public static function saveTicketId(int $ticketId): void
    {
        Config::set('saby', 'ticket_id', (string)max(0, $ticketId));
    }

    public static function saveCursor(string $eventId, string $eventDt, string $docId = ''): void
    {
        Config::set('saby', 'last_event_id', $eventId);
        Config::set('saby', 'last_event_dt', $eventDt);
        Config::set('saby', 'last_doc_id', $docId);
    }
}
