<?php
declare(strict_types=1);

/**
 * Link type `ticket`: core tickets (base_news TYPE=2) attached to a project.
 * Tickets stay owned by core; projects keeps only base_project_links rows.
 */
final class ProjectTickets
{
    public const TYPE = 'ticket';

    public static function available(): bool
    {
        return class_exists('NewsRepository') && Database::tableExists('base_news');
    }

    /** Open ticket = STATUS 1 (same predicate as the core «overdue» filter). */
    public static function isOpen(array $row): bool
    {
        return (int)($row['STATUS'] ?? 0) === 1;
    }

    public static function isOverdue(array $row, ?int $now = null): bool
    {
        $deadline = (int)($row['DT_DEADLINE'] ?? 0);
        return self::isOpen($row) && $deadline > 0 && $deadline < ($now ?? time());
    }

    /** Null = ok, otherwise a translated error. */
    public static function validate(int $id): ?string
    {
        if (!self::available()) {
            return t('projects.tickets.err.unavailable');
        }
        $row = NewsRepository::find($id);
        if ($row === null || (int)($row['TYPE'] ?? 0) !== 2 || (int)($row['HAS_CHILDREN'] ?? 0) === 1
            || !NewsRepository::canView($row, Auth::userId())
        ) {
            return t('projects.tickets.err.not_ticket', ['id' => (string)$id]);
        }
        return null;
    }

    /**
     * @param list<int> $ids
     * @return array<int,array{title:string,subtitle:string,url:string,badge:string}>
     */
    public static function resolve(array $ids): array
    {
        $out = [];
        if (!self::available()) {
            return $out;
        }
        $statuses = NewsRepository::statuses();
        $uid = Auth::userId();
        foreach ($ids as $id) {
            $id = (int)$id;
            $row = $id > 0 ? NewsRepository::find($id) : null;
            if ($row === null || !NewsRepository::canView($row, $uid)) {
                continue;
            }
            $statusName = (string)($statuses[(int)$row['STATUS']]['NAME'] ?? '');
            $deadline = (int)($row['DT_DEADLINE'] ?? 0);
            $parts = [];
            if ($statusName !== '') {
                $parts[] = $statusName;
            }
            if ($deadline > 0) {
                $parts[] = t('projects.tickets.deadline', ['date' => date('d.m.Y', $deadline)]);
            }
            $out[$id] = [
                'title' => trim((string)($row['NAME'] ?? '')) !== '' ? (string)$row['NAME'] : ('#' . $id),
                'subtitle' => implode(' · ', $parts),
                'url' => '/news/' . $id,
                'badge' => self::isOverdue($row) ? t('projects.tickets.overdue') : '',
            ];
        }
        return $out;
    }

    /** @return list<array{id:int,title:string,subtitle:string}> */
    public static function search(string $q, int $limit): array
    {
        if (!self::available()) {
            return [];
        }
        $where = ['TYPE = 2', 'DISABLED = 0', 'HAS_CHILDREN = 0'];
        $params = [];
        if ($q !== '') {
            if (ctype_digit($q)) {
                $where[] = '(ID = ? OR NAME LIKE ?)';
                $params[] = (int)$q;
            } else {
                $where[] = 'NAME LIKE ?';
            }
            $params[] = '%' . $q . '%';
        }
        $stmt = Database::pdo()->prepare(
            'SELECT * FROM base_news WHERE ' . implode(' AND ', $where) . ' ORDER BY ID DESC LIMIT ' . (int)($limit * 3)
        );
        $stmt->execute($params);
        $uid = Auth::userId();
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            if (!NewsRepository::canView($row, $uid)) {
                continue;
            }
            $id = (int)$row['ID'];
            $out[] = [
                'id' => $id,
                'title' => trim((string)$row['NAME']) !== '' ? (string)$row['NAME'] : ('#' . $id),
                'subtitle' => '#' . $id,
            ];
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /**
     * Overdue summary for a project's raw link rows (open tickets past deadline).
     *
     * @param list<array<string,mixed>> $links rows from ProjectLinksRepository::listForProject()
     * @return array{open:int,overdue:int}
     */
    public static function summary(array $links): array
    {
        $ids = [];
        foreach ($links as $l) {
            if ((string)($l['ENTITY_TYPE'] ?? '') === self::TYPE) {
                $ids[] = (int)$l['ENTITY_ID'];
            }
        }
        $sum = ['open' => 0, 'overdue' => 0];
        if ($ids === [] || !self::available()) {
            return $sum;
        }
        $uid = Auth::userId();
        foreach (array_unique($ids) as $id) {
            $row = NewsRepository::find($id);
            if ($row === null || !NewsRepository::canView($row, $uid) || !self::isOpen($row)) {
                continue;
            }
            $sum['open']++;
            if (self::isOverdue($row)) {
                $sum['overdue']++;
            }
        }
        return $sum;
    }
}
