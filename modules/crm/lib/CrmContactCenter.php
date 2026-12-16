<?php
declare(strict_types=1);

/**
 * Contact-center hub tiles. Built-ins (Clients, Deals, Mail, Intake) are soft:
 * a tile appears only when its module is enabled and the user may open it.
 * Other modules append via EventBus `crm.contact_center.tiles` {tiles:[{title,url,module}]}.
 */
final class CrmContactCenter
{
    /** @return list<array{title:string,url:string,module:string}> */
    public static function tiles(): array
    {
        $out = [];
        $seen = [];
        $add = static function (array $tile) use (&$out, &$seen): void {
            $title = trim((string)($tile['title'] ?? ''));
            $url = trim((string)($tile['url'] ?? ''));
            // Same-origin paths only: tiles come from other modules' listeners.
            if ($title === '' || $url === '' || $url[0] !== '/' || str_starts_with($url, '//') || isset($seen[$url])) {
                return;
            }
            $seen[$url] = true;
            $out[] = ['title' => $title, 'url' => $url, 'module' => (string)($tile['module'] ?? '')];
        };

        if (ModuleManager::isEnabled('clients') && Auth::can('clients.view')) {
            $add(['title' => t('crm.cc.tile.clients'), 'url' => '/clients', 'module' => 'clients']);
        }
        if (Auth::can('crm.view')) {
            $add(['title' => t('crm.cc.tile.deals'), 'url' => '/crm/deals', 'module' => 'crm']);
        }
        if (ModuleManager::isEnabled('mail') && (Auth::can('mail.inbox') || Auth::can('mail.view'))) {
            $add(['title' => t('crm.cc.tile.mail'), 'url' => '/mail/inbox', 'module' => 'mail']);
        }
        if (ModuleManager::isEnabled('intake') && Auth::can('intake.view')) {
            $add(['title' => t('crm.cc.tile.intake'), 'url' => '/intake', 'module' => 'intake']);
        }

        $payload = EventBus::emit('crm.contact_center.tiles', ['tiles' => []]);
        $extra = is_array($payload) && is_array($payload['tiles'] ?? null) ? $payload['tiles'] : [];
        foreach ($extra as $tile) {
            if (is_array($tile)) {
                $add($tile);
            }
        }

        return $out;
    }
}
