<?php
declare(strict_types=1);

/** Reads the last Adenta web-script journal. Adenta calls FreeSaaS; FreeSaaS does not poll Adenta. */
final class AdentaApiClient
{
    public static function ensureJournal(): bool
    {
        if (AdentaJournalRepository::latest() !== null) {
            return true;
        }
        if (AdentaConfig::isStub()) {
            AdentaJournalRepository::store(AdentaMockTransport::snapshot());
            return AdentaJournalRepository::latest() !== null;
        }
        return false;
    }

    /**
     * @return array{ok:bool,rows:list<array<string,mixed>>,error?:string}
     */
    public static function patients(): array
    {
        return self::collection('patients');
    }

    /**
     * @return array{ok:bool,rows:list<array<string,mixed>>,error?:string}
     */
    public static function visits(): array
    {
        return self::collection('visits');
    }

    /**
     * @return array{ok:bool,rows:list<array<string,mixed>>,error?:string}
     */
    public static function payments(): array
    {
        return self::collection('payments');
    }

    /**
     * Unique doctor names from visit events.
     *
     * @return array{ok:bool,rows:list<array<string,mixed>>,error?:string}
     */
    public static function doctors(): array
    {
        $visits = self::visits();
        if (!$visits['ok']) {
            return $visits;
        }
        $seen = [];
        $rows = [];
        foreach ($visits['rows'] as $row) {
            $name = trim((string)($row['doctor'] ?? ''));
            if ($name === '' || isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $rows[] = ['id' => $name, 'name' => $name, 'Name' => $name];
        }
        return ['ok' => true, 'rows' => $rows];
    }

    /** @return array{ok:bool,count?:int,received_at?:int,error?:string} */
    public static function ping(): array
    {
        if (!AdentaConfig::apiReady()) {
            return ['ok' => false, 'error' => 'api config incomplete'];
        }
        if (!self::ensureJournal()) {
            if (!AdentaConfig::isStub()) {
                return ['ok' => true, 'count' => 0, 'received_at' => 0];
            }
            return ['ok' => false, 'error' => 'stub journal not stored'];
        }
        $docs = self::doctors();
        if (!$docs['ok']) {
            return ['ok' => false, 'error' => (string)($docs['error'] ?? 'ping failed')];
        }
        return [
            'ok' => true,
            'count' => count($docs['rows']),
            'received_at' => AdentaJournalRepository::receivedAt(),
        ];
    }

    /**
     * @return array{ok:bool,rows:list<array<string,mixed>>,error?:string}
     */
    private static function collection(string $key): array
    {
        if (!self::ensureJournal()) {
            return ['ok' => false, 'rows' => [], 'error' => 'no web-script journal yet'];
        }
        $payload = AdentaJournalRepository::latest();
        if ($payload === null) {
            return ['ok' => false, 'rows' => [], 'error' => 'no web-script journal yet'];
        }
        $raw = $payload[$key] ?? [];
        $rows = [];
        if (is_array($raw)) {
            foreach ($raw as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }
        }
        return ['ok' => true, 'rows' => $rows];
    }
}
