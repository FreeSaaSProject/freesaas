<?php
declare(strict_types=1);

/** Catalog of ticket types for normalized base_fullstats. */
final class FullstatsTicketTypesRepository
{
    public static function tableExists(): bool
    {
        return Database::tableExists('base_fullstats_ticket_types');
    }

    public static function hasAbonementColumn(): bool
    {
        return TicketTypeEnums::hasAbonementColumn();
    }

    /**
     * Ensure a type row exists; return its ID.
     * When $classification is set, updates flags (import / classify).
     *
     * @param array{id_type?:int,is_limited?:int,is_payer?:int,is_oasis?:int,is_abonement?:int}|null $classification
     */
    public static function upsert(
        string $ticketType,
        string $titleSample = '',
        ?array $classification = null
    ): int {
        $ticketType = trim($ticketType);
        if ($ticketType === '' || !self::tableExists()) {
            return 0;
        }
        if (mb_strlen($ticketType) > 255) {
            $ticketType = mb_substr($ticketType, 0, 255);
        }
        $titleSample = trim($titleSample);
        if (mb_strlen($titleSample) > 255) {
            $titleSample = mb_substr($titleSample, 0, 255);
        }

        $hasAbon = self::hasAbonementColumn();
        $abonSel = $hasAbon ? ', IS_ABONEMENT AS is_abonement' : ', 0 AS is_abonement';
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            'SELECT ID AS id, TITLE_SAMPLE AS title_sample,
                    ID_TYPE AS id_type, IS_LIMITED AS is_limited,
                    IS_PAYER AS is_payer, IS_OASIS AS is_oasis'
            . $abonSel . '
             FROM base_fullstats_ticket_types WHERE TICKET_TYPE = ? LIMIT 1'
        );
        $st->execute([$ticketType]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        $idType = 0;
        $isLimited = 0;
        $isPayer = 0;
        $isOasis = 0;
        $isAbonement = 0;
        if (is_array($classification)) {
            $idType = TicketTypeEnums::normalizeIdType((int)($classification['id_type'] ?? 0));
            $isLimited = TicketTypeEnums::normalizeIsLimited((int)($classification['is_limited'] ?? 0));
            $isPayer = TicketTypeEnums::normalizeIsPayer((int)($classification['is_payer'] ?? 0));
            $isOasis = TicketTypeEnums::normalizeIsOasis((int)($classification['is_oasis'] ?? 0));
            $isAbonement = TicketTypeEnums::normalizeIsAbonement((int)($classification['is_abonement'] ?? 0));
            if ($idType === 1) {
                $isPayer = 2;
            } elseif ($idType === 2 || $idType === 3) {
                $isPayer = 1;
            }
        }

        if ($row) {
            $id = (int)$row['id'];
            $sets = [];
            $params = [];
            if ($titleSample !== '' && trim((string)$row['title_sample']) === '') {
                $sets[] = 'TITLE_SAMPLE = ?';
                $params[] = $titleSample;
            }
            if (is_array($classification)) {
                $sets[] = 'ID_TYPE = ?';
                $params[] = $idType;
                $sets[] = 'IS_LIMITED = ?';
                $params[] = $isLimited;
                $sets[] = 'IS_PAYER = ?';
                $params[] = $isPayer;
                $sets[] = 'IS_OASIS = ?';
                $params[] = $isOasis;
                if ($hasAbon) {
                    $sets[] = 'IS_ABONEMENT = ?';
                    $params[] = $isAbonement;
                }
            }
            if ($sets !== []) {
                $params[] = $id;
                $pdo->prepare(
                    'UPDATE base_fullstats_ticket_types SET ' . implode(', ', $sets) . ' WHERE ID = ?'
                )->execute($params);
            }
            return $id;
        }

        if ($hasAbon) {
            $ins = $pdo->prepare(
                'INSERT INTO base_fullstats_ticket_types
                 (TICKET_TYPE, TITLE_SAMPLE, ID_TYPE, IS_LIMITED, IS_PAYER, IS_OASIS, IS_ABONEMENT)
                 VALUES (?,?,?,?,?,?,?)'
            );
            $insArgs = [$ticketType, $titleSample, $idType, $isLimited, $isPayer, $isOasis, $isAbonement];
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO base_fullstats_ticket_types
                 (TICKET_TYPE, TITLE_SAMPLE, ID_TYPE, IS_LIMITED, IS_PAYER, IS_OASIS)
                 VALUES (?,?,?,?,?,?)'
            );
            $insArgs = [$ticketType, $titleSample, $idType, $isLimited, $isPayer, $isOasis];
        }
        try {
            $ins->execute($insArgs);
            return (int)$pdo->lastInsertId();
        } catch (Throwable $e) {
            // Race: unique key — re-select.
            $st->execute([$ticketType]);
            $again = $st->fetch(PDO::FETCH_ASSOC);
            return $again ? (int)$again['id'] : 0;
        }
    }

    /**
     * @return array{id:int,ticket_type:string,title_sample:string,id_type:int,is_limited:int,is_payer:int,is_oasis:int,is_abonement:int}|null
     */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableExists()) {
            return null;
        }
        $abonSel = self::hasAbonementColumn() ? ', IS_ABONEMENT AS is_abonement' : ', 0 AS is_abonement';
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, TICKET_TYPE AS ticket_type, TITLE_SAMPLE AS title_sample,
                    ID_TYPE AS id_type, IS_LIMITED AS is_limited,
                    IS_PAYER AS is_payer, IS_OASIS AS is_oasis'
            . $abonSel . '
             FROM base_fullstats_ticket_types WHERE ID = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * @return array{id:int,ticket_type:string,title_sample:string,id_type:int,is_limited:int,is_payer:int,is_oasis:int,is_abonement:int}|null
     */
    public static function findByType(string $ticketType): ?array
    {
        $ticketType = trim($ticketType);
        if ($ticketType === '' || !self::tableExists()) {
            return null;
        }
        $abonSel = self::hasAbonementColumn() ? ', IS_ABONEMENT AS is_abonement' : ', 0 AS is_abonement';
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, TICKET_TYPE AS ticket_type, TITLE_SAMPLE AS title_sample,
                    ID_TYPE AS id_type, IS_LIMITED AS is_limited,
                    IS_PAYER AS is_payer, IS_OASIS AS is_oasis'
            . $abonSel . '
             FROM base_fullstats_ticket_types WHERE TICKET_TYPE = ? LIMIT 1'
        );
        $st->execute([$ticketType]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * @return array{id_type:int,is_limited:int,is_payer:int,is_oasis:int,is_abonement:int}|null
     */
    public static function classificationForType(string $ticketType): ?array
    {
        $row = self::findByType($ticketType);
        if ($row === null) {
            return null;
        }
        $hasAbon = self::hasAbonementColumn();
        if ((int)$row['id_type'] < 1
            && (int)$row['is_limited'] < 1
            && (int)$row['is_payer'] < 1
            && (int)$row['is_oasis'] < 1
            && (!$hasAbon || (int)$row['is_abonement'] < 1)
        ) {
            return null;
        }
        return [
            'id_type' => (int)$row['id_type'],
            'is_limited' => (int)$row['is_limited'],
            'is_payer' => (int)$row['is_payer'],
            'is_oasis' => (int)$row['is_oasis'],
            'is_abonement' => (int)($row['is_abonement'] ?? 0),
        ];
    }

    /**
     * Apply classification on the type row (product-level flags).
     *
     * @return int type id (0 if missing)
     */
    public static function classify(
        string $ticketType,
        int $idType,
        int $isLimited,
        int $isPayer,
        int $isOasis,
        int $isAbonement = 0
    ): int {
        return self::upsert($ticketType, '', [
            'id_type' => $idType,
            'is_limited' => $isLimited,
            'is_payer' => $isPayer,
            'is_oasis' => $isOasis,
            'is_abonement' => $isAbonement,
        ]);
    }
}
