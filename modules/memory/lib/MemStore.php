<?php
declare(strict_types=1);

/** Chats, messages and their search index. Every statement is bound to the scope owner. */
final class MemStore
{
    /** KIND of messages with a special meaning: lines of a group chat without authors, and texts kept as a source for facts. */
    public const GROUP = 'group';
    public const NOTE = 'note';
    /** Size of the USAGE_JSON column. */
    public const USAGE_BYTES = 255;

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

    private static function clip(string $s, int $max): string
    {
        return mb_substr(trim((string)preg_replace('/\s+/u', ' ', $s)), 0, $max, 'UTF-8');
    }

    /** Runs $fn in a transaction; joins an outer one when present. @return mixed */
    public static function tx(callable $fn)
    {
        $pdo = Database::pdo();
        if ($pdo->inTransaction()) {
            return $fn();
        }
        $pdo->beginTransaction();
        try {
            $r = $fn();
            $pdo->commit();

            return $r;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    // ---- projects (records live in the `projects` module) -----------------------------------

    /** Projects the owner may keep chats in: own personal ones and shared ones he takes part in. @return list<array<string,mixed>> */
    public function projects(): array
    {
        $counts = $this->run('SELECT PROJECT_ID, COUNT(*) FROM base_mem_chats WHERE OWNER_USER_ID = ? AND ARCHIVED = 0 GROUP BY PROJECT_ID', [$this->uid])->fetchAll(PDO::FETCH_KEY_PAIR);

        return array_map(
            static fn(array $p): array => self::projectRow($p) + ['chats' => (int)($counts[$p['ID']] ?? 0)],
            ProjectsRepository::listProjects(['status' => 'active', 'limit' => 200], $this->uid, false)['rows']
        );
    }

    /** @return array<string,mixed>|null */
    public function project(int $id): ?array
    {
        $p = ProjectsRepository::find($id);

        return $p !== null && ProjectsRepository::canUserAccess($p, $this->uid, false) ? self::projectRow($p) : null;
    }

    /** A project named by a person or a model. @return int 0 = no name given */
    public function projectByName(string $name): int
    {
        if (trim($name) === '') {
            return 0;
        }
        foreach ($this->projects() as $p) {
            if (MemSync::plain((string)$p['name']) === MemSync::plain($name)) {
                return (int)$p['id'];
            }
        }
        throw new InvalidArgumentException(t('memory.sync.err.project', ['name' => $name]));
    }

    /** @param array<string,mixed> $p @return array<string,mixed> */
    private static function projectRow(array $p): array
    {
        return [
            'id' => (int)$p['ID'],
            'name' => (string)$p['NAME'],
            'personal' => ProjectsRepository::isPersonal($p),
            'instructions' => (string)($p['INSTRUCTIONS'] ?? ''),
            'isolated' => (int)$p['MEMORY_ISOLATED'],
        ];
    }

    /** Creates or edits a personal project; shared ones are edited on /projects under its own permissions. */
    public function saveProject(int $id, string $name, string $instructions, bool $isolated): int
    {
        $data = ['name' => $name, 'instructions' => $instructions, 'memory_isolated' => $isolated];
        if ($id < 1) {
            return ProjectsRepository::create($data + ['personal' => true], $this->uid);
        }
        $p = $this->project($id);
        if ($p === null || !$p['personal']) {
            throw new InvalidArgumentException(t('memory.err.not_found'));
        }
        ProjectsRepository::update($id, $data, $this->uid);
        if ($isolated) {
            (new MemFacts($this->scope))->enclose();
        }

        return $id;
    }

    /** Removes the folder and its own files: its chats return to the common list. */
    public function deleteProject(int $id): void
    {
        $files = new MemFiles($this->scope);
        $ids = $files->idsOf(MemFiles::PROJECT, $id);
        self::tx(function () use ($id): void {
            ProjectsRepository::deletePersonal($id, $this->uid);
            $this->run('UPDATE base_mem_chats SET PROJECT_ID = 0 WHERE PROJECT_ID = ? AND OWNER_USER_ID = ?', [$id, $this->uid]);
            // The next refresh finds a new place for its facts.
            $this->run("UPDATE base_mem_claims SET PROJECT_ID = 0, PLACE = '' WHERE PROJECT_ID = ? AND OWNER_USER_ID = ?", [$id, $this->uid]);
            $this->run('DELETE FROM base_mem_overviews WHERE PROJECT_ID = ? AND OWNER_USER_ID = ?', [$id, $this->uid]);
        });
        $files->delete($ids);
    }

    // ---- chats ----------------------------------------------------------------------------

    /**
     * @param array{project_id?:int,archived?:bool,q?:string,limit?:int,offset?:int} $f
     * @return list<array<string,mixed>>
     */
    public function chats(array $f = []): array
    {
        $w = 'OWNER_USER_ID = ? AND ARCHIVED = ?';
        $a = [$this->uid, !empty($f['archived']) ? 1 : 0];
        if (isset($f['project_id'])) {
            $w .= ' AND PROJECT_ID = ?';
            $a[] = (int)$f['project_id'];
        }
        if (isset($f['pinned'])) {
            $w .= ' AND PINNED = ?';
            $a[] = $f['pinned'] ? 1 : 0;
        }
        if (trim((string)($f['q'] ?? '')) !== '') {
            $w .= ' AND TITLE LIKE ?';
            $a[] = '%' . addcslashes(trim((string)$f['q']), '%_\\') . '%';
        }
        $limit = max(1, min(500, (int)($f['limit'] ?? 100)));
        $offset = max(0, (int)($f['offset'] ?? 0));

        return $this->run(
            "SELECT ID id, PROJECT_ID project_id, SOURCE source, TITLE title, ARCHIVED archived, PINNED pinned, EGRESS_ALLOWED egress_allowed,
                    PROFILE profile, DT_CREATE dt_create, DT_UPDATE dt_update
             FROM base_mem_chats WHERE {$w} ORDER BY PINNED DESC, DT_UPDATE DESC, ID DESC LIMIT {$limit} OFFSET {$offset}",
            $a
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed>|null */
    public function chat(int $id): ?array
    {
        $r = $this->run(
            'SELECT ID id, PROJECT_ID project_id, SOURCE source, EXT_ID ext_id, TITLE title, CUR_MESSAGE_ID cur_message_id, PROFILE profile,
                    ARCHIVED archived, PINNED pinned, EGRESS_ALLOWED egress_allowed, SRC_HASH src_hash, DT_CREATE dt_create, DT_UPDATE dt_update
             FROM base_mem_chats WHERE ID = ? AND OWNER_USER_ID = ?',
            [$id, $this->uid]
        )->fetch(PDO::FETCH_ASSOC);

        return $r ?: null;
    }

    /** @return array<string,mixed> */
    public function requireChat(int $id): array
    {
        $c = $this->chat($id);
        if ($c === null) {
            // Same answer for a foreign and a missing chat: existence is not disclosed.
            throw new InvalidArgumentException(t('memory.err.not_found'));
        }

        return $c;
    }

    public function createChat(string $title, int $projectId = 0, bool $egressAllowed = false): int
    {
        $this->assertProject($projectId);
        $this->run(
            "INSERT INTO base_mem_chats (OWNER_USER_ID, PROJECT_ID, SOURCE, EXT_ID, TITLE, EGRESS_ALLOWED, DT_CREATE, DT_UPDATE) VALUES (?,?,'freesaas',?,?,?,?,?)",
            [$this->uid, $projectId, bin2hex(random_bytes(16)), self::clip($title, 255), $egressAllowed ? 1 : 0, time(), time()]
        );

        return (int)Database::pdo()->lastInsertId();
    }

    /** @param array{title?:string,project_id?:int,archived?:bool,pinned?:bool,egress_allowed?:bool,profile?:string} $patch */
    public function updateChat(int $id, array $patch): void
    {
        $this->requireChat($id);
        $set = [];
        $a = [];
        if (isset($patch['title'])) {
            $title = self::clip((string)$patch['title'], 255);
            if ($title === '') {
                throw new InvalidArgumentException(t('memory.err.name_required'));
            }
            $set[] = 'TITLE = ?';
            $a[] = $title;
        }
        if (isset($patch['project_id'])) {
            $this->assertProject((int)$patch['project_id']);
            $set[] = 'PROJECT_ID = ?';
            $a[] = (int)$patch['project_id'];
        }
        if (!empty($patch['archived'])) {
            $patch['pinned'] = false;
        }
        foreach (['archived' => 'ARCHIVED', 'pinned' => 'PINNED', 'egress_allowed' => 'EGRESS_ALLOWED'] as $k => $col) {
            if (isset($patch[$k])) {
                $set[] = $col . ' = ?';
                $a[] = $patch[$k] ? 1 : 0;
            }
        }
        if (isset($patch['profile'])) {
            $set[] = 'PROFILE = ?';
            $a[] = substr((string)$patch['profile'], 0, 64);
        }
        if ($set !== []) {
            $this->run('UPDATE base_mem_chats SET ' . implode(', ', $set) . ' WHERE ID = ? AND OWNER_USER_ID = ?', array_merge($a, [$id, $this->uid]));
        }
    }

    /** Permission for external models in every chat written here. Imported archives keep their own per-chat permission. */
    public function allowEgressAll(bool $allowed): void
    {
        $this->run("UPDATE base_mem_chats SET EGRESS_ALLOWED = ? WHERE OWNER_USER_ID = ? AND SOURCE <> 'chatgpt'", [$allowed ? 1 : 0, $this->uid]);
    }

    /** Permission for external models in imported chats: all of them or one project. @return int changed chats */
    public function allowEgressImported(bool $allowed, int $projectId = 0): int
    {
        $this->assertProject($projectId);

        return $this->run(
            "UPDATE base_mem_chats SET EGRESS_ALLOWED = ? WHERE OWNER_USER_ID = ? AND SOURCE = 'chatgpt'" . ($projectId > 0 ? ' AND PROJECT_ID = ' . $projectId : ''),
            [$allowed ? 1 : 0, $this->uid]
        )->rowCount();
    }

    /** Imported chats by project. @return array<int,array{chats:int,open:int}> */
    public function importedByProject(): array
    {
        $out = [];
        foreach ($this->run("SELECT PROJECT_ID, COUNT(*) n, SUM(EGRESS_ALLOWED) o FROM base_mem_chats WHERE OWNER_USER_ID = ? AND SOURCE = 'chatgpt' GROUP BY PROJECT_ID", [$this->uid])->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['PROJECT_ID']] = ['chats' => (int)$r['n'], 'open' => (int)$r['o']];
        }

        return $out;
    }

    private function assertProject(int $projectId): void
    {
        if ($projectId > 0 && $this->project($projectId) === null) {
            throw new InvalidArgumentException(t('memory.err.not_found'));
        }
    }

    /** Hard delete with every derived row. Claims left without any evidence are deleted too. */
    public function deleteChat(int $id): void
    {
        $this->requireChat($id);
        $files = new MemFiles($this->scope);
        $ids = $files->idsOfChat($id);
        self::tx(function () use ($id): void {
            $claims = $this->run(
                'SELECT DISTINCT e.CLAIM_ID FROM base_mem_evidence e JOIN base_mem_messages m ON m.ID = e.MESSAGE_ID WHERE m.CHAT_ID = ? AND e.OWNER_USER_ID = ?',
                [$id, $this->uid]
            )->fetchAll(PDO::FETCH_COLUMN);
            $this->run('DELETE e FROM base_mem_evidence e JOIN base_mem_messages m ON m.ID = e.MESSAGE_ID WHERE m.CHAT_ID = ? AND e.OWNER_USER_ID = ?', [$id, $this->uid]);
            foreach ($claims as $cid) {
                $this->run('DELETE FROM base_mem_claims WHERE ID = ? AND OWNER_USER_ID = ? AND NOT EXISTS (SELECT 1 FROM base_mem_evidence e WHERE e.CLAIM_ID = ?)', [$cid, $this->uid, $cid]);
            }
            $this->run('DELETE t FROM base_mem_terms t JOIN base_mem_chunks k ON k.ID = t.CHUNK_ID WHERE k.CHAT_ID = ? AND k.OWNER_USER_ID = ?', [$id, $this->uid]);
            $this->run('DELETE v FROM base_mem_vectors v JOIN base_mem_chunks k ON k.ID = v.CHUNK_ID WHERE k.CHAT_ID = ? AND k.OWNER_USER_ID = ?', [$id, $this->uid]);
            foreach (['base_mem_chunks', 'base_mem_messages', 'base_mem_context_log'] as $t) {
                $this->run("DELETE FROM {$t} WHERE CHAT_ID = ? AND OWNER_USER_ID = ?", [$id, $this->uid]);
            }
            $this->run('DELETE FROM base_mem_chats WHERE ID = ? AND OWNER_USER_ID = ?', [$id, $this->uid]);
        });
        $files->delete($ids);
    }

    // ---- messages -------------------------------------------------------------------------

    /** @return list<array<string,mixed>> messages of the current branch, oldest first */
    public function messages(int $chatId, bool $allBranches = false): array
    {
        return $this->run(
            'SELECT ID id, PARENT_ID parent_id, EXT_ID ext_id, ROLE role, KIND kind, CONTENT content, MODEL model, USAGE_JSON usage_json, BLOCKS_JSON blocks_json, ACTIVE active, INDEXABLE indexable, SRC_HASH src_hash, DT dt
             FROM base_mem_messages WHERE CHAT_ID = ? AND OWNER_USER_ID = ?' . ($allBranches ? '' : ' AND ACTIVE = 1') . ' ORDER BY ID',
            [$chatId, $this->uid]
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Searchable messages of the current branch next to one of them, without it. @return list<array<string,mixed>> */
    public function near(int $chatId, int $messageId, int $window): array
    {
        $sql = "SELECT ID message_id, CHAT_ID chat_id, ROLE role, CONTENT body, DT dt FROM base_mem_messages
                WHERE CHAT_ID = ? AND OWNER_USER_ID = ? AND ACTIVE = 1 AND INDEXABLE = 1 AND ROLE IN ('user','assistant') AND ID ";
        $out = [];
        foreach (['< ? ORDER BY ID DESC', '> ? ORDER BY ID'] as $side) {
            $out = array_merge($out, $this->run($sql . $side . ' LIMIT ' . max(1, $window), [$chatId, $this->uid, $messageId])->fetchAll(PDO::FETCH_ASSOC));
        }

        return $out;
    }

    /** @return array<string,mixed>|null */
    public function message(int $id): ?array
    {
        $r = $this->run(
            'SELECT m.ID id, m.CHAT_ID chat_id, m.PARENT_ID parent_id, m.ROLE role, m.CONTENT content, m.ACTIVE active, m.DT dt, c.TITLE chat_title
             FROM base_mem_messages m JOIN base_mem_chats c ON c.ID = m.CHAT_ID AND c.OWNER_USER_ID = m.OWNER_USER_ID
             WHERE m.ID = ? AND m.OWNER_USER_ID = ?',
            [$id, $this->uid]
        )->fetch(PDO::FETCH_ASSOC);

        return $r ?: null;
    }

    /**
     * Appends a message to the chat and makes its branch current.
     *
     * @param int|null $parentId null = continue the current branch; another message = start a branch there
     * @param array<string,mixed> $usage time and tokens spent on an answer
     * @param list<array<string,mixed>> $blocks charts shown with an answer
     */
    public function addMessage(int $chatId, string $role, string $content, string $model = '', ?int $parentId = null, array $usage = [], array $blocks = []): int
    {
        if (!in_array($role, ['user', 'assistant', 'system'], true)) {
            throw new InvalidArgumentException('Unknown role');
        }
        $chat = $this->requireChat($chatId);
        $parent = $parentId ?? (int)$chat['cur_message_id'];
        if ($parent > 0) {
            $p = $this->message($parent);
            if ($p === null || (int)$p['chat_id'] !== $chatId) {
                throw new InvalidArgumentException(t('memory.err.not_found'));
            }
        }

        return (int)self::tx(function () use ($chatId, $role, $content, $model, $parent, $chat, $usage, $blocks): int {
            $this->run(
                'INSERT INTO base_mem_messages (OWNER_USER_ID, CHAT_ID, PARENT_ID, EXT_ID, ROLE, CONTENT, MODEL, USAGE_JSON, BLOCKS_JSON, INDEXABLE, DT) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                [$this->uid, $chatId, $parent, bin2hex(random_bytes(16)), $role, $content, mb_substr($model, 0, 80), $usage === [] ? '' : (string)json_encode($usage), $blocks === [] ? null : (string)json_encode($blocks, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $role === 'system' ? 0 : 1, time()]
            );
            $id = (int)Database::pdo()->lastInsertId();
            $this->run('UPDATE base_mem_chats SET CUR_MESSAGE_ID = ?, DT_UPDATE = ? WHERE ID = ? AND OWNER_USER_ID = ?', [$id, time(), $chatId, $this->uid]);
            if ($parent !== (int)$chat['cur_message_id']) {
                $this->activateBranch($chatId, $id);
            }
            if ($role !== 'system') {
                $this->indexMessage($id, $chatId, $role, $content, time(), true);
            }

            return $id;
        });
    }

    /** Groups of tools used by the latest answers of a chat (`tools` in USAGE_JSON). @return list<string> */
    public function usedTools(int $chatId, int $answers = 8): array
    {
        $out = [];
        foreach ($this->run(
            "SELECT USAGE_JSON FROM base_mem_messages WHERE CHAT_ID = ? AND OWNER_USER_ID = ? AND ROLE = 'assistant' AND ACTIVE = 1 AND USAGE_JSON <> '' ORDER BY ID DESC LIMIT " . max(1, $answers),
            [$chatId, $this->uid]
        )->fetchAll(PDO::FETCH_COLUMN) as $json) {
            foreach ((array)(((array)json_decode((string)$json, true))['tools'] ?? []) as $t) {
                $out[(string)$t] = true;
            }
        }

        return array_keys($out);
    }

    /** Marks the path root..leaf as current; other branches stay stored but leave default search. */
    public function activateBranch(int $chatId, int $leafId): void
    {
        $parents = $this->run(
            'SELECT ID, PARENT_ID FROM base_mem_messages WHERE CHAT_ID = ? AND OWNER_USER_ID = ?',
            [$chatId, $this->uid]
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        $path = [];
        for ($id = $leafId; $id > 0 && isset($parents[$id]) && !isset($path[$id]); $id = (int)$parents[$id]) {
            $path[$id] = $id;
        }
        if ($path === []) {
            throw new InvalidArgumentException(t('memory.err.not_found'));
        }
        $in = implode(',', $path);
        $this->run("UPDATE base_mem_messages SET ACTIVE = (ID IN ({$in})) WHERE CHAT_ID = ? AND OWNER_USER_ID = ?", [$chatId, $this->uid]);
        $this->run("UPDATE base_mem_chunks SET ACTIVE = (MESSAGE_ID IN ({$in})) WHERE CHAT_ID = ? AND OWNER_USER_ID = ?", [$chatId, $this->uid]);
        $this->run('UPDATE base_mem_chats SET CUR_MESSAGE_ID = ? WHERE ID = ? AND OWNER_USER_ID = ?', [$leafId, $chatId, $this->uid]);
    }

    /** Shows another version of a message: its newest continuation becomes the current branch. */
    public function switchBranch(int $chatId, int $messageId): void
    {
        $this->requireChat($chatId);
        $children = [];
        $known = false;
        foreach ($this->messages($chatId, true) as $m) {
            $children[(int)$m['parent_id']][] = (int)$m['id'];
            $known = $known || (int)$m['id'] === $messageId;
        }
        if (!$known) {
            throw new InvalidArgumentException(t('memory.err.not_found'));
        }
        $seen = [];
        for ($leaf = $messageId; isset($children[$leaf]) && !isset($seen[$leaf]); $leaf = max($children[$leaf])) {
            $seen[$leaf] = true;
        }
        self::tx(function () use ($chatId, $leaf): void {
            $this->activateBranch($chatId, $leaf);
        });
    }

    // ---- context log ----------------------------------------------------------------------

    /** Ids and scores only: the text stays in one place, the source message. @param list<array<string,mixed>> $found */
    public function logContext(int $chatId, int $messageId, string $variant, array $found, int $tokens, int $ms): void
    {
        $items = array_map(static fn(array $f): array => ['m' => (int)$f['message_id'], 'k' => (int)$f['chunk_id'], 's' => round((float)$f['score'], 4)], $found);
        $this->run(
            "INSERT INTO base_mem_context_log (OWNER_USER_ID, CHAT_ID, MESSAGE_ID, MODE, VARIANT, ITEMS_JSON, TOKENS, MS, DT) VALUES (?,?,?,'auto',?,?,?,?,?)",
            [$this->uid, $chatId, $messageId, $variant, (string)json_encode($items), $tokens, $ms, time()]
        );
    }

    /** What each answer of the chat was based on; deleted sources are not listed. @return array<int,list<array<string,mixed>>> by message id */
    public function sources(int $chatId): array
    {
        $log = $this->run('SELECT MESSAGE_ID, ITEMS_JSON FROM base_mem_context_log WHERE CHAT_ID = ? AND OWNER_USER_ID = ?', [$chatId, $this->uid])->fetchAll(PDO::FETCH_KEY_PAIR);
        $byMsg = [];
        $chunks = [];
        foreach ($log as $mid => $json) {
            foreach ((array)json_decode((string)$json, true) as $i) {
                $byMsg[(int)$mid][] = (int)$i['k'];
                $chunks[(int)$i['k']] = true;
            }
        }
        if ($chunks === []) {
            return [];
        }
        $rows = $this->run(
            'SELECT k.ID, k.MESSAGE_ID message_id, k.CHAT_ID chat_id, k.ROLE role, LEFT(k.BODY, 220) body, k.DT dt, c.TITLE title
             FROM base_mem_chunks k JOIN base_mem_chats c ON c.ID = k.CHAT_ID AND c.OWNER_USER_ID = k.OWNER_USER_ID
             WHERE k.OWNER_USER_ID = ? AND k.ID IN (' . implode(',', array_keys($chunks)) . ')',
            [$this->uid]
        )->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $out = [];
        foreach ($byMsg as $mid => $ids) {
            foreach ($ids as $id) {
                if (isset($rows[$id])) {
                    $out[$mid][] = $rows[$id];
                }
            }
        }

        return $out;
    }

    // ---- index ----------------------------------------------------------------------------

    public function indexMessage(int $messageId, int $chatId, string $role, string $content, int $dt, bool $active): int
    {
        $this->run('DELETE t FROM base_mem_terms t JOIN base_mem_chunks k ON k.ID = t.CHUNK_ID WHERE k.MESSAGE_ID = ? AND k.OWNER_USER_ID = ?', [$messageId, $this->uid]);
        $this->run('DELETE v FROM base_mem_vectors v JOIN base_mem_chunks k ON k.ID = v.CHUNK_ID WHERE k.MESSAGE_ID = ? AND k.OWNER_USER_ID = ?', [$messageId, $this->uid]);
        $this->run('DELETE FROM base_mem_chunks WHERE MESSAGE_ID = ? AND OWNER_USER_ID = ?', [$messageId, $this->uid]);
        $n = 0;
        foreach (MemText::split($content) as $pos => $body) {
            $terms = MemText::terms($body);
            $this->run(
                'INSERT INTO base_mem_chunks (OWNER_USER_ID, CHAT_ID, MESSAGE_ID, POS, ROLE, BODY, TERMS, ACTIVE, DT) VALUES (?,?,?,?,?,?,?,?,?)',
                [$this->uid, $chatId, $messageId, $pos, $role, $body, min(65535, array_sum($terms)), $active ? 1 : 0, $dt]
            );
            $chunkId = (int)Database::pdo()->lastInsertId();
            foreach (array_chunk($terms, 200, true) as $part) {
                $args = [];
                foreach ($part as $term => $tf) {
                    array_push($args, $this->uid, (string)$term, $chunkId, min(255, $tf));
                }
                $this->run('INSERT INTO base_mem_terms (OWNER_USER_ID, TERM, CHUNK_ID, TF) VALUES ' . implode(',', array_fill(0, count($part), '(?,?,?,?)')), $args);
            }
            $n++;
        }

        return $n;
    }

    /** How much the owner has, for the import result. @return array<string,int> */
    public function sizes(): array
    {
        return $this->stats() + [
            'text' => (int)$this->run('SELECT SUM(LENGTH(CONTENT)) FROM base_mem_messages WHERE OWNER_USER_ID = ?', [$this->uid])->fetchColumn(),
            'terms' => (int)$this->run('SELECT COUNT(*) FROM base_mem_terms WHERE OWNER_USER_ID = ?', [$this->uid])->fetchColumn(),
        ];
    }

    /** @return array{chats:int,messages:int,chunks:int,vectors:int,claims:int} */
    public function stats(): array
    {
        $out = [];
        foreach (['chats', 'messages', 'chunks', 'vectors', 'claims'] as $t) {
            $out[$t] = (int)$this->run("SELECT COUNT(*) FROM base_mem_{$t} WHERE OWNER_USER_ID = ?", [$this->uid])->fetchColumn();
        }

        return $out;
    }
}
