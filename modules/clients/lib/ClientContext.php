<?php
declare(strict_types=1);

/**
 * Aggregate client timeline from product modules via EventBus clients.context.collect.
 * No separate conversation table — subscribers append items from their own stores.
 */
final class ClientContext
{
    /**
     * @param array{limit?:int} $opts
     * @return array{client_id:int,items:list<array<string,mixed>>,sources:list<string>}
     */
    public static function collect(int $clientId, array $opts = []): array
    {
        $clientId = max(0, $clientId);
        $limit = max(1, min(200, (int)($opts['limit'] ?? 80)));
        $payload = EventBus::emit('clients.context.collect', [
            'client_id' => $clientId,
            'limit' => $limit,
            'items' => [],
            'sources' => [],
        ]);
        if (!is_array($payload)) {
            $payload = [];
        }
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        usort($items, static function ($a, $b): int {
            $at = (int)(is_array($a) ? ($a['at'] ?? 0) : 0);
            $bt = (int)(is_array($b) ? ($b['at'] ?? 0) : 0);
            return $bt <=> $at ?: ((int)(is_array($b) ? ($b['id'] ?? 0) : 0) <=> (int)(is_array($a) ? ($a['id'] ?? 0) : 0));
        });
        if (count($items) > $limit) {
            $items = array_slice($items, 0, $limit);
        }
        $sources = is_array($payload['sources'] ?? null) ? $payload['sources'] : [];
        $sources = array_values(array_unique(array_map('strval', $sources)));
        return [
            'client_id' => $clientId,
            'items' => $items,
            'sources' => $sources,
        ];
    }
}
