<?php
declare(strict_types=1);

/** Reads the last IDENT PostTimeTable. IDENT calls FreeSaaS; FreeSaaS does not poll IDENT. */
final class IdentApiClient
{
    public static function ensureTimetable(): bool
    {
        if (IdentTimetableRepository::latest() !== null) {
            return true;
        }
        if (IdentConfig::isStub()) {
            IdentTimetableRepository::store(IdentMockTransport::timetable());
            return IdentTimetableRepository::latest() !== null;
        }
        return false;
    }

    /**
     * @return array{ok:bool,rows:list<array<string,mixed>>,error?:string}
     */
    public static function doctors(): array
    {
        return self::collection('Doctors');
    }

    /**
     * @return array{ok:bool,rows:list<array<string,mixed>>,error?:string}
     */
    public static function branches(): array
    {
        return self::collection('Branches');
    }

    /**
     * @return array{ok:bool,rows:list<array<string,mixed>>,error?:string}
     */
    public static function intervals(): array
    {
        return self::collection('Intervals');
    }

    /** @return array{ok:bool,count?:int,branch_id?:int,received_at?:int,error?:string} */
    public static function ping(): array
    {
        if (!IdentConfig::apiReady()) {
            return ['ok' => false, 'error' => 'api config incomplete'];
        }
        if (!IdentApiClient::ensureTimetable()) {
            if (!IdentConfig::isStub()) {
                return ['ok' => true, 'count' => 0, 'branch_id' => IdentConfig::branchId(), 'received_at' => 0];
            }
            return ['ok' => false, 'error' => 'stub timetable not stored'];
        }
        $docs = self::doctors();
        if (!$docs['ok']) {
            return ['ok' => false, 'error' => (string)($docs['error'] ?? 'ping failed')];
        }
        $branch = IdentConfig::branchId();
        if ($branch < 1) {
            $branches = self::branches();
            if (!empty($branches['ok']) && $branches['rows'] !== []) {
                $branch = (int)($branches['rows'][0]['Id'] ?? $branches['rows'][0]['id'] ?? 0);
            }
        }
        return [
            'ok' => true,
            'count' => count($docs['rows']),
            'branch_id' => $branch,
            'received_at' => IdentTimetableRepository::receivedAt(),
        ];
    }

    /**
     * @return array{ok:bool,rows:list<array<string,mixed>>,error?:string}
     */
    private static function collection(string $key): array
    {
        if (!self::ensureTimetable()) {
            return ['ok' => false, 'rows' => [], 'error' => 'no PostTimeTable yet'];
        }
        $payload = IdentTimetableRepository::latest();
        if ($payload === null) {
            return ['ok' => false, 'rows' => [], 'error' => 'no PostTimeTable yet'];
        }
        $raw = $payload[$key] ?? $payload[strtolower($key)] ?? [];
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
