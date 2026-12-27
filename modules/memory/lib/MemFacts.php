<?php
declare(strict_types=1);

/**
 * Facts about the owner: raw material of the overviews. A model collects, places and replaces them by itself; what the owner wrote, confirmed
 * or excluded (OWNER_DT) outweighs the model and gives way only to later words of the owner.
 */
final class MemFacts
{
    public const TOPICS = ['person', 'family', 'home', 'work', 'projects', 'clients', 'tech', 'health', 'food', 'leisure', 'preferences', 'plans', 'other'];
    /** proposed = found by a model and in use, active = the owner's word, rejected = excluded by the owner, superseded = outdated. */
    public const STATUSES = ['proposed', 'active', 'rejected', 'superseded'];
    public const GENERAL = 'general';
    public const PROJECT = 'project';
    /** Found by search only. */
    public const MINOR = 'minor';
    public const PAGE = 50;
    private const LIVE = "STATUS IN ('proposed','active')";
    private const EGRESS_PREF = 'memory.facts_egress';
    private const COLUMNS = 'ID id, PROJECT_ID project_id, PLACE place, WEIGHT weight, OWNER_DT owner_dt, TOPIC topic, STATEMENT statement, STATUS status, SOURCE source, SUPERSEDED_BY superseded_by, CONFLICT_ID conflict_id, VALID_FROM dt, DT_UPDATE dt_update';
    /** Facts close to the question, added to the overviews. */
    private const NEAR = 10;
    private const NEAR_CHARS = 1500;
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

    // ---- reading: always a page or a chosen set, never the whole memory with its quotes -------

    /** @return array<string,int> number of facts by status */
    public function counts(): array
    {
        return array_map('intval', $this->run('SELECT STATUS, COUNT(*) FROM base_mem_claims WHERE OWNER_USER_ID = ? GROUP BY STATUS', [$this->uid])->fetchAll(PDO::FETCH_KEY_PAIR)) + array_fill_keys(self::STATUSES, 0);
    }

    /** @return array<int,int> facts in use by project, 0 = general */
    public function byProject(): array
    {
        return array_map('intval', $this->run("SELECT IF(PLACE = 'project', PROJECT_ID, 0), COUNT(*) FROM base_mem_claims WHERE OWNER_USER_ID = ? AND " . self::LIVE . " AND PLACE IN ('general','project') GROUP BY 1", [$this->uid])->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * One page of facts without quotes, newest first.
     *
     * @param array{ids?:list<int>,project?:?int,q?:string,old?:bool,offset?:int,limit?:int} $f project null = all, 0 = general
     * @return array{facts:list<array<string,mixed>>,more:bool}
     */
    public function find(array $f): array
    {
        $where = 'OWNER_USER_ID = ?';
        $args = [$this->uid];
        if (isset($f['ids'])) {
            $where .= ' AND ID IN (' . (implode(',', array_map('intval', $f['ids'])) ?: '0') . ')';
        } else {
            $where .= ' AND ' . (!empty($f['old']) ? "STATUS IN ('superseded','rejected')" : self::LIVE);
        }
        if (isset($f['project'])) {
            $where .= (int)$f['project'] > 0 ? ' AND PROJECT_ID = ' . (int)$f['project'] : " AND PLACE = 'general'";
        }
        $q = trim((string)($f['q'] ?? ''));
        if ($q !== '') {
            // Every word of the search in any of its forms, or the text as it was typed.
            $words = [];
            foreach (MemText::words($q) as $w) {
                $words[] = '(' . implode(' OR ', array_fill(0, count(MemText::lemmas($w)), 'WORDS LIKE ?')) . ')';
                foreach (MemText::lemmas($w) as $l) {
                    $args[] = '% ' . addcslashes($l, '%_\\') . ' %';
                }
            }
            $where .= ' AND (' . ($words !== [] ? implode(' AND ', $words) . ' OR ' : '') . 'STATEMENT LIKE ?)';
            $args[] = '%' . addcslashes($q, '%_\\') . '%';
        }
        $limit = max(1, min(200, (int)($f['limit'] ?? self::PAGE)));
        $rows = $this->run(
            'SELECT ' . self::COLUMNS . " FROM base_mem_claims WHERE {$where} ORDER BY VALID_FROM DESC, ID DESC LIMIT " . ($limit + 1) . ' OFFSET ' . max(0, (int)($f['offset'] ?? 0)),
            $args
        )->fetchAll(PDO::FETCH_ASSOC);

        return ['facts' => array_slice($rows, 0, $limit), 'more' => count($rows) > $limit];
    }

    /**
     * Facts in use for a step of the refresh: nothing but the columns it needs.
     *
     * @param string $where condition without user input
     * @return array<int,array<string,mixed>> by id
     */
    public function pick(string $where, string $order = 'ID', int $limit = 5000): array
    {
        return array_column($this->run('SELECT ' . self::COLUMNS . ' FROM base_mem_claims WHERE OWNER_USER_ID = ? AND ' . self::LIVE . " AND {$where} ORDER BY {$order} LIMIT {$limit}", [$this->uid])->fetchAll(PDO::FETCH_ASSOC), null, 'id');
    }

    /** Words of the owner a fact was taken from. @return list<array<string,mixed>> */
    public function quotes(int $id): array
    {
        $this->require($id);

        return $this->run(
            'SELECT e.QUOTE quote, m.CHAT_ID chat_id, m.DT dt, c.TITLE title FROM base_mem_evidence e JOIN base_mem_messages m ON m.ID = e.MESSAGE_ID JOIN base_mem_chats c ON c.ID = m.CHAT_ID
             WHERE e.CLAIM_ID = ? AND e.OWNER_USER_ID = ? ORDER BY m.DT DESC LIMIT 10',
            [$id, $this->uid]
        )->fetchAll(PDO::FETCH_ASSOC);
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

    // ---- what a model finds -----------------------------------------------------------------

    private static function hash(string $statement): string
    {
        $terms = array_keys(MemText::terms($statement));
        sort($terms);

        return sha1(implode(' ', $terms));
    }

    private static function lemmas(string $statement): string
    {
        return ' ' . implode(' ', array_keys(MemText::terms($statement))) . ' ';
    }

    /** Fills the search words of facts written before they existed. @return int filled rows */
    public function index(): int
    {
        $rows = $this->run('SELECT ID, STATEMENT FROM base_mem_claims WHERE OWNER_USER_ID = ? AND WORDS IS NULL LIMIT 3000', [$this->uid])->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($rows as $id => $text) {
            $this->run('UPDATE base_mem_claims SET WORDS = ? WHERE ID = ? AND OWNER_USER_ID = ?', [self::lemmas((string)$text), $id, $this->uid]);
        }

        return count($rows);
    }

    /**
     * Adds a fact or one more quote to the same known one; an excluded fact stays excluded.
     *
     * @param array{statement:string,topic:string,source:string,project_id:int,message_id:int,quote:string,dt:int} $f
     * @return bool true = a new fact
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
        $where = in_array($f['project_id'], $closed, true) ? ' AND PROJECT_ID = ' . $f['project_id'] : self::outside($closed);

        return (bool)MemStore::tx(function () use ($f, $text, $hash, $where): bool {
            $id = (int)$this->run('SELECT ID FROM base_mem_claims WHERE OWNER_USER_ID = ? AND HASH = ?' . $where . ' LIMIT 1', [$this->uid, $hash])->fetchColumn();
            $new = $id < 1;
            if ($new) {
                $this->run(
                    "INSERT INTO base_mem_claims (OWNER_USER_ID, PROJECT_ID, TOPIC, STATEMENT, WORDS, STATUS, SOURCE, HASH, VALID_FROM, DT_CREATE, DT_UPDATE) VALUES (?,?,?,?,?,'proposed',?,?,?,?,?)",
                    [$this->uid, $f['project_id'], in_array($f['topic'], self::TOPICS, true) ? $f['topic'] : 'other', $text, self::lemmas($text), $f['source'], $hash, $f['dt'], time(), time()]
                );
                $id = (int)Database::pdo()->lastInsertId();
            }
            $this->run('INSERT IGNORE INTO base_mem_evidence (OWNER_USER_ID, CLAIM_ID, MESSAGE_ID, QUOTE, DT_CREATE) VALUES (?,?,?,?,?)', [$this->uid, $id, $f['message_id'], mb_substr($f['quote'], 0, 500, 'UTF-8'), time()]);
            $this->run('UPDATE base_mem_claims SET VALID_FROM = GREATEST(VALID_FROM, ?) WHERE ID = ? AND OWNER_USER_ID = ?', [$f['dt'], $id, $this->uid]);

            return $new;
        });
    }

    /** Where a fact belongs. General facts leave the project of their chat, trifles stay where they were said. */
    public function place(int $id, string $place, int $projectId, int $weight): void
    {
        $f = $this->require($id);
        $pid = $place === self::GENERAL ? 0 : ($place === self::PROJECT ? $projectId : (int)$f['PROJECT_ID']);
        $this->run('UPDATE base_mem_claims SET PLACE = ?, PROJECT_ID = ?, WEIGHT = ? WHERE ID = ? AND OWNER_USER_ID = ?', [$place, $pid, max(1, min(5, $weight)), $id, $this->uid]);
    }

    /** @param list<int> $ids compared with similar facts */
    public function checked(array $ids): void
    {
        if ($ids !== []) {
            $this->run('UPDATE base_mem_claims SET CHECKED = 1 WHERE OWNER_USER_ID = ? AND ID IN (' . implode(',', array_map('intval', $ids)) . ')', [$this->uid]);
        }
    }

    /** A project got a separate memory: facts said in its chats return to it from the common memory. */
    public function enclose(): void
    {
        foreach ($this->isolated() as $pid) {
            $this->run(
                "UPDATE base_mem_claims f JOIN base_mem_evidence e ON e.CLAIM_ID = f.ID JOIN base_mem_messages m ON m.ID = e.MESSAGE_ID JOIN base_mem_chats c ON c.ID = m.CHAT_ID
                 SET f.PROJECT_ID = c.PROJECT_ID, f.PLACE = 'project', f.DT_UPDATE = ? WHERE f.OWNER_USER_ID = ? AND c.PROJECT_ID = ? AND f.PROJECT_ID <> c.PROJECT_ID",
                [time(), $this->uid, $pid]
            );
        }
    }

    /** One of two equal facts stays and gets the quotes of the other. The owner's word always stays. @return int the dropped one, 0 = nothing done */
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

    /**
     * A later fact outdates an earlier one, which is kept as history.
     *
     * @param array<string,mixed> $new @param array<string,mixed> $old rows of pick()
     */
    public static function outdates(array $new, array $old): bool
    {
        // The word of the owner gives way only to what the owner said or wrote after it.
        return (int)$old['owner_dt'] > 0
            ? max((int)$new['owner_dt'], $new['source'] === 'chat' ? (int)$new['dt'] : 0) > (int)$old['owner_dt']
            : (int)$new['owner_dt'] > 0 || (int)$new['dt'] > (int)$old['dt'];
    }

    public function replace(int $by, int $old): void
    {
        $this->require($by);
        $this->run('UPDATE base_mem_claims SET CONFLICT_ID = 0 WHERE CONFLICT_ID = ? AND OWNER_USER_ID = ?', [$old, $this->uid]);
        $this->run("UPDATE base_mem_claims SET STATUS = 'superseded', SUPERSEDED_BY = ?, CONFLICT_ID = 0, VALID_TO = ?, DT_UPDATE = ? WHERE ID = ? AND OWNER_USER_ID = ?", [$by, time(), time(), $old, $this->uid]);
    }

    /** Two facts that cannot both be true and the dates do not help: the overview says that it is unclear. */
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

    // ---- corrections by the owner -----------------------------------------------------------

    /** @param list<int> $ids @return int changed facts */
    public function exclude(array $ids): int
    {
        return $this->mark($ids, 'rejected');
    }

    /** An excluded or outdated fact is true after all. @param list<int> $ids */
    public function restore(array $ids): int
    {
        return $this->mark($ids, 'active');
    }

    /** @param list<int> $ids */
    private function mark(array $ids, string $status): int
    {
        $ids = array_values(array_unique($ids));
        array_map(fn(int $id): array => $this->require($id), $ids);
        MemStore::tx(function () use ($ids, $status): void {
            foreach ($ids as $id) {
                $this->run('UPDATE base_mem_claims SET CONFLICT_ID = 0 WHERE CONFLICT_ID = ? AND OWNER_USER_ID = ?', [$id, $this->uid]);
                $this->run('UPDATE base_mem_claims SET STATUS = ?, SUPERSEDED_BY = 0, CONFLICT_ID = 0, OWNER_DT = ?, DT_UPDATE = ? WHERE ID = ? AND OWNER_USER_ID = ?', [$status, time(), time(), $id, $this->uid]);
            }
        });

        return count($ids);
    }

    /**
     * The owner's own wording. The next refresh compares it with the rest and rebuilds the overview.
     *
     * @param int $id 0 = a new fact
     * @param int|null $projectId 0 = general, null = leave where it is
     */
    public function save(int $id, string $statement, string $topic, ?int $projectId = null): int
    {
        $statement = mb_substr(trim((string)preg_replace('/\s+/u', ' ', $statement)), 0, 600, 'UTF-8');
        if ($statement === '' || !in_array($topic, self::TOPICS, true)) {
            throw new InvalidArgumentException(t('memory.facts.err.empty'));
        }
        if ((int)$projectId > 0 && (new MemStore($this->scope))->project((int)$projectId) === null) {
            throw new InvalidArgumentException(t('memory.err.not_found'));
        }

        return (int)MemStore::tx(function () use ($id, $statement, $topic, $projectId): int {
            if ($id < 1) {
                $this->run(
                    "INSERT INTO base_mem_claims (OWNER_USER_ID, PLACE, WEIGHT, TOPIC, STATEMENT, STATUS, SOURCE, VALID_FROM, DT_CREATE) VALUES (?,'general',5,?,?,'active','manual',?,?)",
                    [$this->uid, $topic, $statement, time(), time()]
                );
                $id = (int)Database::pdo()->lastInsertId();
            }
            $this->mark([$id], 'active');
            $this->run('UPDATE base_mem_claims SET STATEMENT = ?, WORDS = ?, TOPIC = ?, HASH = ?, CHECKED = 0, WEIGHT = 5, VALID_FROM = ? WHERE ID = ? AND OWNER_USER_ID = ?', [$statement, self::lemmas($statement), $topic, self::hash($statement), time(), $id, $this->uid]);
            if ($projectId !== null) {
                $this->run('UPDATE base_mem_claims SET PROJECT_ID = ?, PLACE = ? WHERE ID = ? AND OWNER_USER_ID = ?', [$projectId, $projectId > 0 ? self::PROJECT : self::GENERAL, $id, $this->uid]);
            }

            return $id;
        });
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

    /** The memory may go to external models. Off until the owner turns it on. */
    public function egress(): bool
    {
        return UserPrefsRepository::get($this->uid, self::EGRESS_PREF) === '1';
    }

    public function setEgress(bool $on): void
    {
        UserPrefsRepository::set($this->uid, self::EGRESS_PREF, $on ? '1' : '0');
    }

    /**
     * Overviews, what the owner has added since they were built, and a few facts close to the question.
     * Name and birth date come from the user card, there is no second copy of them; contacts are not told to a model.
     */
    public function forContext(int $projectId, string $query, bool $external): string
    {
        if ($external && !$this->egress()) {
            return '';
        }
        $u = UsersRepository::findForEdit($this->uid) ?? [];
        $s = '';
        foreach (['name' => (string)($u['name'] ?? ''), 'birth date' => UsersRepository::bdayCivilYmd((int)($u['bday'] ?? 0))] as $k => $v) {
            $s .= trim($v) !== '' ? "\n- " . $k . ': ' . trim($v) : '';
        }
        $closed = $this->isolated();
        $here = in_array($projectId, $closed, true);
        $o = new MemOverview($this->scope);
        $built = 0;
        foreach ($here ? [$projectId] : array_unique([0, $projectId]) as $pid) {
            $text = $o->text($pid);
            if ($text !== '') {
                $built = max($built, $o->current($pid)['dt'] ?? 0);
                $s .= "\n\n" . ($pid === 0 ? 'About the user' : 'About this project') . ":\n" . $text;
            }
        }
        $facts = $this->near($query, $here ? ' AND PROJECT_ID = ' . $projectId : self::outside($closed), $built);
        if ($facts !== []) {
            $s .= "\n\nSingle facts, * = written by the user and stronger than the rest:";
            foreach ($facts as $f) {
                $s .= "\n- " . ((int)$f['owner_dt'] > 0 ? '* ' : '') . $f['statement'] . ((int)$f['dt'] > 0 ? ' (' . date('Y-m', (int)$f['dt']) . ')' : '');
            }
        }

        return $s === '' ? '' : "\n\nWhat you remember about the user. Use it when it matters, do not list it without being asked. "
            . "Newer words of the user in this chat override it. When it says that something is unclear and the talk is about it, ask.\n" . ltrim($s, "\n");
    }

    /**
     * Facts with words of the question, chosen by MySQL, and corrections the overview does not know yet; without an overview the weightiest facts instead.
     *
     * @return list<array<string,mixed>>
     */
    private function near(string $query, string $where, int $built): array
    {
        $rows = [];
        $q = MemText::queryTerms($query);
        arsort($q);
        $q = array_slice($q, 0, 12, true);
        if ($q !== []) {
            $hit = implode(' + ', array_fill(0, count($q), '(WORDS LIKE ?)'));
            $args = array_map(static fn($w): string => '% ' . addcslashes((string)$w, '%_\\') . ' %', array_keys($q));
            $rows = $this->run('SELECT ' . self::COLUMNS . ", WORDS words FROM base_mem_claims WHERE OWNER_USER_ID = ? AND " . self::LIVE . $where . " AND ({$hit}) > 0 ORDER BY ({$hit}) DESC, WEIGHT DESC, VALID_FROM DESC LIMIT 60", array_merge([$this->uid], $args, $args))->fetchAll(PDO::FETCH_ASSOC);
            $score = [];
            foreach ($rows as $i => $r) {
                $score[$i] = array_sum(array_filter($q, static fn($w): bool => strpos((string)$r['words'], ' ' . $w . ' ') !== false, ARRAY_FILTER_USE_KEY)) * (1 + (int)$r['weight'] / 10);
            }
            arsort($score);
            $rows = array_map(static fn(int $i): array => $rows[$i], array_slice(array_keys($score), 0, self::NEAR));
        }
        $first = $built > 0
            ? $this->pick("STATUS = 'active' AND OWNER_DT > {$built}{$where}", 'OWNER_DT DESC', 10)
            : $this->pick("PLACE <> 'minor'{$where}", "STATUS = 'active' DESC, WEIGHT DESC, VALID_FROM DESC", 40);
        $out = [];
        $left = self::NEAR_CHARS + ($built > 0 ? 0 : 3000);
        foreach (array_merge($first, $rows) as $r) {
            $left -= mb_strlen((string)$r['statement'], 'UTF-8') + 14;
            if ($left < 0) {
                break;
            }
            $out[(int)$r['id']] = $r;
        }

        return array_values($out);
    }

    /** @param list<int> $closed */
    private static function outside(array $closed): string
    {
        return $closed !== [] ? ' AND PROJECT_ID NOT IN (' . implode(',', $closed) . ')' : '';
    }

    /** @return list<int> projects with a separate memory */
    public function isolated(): array
    {
        return array_values(array_map(static fn(array $p): int => (int)$p['id'], array_filter((new MemStore($this->scope))->projects(), static fn(array $p): bool => !empty($p['isolated']))));
    }
}
