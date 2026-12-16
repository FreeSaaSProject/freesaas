<?php
declare(strict_types=1);

/**
 * IMAP/SMTP presets for common mailbox providers (connect wizard UI).
 */
final class MailProviders
{
    /**
     * @return list<array{
     *   id:string,label_key:string,hint_key:string,
     *   imap_host:string,imap_port:int,imap_encryption:string,
     *   smtp_host:string,smtp_port:int,smtp_encryption:string,
     *   icon:string
     * }>
     */
    public static function all(): array
    {
        return [
            [
                'id' => 'yandex',
                'label_key' => 'mail.provider.yandex',
                'hint_key' => 'mail.provider.yandex_hint',
                'imap_host' => 'imap.yandex.ru',
                'imap_port' => 993,
                'imap_encryption' => 'ssl',
                'smtp_host' => 'smtp.yandex.ru',
                'smtp_port' => 465,
                'smtp_encryption' => 'ssl',
                'icon' => 'Я',
            ],
            [
                'id' => 'mailru',
                'label_key' => 'mail.provider.mailru',
                'hint_key' => 'mail.provider.mailru_hint',
                'imap_host' => 'imap.mail.ru',
                'imap_port' => 993,
                'imap_encryption' => 'ssl',
                'smtp_host' => 'smtp.mail.ru',
                'smtp_port' => 465,
                'smtp_encryption' => 'ssl',
                'icon' => '@',
            ],
            [
                'id' => 'gmail',
                'label_key' => 'mail.provider.gmail',
                'hint_key' => 'mail.provider.gmail_hint',
                'imap_host' => 'imap.gmail.com',
                'imap_port' => 993,
                'imap_encryption' => 'ssl',
                'smtp_host' => 'smtp.gmail.com',
                'smtp_port' => 465,
                'smtp_encryption' => 'ssl',
                'icon' => 'G',
            ],
            [
                'id' => 'other',
                'label_key' => 'mail.provider.other',
                'hint_key' => 'mail.provider.other_hint',
                'imap_host' => '',
                'imap_port' => 993,
                'imap_encryption' => 'ssl',
                'smtp_host' => '',
                'smtp_port' => 587,
                'smtp_encryption' => 'tls',
                'icon' => '⋯',
            ],
        ];
    }

    /** @return array<string,mixed>|null */
    public static function find(string $id): ?array
    {
        $id = strtolower(trim($id));
        foreach (self::all() as $p) {
            if ($p['id'] === $id) {
                return $p;
            }
        }

        return null;
    }

    /**
     * Public JSON for the connect wizard (no secrets).
     *
     * @return list<array<string,mixed>>
     */
    public static function forUi(): array
    {
        $out = [];
        foreach (self::all() as $p) {
            $out[] = [
                'id' => $p['id'],
                'label' => t($p['label_key']),
                'hint' => t($p['hint_key']),
                'icon' => $p['icon'],
                'imap_host' => $p['imap_host'],
                'imap_port' => $p['imap_port'],
                'imap_encryption' => $p['imap_encryption'],
                'smtp_host' => $p['smtp_host'],
                'smtp_port' => $p['smtp_port'],
                'smtp_encryption' => $p['smtp_encryption'],
            ];
        }

        return $out;
    }
}
