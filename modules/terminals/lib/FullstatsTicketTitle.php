<?php
declare(strict_types=1);

/**
 * Parse / format 1C package TITLE_FULL without storing the VARCHAR.
 *
 * Shape: Пакет услуг "{ticket_type}" {package_id} от {dd.mm.yyyy}[ {note}]
 */
final class FullstatsTicketTitle
{
    /**
     * @return array{
     *   ticket_type:string,
     *   onec_package_id:int,
     *   onec_doc_date:?string,
     *   title_note:string
     * }
     */
    public static function parse(string $titleFull, string $ticketTypeHint = ''): array
    {
        $titleFull = trim($titleFull);
        $ticketType = trim($ticketTypeHint);
        $out = [
            'ticket_type' => $ticketType,
            'onec_package_id' => 0,
            'onec_doc_date' => null,
            'title_note' => '',
        ];
        if ($titleFull === '') {
            return $out;
        }

        // From the right: number + " от " + date + optional note (nested quotes in type OK).
        if (preg_match('/\s(\d+)\s+от\s+(\d{2}\.\d{2}\.\d{4})(.*)$/u', $titleFull, $m) === 1) {
            $out['onec_package_id'] = (int)$m[1];
            $out['onec_doc_date'] = self::dmyToIso((string)$m[2]);
            $out['title_note'] = self::normalizeNote((string)$m[3]);
        }

        if ($out['ticket_type'] === '') {
            if (preg_match('/^Пакет услуг "(.*)"\s+\d+\s+от\s+/u', $titleFull, $qm) === 1) {
                $out['ticket_type'] = trim((string)$qm[1]);
            } elseif (class_exists('OnecClient', false)) {
                $extracted = OnecClient::extractTicketType($titleFull);
                if ($extracted !== '') {
                    $out['ticket_type'] = $extracted;
                }
            } elseif (preg_match('/"([^"]+)"/u', $titleFull, $qm) === 1) {
                $out['ticket_type'] = trim((string)$qm[1]);
            }
        }
        if ($out['ticket_type'] === '' && $titleFull !== '') {
            $out['ticket_type'] = $titleFull;
        }
        return $out;
    }

    public static function format(
        string $ticketType,
        int $packageId,
        ?string $docDateIso,
        string $note = '',
        ?int $fallbackUnix = null
    ): string {
        $ticketType = trim($ticketType);
        $note = self::normalizeNote($note);
        $dmy = self::isoToDmy($docDateIso);
        if ($dmy === null && $fallbackUnix !== null && $fallbackUnix > 0) {
            $dmy = date('d.m.Y', $fallbackUnix);
        }
        if ($ticketType === '' || $packageId < 1 || $dmy === null) {
            return $ticketType;
        }
        $s = 'Пакет услуг "' . $ticketType . '" ' . $packageId . ' от ' . $dmy;
        if ($note !== '') {
            $s .= ' ' . $note;
        }
        return $s;
    }

    /**
     * @param array<string,mixed> $row list/find row with ticket_type + package fields
     */
    public static function formatFromRow(array $row): string
    {
        $doc = $row['onec_doc_date'] ?? null;
        $docStr = is_string($doc) && $doc !== '' ? $doc : null;
        return self::format(
            (string)($row['ticket_type'] ?? ''),
            (int)($row['onec_package_id'] ?? 0),
            $docStr,
            (string)($row['title_note'] ?? ''),
            (int)($row['dtstart'] ?? 0)
        );
    }

    public static function normalizeNote(string $note): string
    {
        $note = trim($note);
        if ($note === '') {
            return '';
        }
        if (mb_strlen($note) > 40) {
            $note = mb_substr($note, 0, 40);
        }
        return $note;
    }

    public static function dmyToIso(string $dmy): ?string
    {
        if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', trim($dmy), $m) !== 1) {
            return null;
        }
        $y = (int)$m[3];
        $mo = (int)$m[2];
        $d = (int)$m[1];
        if (!checkdate($mo, $d, $y)) {
            return null;
        }
        return sprintf('%04d-%02d-%02d', $y, $mo, $d);
    }

    public static function isoToDmy(?string $iso): ?string
    {
        if ($iso === null) {
            return null;
        }
        $iso = trim($iso);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m) !== 1) {
            return null;
        }
        return $m[3] . '.' . $m[2] . '.' . $m[1];
    }
}
