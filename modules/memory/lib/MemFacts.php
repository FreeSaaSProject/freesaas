<?php
declare(strict_types=1);

/** Facts about the owner. A model only proposes them; what the assistant knows is decided by the owner. */
final class MemFacts
{
    public const TOPICS = ['person', 'family', 'home', 'work', 'projects', 'clients', 'tech', 'health', 'food', 'leisure', 'preferences', 'plans', 'other'];
    public const STATUSES = ['proposed', 'active', 'rejected', 'superseded'];
    private const EGRESS_PREF = 'memory.facts_egress';
    private const CONTEXT_CHARS = 6000;
    /** A summary is dense, so it is read in smaller pieces than chats. */
    public const NOTE_CHARS = 3000;

    private int $uid;
    private MemScope $scope;

    public function __construct(MemScope $scope)
    {
        $this->scope = $scope;
        $this->uid = $scope->ownerId();
    }

    /** @param list<mixed> $args */
    private function run(string $sql, array $args = []): PDOStatement
    {
        $st = Database::pdo()->prepare($sql);
        $st->execute($args);

        return $st;
    }

    // ---- reading ----------------------------------------------------------------------------

    /** @return array<string,int> number of facts by status */
    public function counts(): array
    {
        return array_map('intval', $this->run('SELECT STATUS, COUNT(*) FROM base_mem_claims WHERE OWNER_USER_ID = ? GROUP BY STATUS', [$this->uid])->fetchAll(PDO::FETCH_KEY_PAIR)) + array_fill_keys(self::STATUSES, 0);
    }

    /**
     * Facts with their quotes, topics in a fixed order.
     *
     * @param list<string> $statuses
     * @return list<array<string,mixed>>
     */
    public function list(array $statuses): array
    {
        $in = implode(',', array_fill(0, count($statuses), '?'));
        $rows = $this->run(
            "SELECT ID id, PROJECT_ID project_id, TOPIC topic, STATEMENT statement, STATUS status, SOURCE source, SUPERSEDED_BY superseded_by, CONFLICT_ID conflict_id, VALID_FROM dt, DT_CREATE dt_create
             FROM base_mem_claims WHERE OWNER_USER_ID = ? AND STATUS IN ({$in}) ORDER BY VALID_FROM DESC, ID",
            array_merge([$this->uid], $statuses)
        )->fetchAll(PDO::FETCH_ASSOC);
        $quotes = [];
        foreach ($this->run(
            "SELECT e.CLAIM_ID, e.QUOTE quote, e.MESSAGE_ID message_id, m.CHAT_ID chat_id, m.DT dt, c.TITLE title
             FROM base_mem_evidence e JOIN base_mem_claims f ON f.ID = e.CLAIM_ID AND f.STATUS IN ({$in})
             JOIN base_mem_messages m ON m.ID = e.MESSAGE_ID JOIN base_mem_chats c ON c.ID = m.CHAT_ID
             WHERE e.OWNER_USER_ID = ? ORDER BY m.DT DESC",
            array_merge($statuses, [$this->uid])
        )->fetchAll(PDO::FETCH_ASSOC) as $q) {
            $quotes[(int)$q['CLAIM_ID']][] = $q;
        }
        foreach ($rows as $i => $r) {
            $rows[$i]['quotes'] = $quotes[(int)$r['id']] ?? [];
        }
        $order = array_flip(self::TOPICS);
        usort($rows, static fn(array $a, array $b): int => ($order[$a['topic']] ?? 99) <=> ($order[$b['topic']] ?? 99));

        return $rows;
    }

    /** @return array<string,mixed> */
    private function require(int $id): array
    {
        $r = $this->run('SELECT * FROM base_mem_claims WHERE ID = ? AND OWNER_USER_ID = ?', [$id, $this->uid])->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            throw new InvalidArgumentException(t('memory.err.not_found'));
        }

        return $r;
    }

    // ---- proposals --------------------------------------------------------------------------

    private static function hash(string $statement): string
    {
        $terms = array_keys(MemText::terms($statement));
        sort($terms);

        return sha1(implode(' ', $terms));
    }

    /**
     * Adds a proposal or one more quote to the same known fact; a refused fact stays refused.
     *
     * @param array{statement:string,topic:string,source:string,project_id:int,message_id:int,quote:string,dt:int} $f
     * @return bool true = a new proposal
     */
    public function propose(array $f): bool
    {
        $text = mb_substr(trim((string)preg_replace('/\s+/u', ' ', $f['statement'])), 0, 600, 'UTF-8');
        if (mb_strlen($text, 'UTF-8') < 5) {
            return false;
        }
        $hash = self::hash($text);
        // The same words in two ordinary projects are one fact; a project with a separate memory keeps its own.
        $closed = $this->isolated();
        $where = in_array($f['project_id'], $closed, true) ? ' AND PROJECT_ID = ' . $f['project_id'] : ($closed !== [] ? ' AND PROJECT_ID NOT IN (' . implode(',', $closed) . ')' : '');

        return (bool)MemStore::tx(function () use ($f, $text, $hash, $where): bool {
            $id = (int)$this->run('SELECT ID FROM base_mem_claims WHERE OWNER_USER_ID = ? AND HASH = ?' . $where . ' LIMIT 1', [$this->uid, $hash])->fetchColumn();
            $new = $id < 1;
            if ($new) {
                $this->run(
                    "INSERT INTO base_mem_claims (OWNER_USER_ID, PROJECT_ID, TOPIC, STATEMENT, STATUS, SOURCE, HASH, VALID_FROM, DT_CREATE, DT_UPDATE) VALUES (?,?,?,?,'proposed',?,?,?,?,?)",
                    [$this->uid, $f['project_id'], in_array($f['topic'], self::TOPICS, true) ? $f['topic'] : 'other', $text, $f['source'], $hash, $f['dt'], time(), time()]
                );
                $id = (int)Database::pdo()->lastInsertId();
            }
            $this->run('INSERT IGNORE INTO base_mem_evidence (OWNER_USER_ID, CLAIM_ID, MESSAGE_ID, QUOTE, DT_CREATE) VALUES (?,?,?,?,?)', [$this->uid, $id, $f['message_id'], mb_substr($f['quote'], 0, 500, 'UTF-8'), time()]);
            $this->run('UPDATE base_mem_claims SET VALID_FROM = GREATEST(VALID_FROM, ?) WHERE ID = ? AND OWNER_USER_ID = ?', [$f['dt'], $id, $this->uid]);

            return $new;
        });
    }

    /** One of two equal facts stays and gets the quotes of the other. A confirmed fact always stays. @return int the dropped one, 0 = nothing done */
    public function merge(int $keep, int $drop): int
    {
        if ($this->require($drop)['STATUS'] !== 'proposed') {
            [$keep, $drop] = [$drop, $keep];
        }
        if ($keep === $drop || $this->require($drop)['STATUS'] !== 'proposed') {
            return 0;
        }
        MemStore::tx(function () use ($keep, $drop): void {
            $this->run(
                'INSERT IGNORE INTO base_mem_evidence (OWNER_USER_ID, CLAIM_ID, MESSAGE_ID, QUOTE, DT_CREATE) SELECT OWNER_USER_ID, ?, MESSAGE_ID, QUOTE, DT_CREATE FROM base_mem_evidence WHERE CLAIM_ID = ? AND OWNER_USER_ID = ?',
                [$keep, $drop, $this->uid]
            );
            $this->replace($keep, $drop);
        });

        return $drop;
    }

    /** The old fact is kept as history and can be returned by the owner. */
    public function replace(int $by, int $old): void
    {
        $this->require($by);
        $this->run('UPDATE base_mem_claims SET CONFLICT_ID = 0 WHERE CONFLICT_ID = ? AND OWNER_USER_ID = ?', [$old, $this->uid]);
        $this->run("UPDATE base_mem_claims SET STATUS = 'superseded', SUPERSEDED_BY = ?, CONFLICT_ID = 0, VALID_TO = ?, DT_UPDATE = ? WHERE ID = ? AND OWNER_USER_ID = ?", [$by, time(), time(), $old, $this->uid]);
    }

    /** Two facts that cannot both be true: the owner is asked, nothing is decided here. */
    public function conflict(int $a, int $b): void
    {
        $this->require($a);
        $this->require($b);
        if ($a !== $b) {
            $this->run('UPDATE base_mem_claims SET CONFLICT_ID = IF(ID = ?, ?, ?) WHERE ID IN (?, ?) AND OWNER_USER_ID = ?', [$a, $b, $a, $a, $b, $this->uid]);
        }
    }

    /** A pasted summary is kept as an archived chat of notes: facts quote it, search ignores it. @return int chat id */
    public function paste(string $text, int $dt): int
    {
        $parts = MemText::split(trim($text), self::NOTE_CHARS);
        if ($parts === [] || mb_strlen($text, 'UTF-8') > 200000) {
            throw new InvalidArgumentException(t('memory.facts.err.paste'));
        }
        $dt = $dt > 0 ? min($dt, time()) : time();

        return (int)MemStore::tx(function () use ($parts, $dt): int {
            $id = (new MemStore($this->scope))->createChat(t('memory.facts.paste_title', ['date' => date('d.m.Y', $dt)]));
            $this->run('UPDATE base_mem_chats SET ARCHIVED = 1, DT_UPDATE = ? WHERE ID = ? AND OWNER_USER_ID = ?', [$dt, $id, $this->uid]);
            $parent = 0;
            foreach ($parts as $p) {
                $this->run(
                    "INSERT INTO base_mem_messages (OWNER_USER_ID, CHAT_ID, PARENT_ID, EXT_ID, ROLE, KIND, CONTENT, INDEXABLE, DT) VALUES (?,?,?,?,'assistant',?,?,0,?)",
                    [$this->uid, $id, $parent, bin2hex(random_bytes(16)), MemStore::NOTE, $p, $dt]
                );
                $parent = (int)Database::pdo()->lastInsertId();
            }

            return $id;
        });
    }

    // ---- decisions of the owner -------------------------------------------------------------

    /**
     * Accepting one side of a contradiction marks the other one as replaced.
     *
     * @param list<int> $ids
     * @return int changed facts
     */
    public function decide(array $ids, string $status): int
    {
        if (!in_array($status, ['active', 'rejected', 'proposed'], true)) {
            throw new InvalidArgumentException('Unknown status');
        }
        $rows = array_map(fn(int $id): array => $this->require($id), array_values(array_unique($ids)));
        if ($status === 'active') {
            foreach ($rows as $r) {
                if (in_array((int)$r['CONFLICT_ID'], $ids, true)) {
                    throw new InvalidArgumentException(t('memory.facts.err.both', ['text' => mb_substr((string)$r['STATEMENT'], 0, 80, 'UTF-8')]));
                }
            }
        }
        MemStore::tx(function () use ($rows, $status): void {
            foreach ($rows as $r) {
                $id = (int)$r['ID'];
                $other = (int)$r['CONFLICT_ID'];
                $this->run('UPDATE base_mem_claims SET STATUS = ?, SUPERSEDED_BY = 0, CONFLICT_ID = 0, DT_UPDATE = ? WHERE ID = ? AND OWNER_USER_ID = ?', [$status, time(), $id, $this->uid]);
                if ($other > 0) {
                    $this->run(
                        'UPDATE base_mem_claims SET CONFLICT_ID = 0' . ($status === 'active' ? ", STATUS = 'superseded', SUPERSEDED_BY = {$id}, VALID_TO = " . time() : '') . ' WHERE ID = ? AND OWNER_USER_ID = ?',
                        [$other, $this->uid]
                    );
                }
            }
        });

        return count($rows);
    }

    /** The model was wrong about a contradiction: both facts are true. */
    public function acceptBoth(int $id): void
    {
        $other = (int)$this->require($id)['CONFLICT_ID'];
        $this->run('UPDATE base_mem_claims SET CONFLICT_ID = 0 WHERE ID IN (?, ?) AND OWNER_USER_ID = ?', [$id, $other, $this->uid]);
        $this->decide(array_values(array_filter([$id, $other])), 'active');
    }

    /** The owner's own wording is a confirmed fact. $id 0 = a new one. */
    public function save(int $id, string $statement, string $topic): int
    {
        $statement = mb_substr(trim((string)preg_replace('/\s+/u', ' ', $statement)), 0, 600, 'UTF-8');
        if ($statement === '' || !in_array($topic, self::TOPICS, true)) {
            throw new InvalidArgumentException(t('memory.facts.err.empty'));
        }
        if ($id > 0) {
            $this->decide([$id], 'active');
            $this->run('UPDATE base_mem_claims SET STATEMENT = ?, TOPIC = ?, HASH = ? WHERE ID = ? AND OWNER_USER_ID = ?', [$statement, $topic, self::hash($statement), $id, $this->uid]);

            return $id;
        }
        $this->run(
            "INSERT INTO base_mem_claims (OWNER_USER_ID, TOPIC, STATEMENT, STATUS, SOURCE, HASH, VALID_FROM, DT_CREATE, DT_UPDATE) VALUES (?,?,?,'active','manual',?,?,?,?)",
            [$this->uid, $topic, $statement, self::hash($statement), time(), time(), time()]
        );

        return (int)Database::pdo()->lastInsertId();
    }

    /** @param list<int> $ids */
    public function delete(array $ids): void
    {
        foreach ($ids as $id) {
            $this->require($id);
            MemStore::tx(function () use ($id): void {
                $this->run('DELETE FROM base_mem_evidence WHERE CLAIM_ID = ? AND OWNER_USER_ID = ?', [$id, $this->uid]);
                $this->run('UPDATE base_mem_claims SET CONFLICT_ID = 0 WHERE CONFLICT_ID = ? AND OWNER_USER_ID = ?', [$id, $this->uid]);
                $this->run('DELETE FROM base_mem_claims WHERE ID = ? AND OWNER_USER_ID = ?', [$id, $this->uid]);
            });
        }
    }

    // ---- what the assistant is told ---------------------------------------------------------

    /** Confirmed facts may go to external models. Off until the owner turns it on. */
    public function egress(): bool
    {
        return UserPrefsRepository::get($this->uid, self::EGRESS_PREF) === '1';
    }

    public function setEgress(bool $on): void
    {
        UserPrefsRepository::set($this->uid, self::EGRESS_PREF, $on ? '1' : '0');
    }

    /** Name and birth date come from the user card, there is no second copy of them; contacts are not told to a model. */
    public function forContext(int $projectId, string $query, bool $external): string
    {
        if ($external && !$this->egress()) {
            return '';
        }
        $u = UsersRepository::findForEdit($this->uid) ?? [];
        $lines = [];
        foreach (['name' => (string)($u['name'] ?? ''), 'birth date' => UsersRepository::bdayCivilYmd((int)($u['bday'] ?? 0))] as $k => $v) {
            if (trim($v) !== '') {
                $lines[] = '- ' . $k . ': ' . trim($v);
            }
        }
        $closed = $this->isolated();
        $here = in_array($projectId, $closed, true);
        $rows = array_filter($this->list(['active']), static fn(array $r): bool => $here ? (int)$r['project_id'] === $projectId : !in_array((int)$r['project_id'], $closed, true));
        $rows = array_values($rows);
        // Everything fits as a rule; otherwise facts close to the question go first, then the newest.
        $q = MemText::queryTerms($query);
        $score = array_map(static fn(array $r): float => (float)array_sum(array_intersect_key($q, MemText::terms($r['statement']))), $rows);
        $order = array_keys($rows);
        usort($order, static fn(int $a, int $b): int => [$score[$b], $rows[$b]['dt']] <=> [$score[$a], $rows[$a]['dt']]);
        $chars = 0;
        $take = [];
        foreach ($order as $i) {
            $chars += mb_strlen($rows[$i]['statement'], 'UTF-8') + 14;
            if ($chars > self::CONTEXT_CHARS) {
                break;
            }
            $take[$i] = true;
        }
        foreach (array_intersect_key($rows, $take) as $r) {
            $lines[] = '- ' . $r['statement'] . ((int)$r['dt'] > 0 ? ' (' . date('Y-m', (int)$r['dt']) . ')' : '');
        }

        return $lines === [] ? '' : "\n\nFacts about the user, confirmed by the user. Use them when they matter, do not list them without being asked. "
            . "A newer statement of the user in this chat overrides them.\n" . implode("\n", $lines);
    }

    /** @return list<int> projects with a separate memory */
    public function isolated(): array
    {
        return array_values(array_map(static fn(array $p): int => (int)$p['id'], array_filter((new MemStore($this->scope))->projects(), static fn(array $p): bool => !empty($p['isolated']))));
    }
}
