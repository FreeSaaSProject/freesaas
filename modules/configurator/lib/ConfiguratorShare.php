<?php
declare(strict_types=1);

/**
 * Ways to hand a deal's personal configurator link to its contacts.
 * Nothing is sent from here: each action opens WhatsApp, Telegram or the mail client
 * with the message already filled in, and the manager presses send.
 */
final class ConfiguratorShare
{
    /**
     * @return list<array{name:string,actions:list<array{kind:string,label:string,href:string}>}>
     */
    public static function forDeal(int $dealId, string $url): array
    {
        if ($dealId < 1 || $url === '' || !class_exists('CrmDealsRepository', false)) {
            return [];
        }
        $contacts = CrmDealsRepository::contactLinks($dealId);
        if ($contacts !== [] && class_exists('CrmContactResolver', false) && class_exists('ClientChannelsRepository', false)) {
            $contacts = CrmContactResolver::withChannels($contacts);
        }
        $text = t('configurator.panel.share_text', ['url' => $url]);
        $out = [];
        foreach ($contacts as $c) {
            $actions = self::actions($c, $url, $text);
            if ($actions === []) {
                continue;
            }
            $name = trim((string)($c['name'] ?? ''));
            $out[] = [
                'name' => $name !== '' ? $name : t('configurator.panel.share_contact'),
                'actions' => $actions,
            ];
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $contact
     * @return list<array{kind:string,label:string,href:string}>
     */
    private static function actions(array $contact, string $url, string $text): array
    {
        $out = [];
        $seen = [];
        $channels = is_array($contact['channels'] ?? null) ? $contact['channels'] : [];
        foreach ($channels as $ch) {
            if (!is_array($ch)) {
                continue;
            }
            $type = (string)($ch['type'] ?? '');
            $href = self::channelHref($type, (string)($ch['href'] ?? ''), (string)($ch['value'] ?? ''), $url, $text);
            if ($href === '' || isset($seen[$type])) {
                continue;
            }
            $seen[$type] = true;
            $out[] = ['kind' => $type, 'label' => self::label($type), 'href' => $href];
        }
        $tel = preg_replace('/\D+/', '', (string)($contact['tel'] ?? '')) ?? '';
        if ($tel !== '' && !isset($seen['whatsapp'])) {
            $out[] = [
                'kind' => 'whatsapp',
                'label' => self::label('whatsapp'),
                'href' => 'https://wa.me/' . $tel . '?text=' . rawurlencode($text),
            ];
        }
        $mail = trim((string)($contact['mail'] ?? ''));
        if ($mail !== '' && filter_var($mail, FILTER_VALIDATE_EMAIL)) {
            $out[] = [
                'kind' => 'mail',
                'label' => self::label('mail'),
                'href' => 'mailto:' . $mail
                    . '?subject=' . rawurlencode(t('configurator.panel.share_subject'))
                    . '&body=' . rawurlencode($text),
            ];
        }

        return $out;
    }

    private static function channelHref(string $type, string $href, string $value, string $url, string $text): string
    {
        if ($type === 'whatsapp') {
            $digits = preg_replace('/\D+/', '', $value !== '' ? $value : $href) ?? '';
            if ($digits === '') {
                return '';
            }

            return 'https://wa.me/' . $digits . '?text=' . rawurlencode($text);
        }
        if ($type === 'telegram') {
            $user = ltrim(trim($value), '@');
            if ($user === '' && preg_match('#(?:t\.me|telegram\.me)/([A-Za-z0-9_]+)#', $href, $m)) {
                $user = $m[1];
            }
            if ($user === '' || !preg_match('/^[A-Za-z0-9_]{3,64}$/', $user)) {
                return '';
            }

            return 'https://t.me/' . $user . '?text=' . rawurlencode($text);
        }
        return '';
    }

    private static function label(string $kind): string
    {
        $key = 'configurator.panel.share_' . $kind;

        return t($key) !== $key ? t($key) : $kind;
    }
}
