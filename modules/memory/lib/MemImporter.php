<?php
declare(strict_types=1);

/**
 * ChatGPT export importer (ZIP, folder or conversations*.json). Works in short steps: the place where it
 * stopped is kept in base_mem_imports, one conversation is one transaction. Re-running changes nothing.
 */
final class MemImporter
{
    /** Part of every source hash: rows imported by older rules are brought up to date by a repeated import. */
    private const RULES = 3;
    private const SAMPLES = 8;
    private const STATS = ['conversations' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'empty' => 0, 'messages' => 0, 'chunks' => 0, 'files' => 0, 'missing' => 0, 'errors' => 0];
    /** Order of the import; the overview (scan) runs separately, before the owner's decision. */
    private const STAGES = ['projects', 'chats', 'extra', 'library', 'works', 'vectors', 'done'];

    private int $uid;
    private MemScope $scope;
    private MemStore $store;
    private MemFiles $files;
    private MemArchive $zip;
    private string $rules = '';
    /** @var array<string,int> */
    private array $stats = self::STATS;
    /** @var array<string,string> attachment id => entry of the archive */
    private array $dat = [];
    /** @var array<string,string> attachment id => file name */
    private array $names = [];

    public function __construct(MemScope $scope)
    {
        $this->scope = $scope;
        $this->store = new MemStore($scope);
        $this->files = new MemFiles($scope);
        $this->uid = $scope->ownerId();
    }

    private function open(string $path): void
    {
        $this->zip = new MemArchive($path);
        // Enabling `media` later makes a repeated import attach the files.
        $this->rules = self::RULES . (MemFiles::ready() ? 'f' : '') . '|';
        $this->dat = $this->zip->attachments();
        foreach ($this->zip->json('conversation_asset_file_names.json') as $k => $v) {
            if (is_string($v)) {
                $this->names[basename((string)$k, '.dat')] = $v;
            }
        }
    }

    /**
     * Imports conversations without the screen (command line, checks).
     *
     * @param array{max?:int,only?:array<string,bool>,raw?:bool} $opts max = conversations per run,
     *        only = conversation ids to import, raw = keep the vendor JSON of every message
     * @return array<string,mixed> counters of this run
     */
    public function import(string $path, array $opts = []): array
    {
        $this->open($path);
        if ($this->zip->conversations() === []) {
            throw new RuntimeException('No conversations*.json found');
        }
        $only = $opts['only'] ?? null;
        // The selection is part of the identity: another selection of the same file is another run.
        $hash = hash('sha256', $this->zip->hash() . '|' . ($only === null ? '*' : implode(',', array_keys($only))));
        $runs = new MemImportRuns($this->scope);
        $run = $runs->byHash($hash, basename($path));
        // A finished file is scanned again from the start: unchanged conversations are skipped by hash.
        $state = $run['status'] === 'done' ? [] : $run['state'];
        $done = $this->chats($state, INF, $opts);
        $status = $done ? 'done' : 'running';
        $runs->save($run['id'], $status, $state, $this->stats);

        return ['status' => $status] + $this->stats;
    }

    /**
     * One portion of the import started on the screen.
     *
     * @param array<string,mixed> $state stage and position inside it, changed in place
     * @param array<string,int> $stats counters of the whole import, changed in place
     * @return bool true = everything is done
     */
    public function step(string $path, int $importId, array &$state, array &$stats, float $until): bool
    {
        if (($state['stage'] ?? '') !== 'vectors') {
            $this->open($path); // the search index is built from the database, the archive may be gone by then
        }
        $this->stats = $stats + self::STATS;
        try {
            while (microtime(true) < $until) {
                $stage = (string)($state['stage'] ??= self::STAGES[0]);
                if ($stage === 'done') {
                    break;
                }
                $t0 = microtime(true);
                $ready = $this->stage($stage, $importId, $state, $until);
                $state['time'][$stage] = round(($state['time'][$stage] ?? 0) + microtime(true) - $t0, 2);
                if ($ready) {
                    $state['stage'] = self::STAGES[(int)array_search($stage, self::STAGES, true) + 1];
                    $state['file'] = $state['pos'] = 0;
                }
            }
        } finally {
            $stats = $this->stats;
        }

        return $state['stage'] === 'done';
    }

    /** @param array<string,mixed> $state @return bool the stage is finished */
    private function stage(string $stage, int $importId, array &$state, float $until): bool
    {
        switch ($stage) {
            case 'projects':
                $this->nameProjects($state);

                return true;
            case 'chats':
                return $this->chats($state, $until);
            case 'extra':
                foreach (array_merge($this->groupChats(), $this->memoryNotes()) as $c) {
                    $this->conversation($c, sha1($this->rules . json_encode($c)), null, false);
                }

                return true;
            case 'library':
                return !MemFiles::ready() || $this->library($importId, $state, $until);
            case 'works':
                return !MemFiles::ready() || $this->loop($this->zip->works(), $state, $until, function (string $name) use ($importId): void {
                    $this->attach(MemFiles::IMPORT, $importId, 'work:' . sha1($name), $name, $name);
                });
            case 'vectors':
                return $this->vectors($state, $until);
        }

        return true;
    }

    /** @param list<string> $items @param array<string,mixed> $state */
    private function loop(array $items, array &$state, float $until, callable $fn): bool
    {
        for ($n = count($items); $state['pos'] < $n; $state['pos']++) {
            if (microtime(true) >= $until) {
                return false;
            }
            $fn($items[$state['pos']]);
        }

        return true;
    }

    /** @param array<string,mixed> $state @param array<string,mixed> $opts */
    private function chats(array &$state, float $until, array $opts = []): bool
    {
        $max = (int)($opts['max'] ?? 0);
        $done = 0;
        $files = $this->zip->conversations();
        $state['pos'] ??= 0;
        for ($state['file'] ??= 0; $state['file'] < count($files); $state['file']++, $state['pos'] = 0) {
            $i = 0;
            foreach ($this->zip->elements($files[$state['file']]) as $json) {
                if ($i++ < $state['pos']) {
                    continue;
                }
                if (microtime(true) >= $until || ($max > 0 && $done >= $max)) {
                    return false;
                }
                $c = json_decode($json, true);
                try {
                    if ($c === []) {
                        $this->stats['empty']++;
                    } elseif (!is_array($c)) {
                        throw new InvalidArgumentException('JSON');
                    } else {
                        $this->conversation($c, sha1($this->rules . $json), $opts['only'] ?? null, !empty($opts['raw']));
                    }
                } catch (InvalidArgumentException $e) {
                    $this->stats['errors']++;
                    if (count($state['failed'] ?? []) < 20) {
                        $state['failed'][] = mb_substr((string)($c['title'] ?? '?'), 0, 120, 'UTF-8') . ': ' . $e->getMessage();
                    }
                }
                $this->stats['conversations']++;
                $state['pos'] = $i;
                $done++;
            }
        }

        return true;
    }

    // ---- overview, nothing is written -------------------------------------------------------

    /** Counts what the export contains. @param array<string,mixed> $state @return bool finished */
    public function scan(string $path, array &$state, float $until): bool
    {
        $this->open($path);
        $files = $this->zip->conversations();
        if ($files === []) {
            throw new InvalidArgumentException(t('memory.import.err.no_chats'));
        }
        $o = $state['overview'] ?? ['chats' => 0, 'messages' => 0, 'empty' => 0, 'archived' => 0, 'pinned' => 0, 'new' => 0, 'changed' => 0, 'same' => 0, 'first' => 0, 'last' => 0, 'projects' => [], 'refs' => []];
        $st = Database::pdo()->prepare("SELECT EXT_ID, SRC_HASH FROM base_mem_chats WHERE OWNER_USER_ID = ? AND SOURCE = 'chatgpt'");
        $st->execute([$this->uid]);
        $known = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        for ($state['file'] ??= 0; $state['file'] < count($files); $state['file']++) {
            if (microtime(true) >= $until) {
                $state['overview'] = $o;

                return false;
            }
            foreach ($this->zip->elements($files[$state['file']]) as $json) {
                $c = json_decode($json, true);
                $id = is_array($c) ? (string)($c['conversation_id'] ?? $c['id'] ?? '') : '';
                if ($id === '') {
                    $o['empty']++;
                    continue;
                }
                $o[!isset($known[$id]) ? 'new' : ($known[$id] === sha1($this->rules . $json) ? 'same' : 'changed')]++;
                $this->scanChat($c, $o);
            }
        }
        $this->finishOverview($o);
        $state = ['overview' => $o];

        return true;
    }

    /** @param array<string,mixed> $c @param array<string,mixed> $o */
    private function scanChat(array $c, array &$o): void
    {
        $created = (int)($c['create_time'] ?? 0);
        $o['chats']++;
        $o['archived'] += empty($c['is_archived']) ? 0 : 1;
        $o['pinned'] += self::pinned($c) ? 1 : 0;
        $o['first'] = min($o['first'] ?: $created, $created);
        $o['last'] = max($o['last'], $created);
        $files = [];
        foreach ((array)($c['mapping'] ?? []) as $n) {
            if (is_array($n['message'] ?? null)) {
                $o['messages']++;
                $files += $this->fileRefs($n['message']);
            }
        }
        $o['refs'] += array_fill_keys(array_keys($files), 1);
        $ext = self::projectExt($c);
        if ($ext === '') {
            return;
        }
        $p = $o['projects'][$ext] ?? ['chats' => 0, 'titles' => [], 'files' => [], 'first' => $created, 'last' => $created];
        $p['chats']++;
        $p['first'] = min($p['first'], $created);
        $p['last'] = max($p['last'], $created);
        $title = trim((string)($c['title'] ?? ''));
        if ($title !== '' && count($p['titles']) < self::SAMPLES) {
            $p['titles'][] = mb_substr($title, 0, 90, 'UTF-8');
        }
        $p['files'] = array_slice(array_values(array_unique(array_merge($p['files'], array_filter($files)))), 0, self::SAMPLES);
        $o['projects'][$ext] = $p;
    }

    /** @param array<string,mixed> $o */
    private function finishOverview(array &$o): void
    {
        foreach ($this->zip->json('library_files.json') as $f) {
            $ext = (string)($f['gizmo_id'] ?? '');
            $name = (string)($f['file_name'] ?? '');
            if ($name !== '' && isset($o['projects'][$ext]) && count($o['projects'][$ext]['files']) < self::SAMPLES && !in_array($name, $o['projects'][$ext]['files'], true)) {
                $o['projects'][$ext]['files'][] = $name;
            }
        }
        uasort($o['projects'], static fn(array $a, array $b): int => $b['chats'] <=> $a['chats']);
        $works = $this->zip->works();
        $o['files'] = count($this->dat);
        $o['works'] = count($works);
        $o['bytes'] = array_sum(array_map([$this->zip, 'size'], array_merge(array_values($this->dat), $works)));
        $o['missing'] = count(array_diff_key($o['refs'], $this->dat));
        unset($o['refs']);
        $o['groups'] = count($this->groupChats());
        $o['notes'] = count($this->memoryNotes()[0]['mapping'] ?? []);
        $o['rejected'] = $this->zip->rejected();
        $o['media'] = MemFiles::ready();
        $u = $this->zip->json('user.json');
        $o['profile'] = array_filter([
            'mail' => trim((string)($u['email'] ?? '')),
            'tel' => trim((string)($u['phone_number'] ?? '')),
            'bday' => trim((string)($u['birth_date'] ?? '')),
        ]);
    }

    // ---- conversations ----------------------------------------------------------------------

    /** Gives projects the names typed by the owner; the rest appear with their first chat. @param array<string,mixed> $state */
    public function nameProjects(array $state): void
    {
        foreach (array_filter((array)($state['names'] ?? [])) as $ext => $name) {
            $this->project((string)$ext, (string)$name);
        }
    }

    /** The archive has no names of projects: until the owner gives one, a project is called after one of its chats. */
    private function project(string $ext, string $name, string $chatTitle = ''): int
    {
        $name = mb_substr(trim($name), 0, 190, 'UTF-8');
        $chatTitle = mb_substr(trim($chatTitle), 0, 60, 'UTF-8');
        $id = ProjectsRepository::personalByExternalId($this->uid, $ext, $name !== '' ? $name : t('memory.import.project_default', ['title' => $chatTitle !== '' ? $chatTitle : substr($ext, -6)]));
        $p = $name !== '' ? $this->store->project($id) : null;
        if ($p !== null && $p['name'] !== $name) {
            $this->store->saveProject($id, $name, (string)$p['instructions'], (bool)$p['isolated']);
        }

        return $id;
    }

    /** @param array<string,mixed> $c @param array<string,bool>|null $only */
    private function conversation(array $c, string $hash, ?array $only, bool $keepRaw): void
    {
        $ext = substr((string)($c['conversation_id'] ?? $c['id'] ?? ''), 0, 80);
        if ($ext === '' || !is_array($c['mapping'] ?? null)) {
            throw new InvalidArgumentException('Conversation without id or mapping');
        }
        if ($only !== null && !isset($only[$ext])) {
            $this->stats['skipped']++;

            return;
        }
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT ID, SRC_HASH FROM base_mem_chats WHERE OWNER_USER_ID = ? AND SOURCE = 'chatgpt' AND EXT_ID = ?");
        $st->execute([$this->uid, $ext]);
        $chat = $st->fetch(PDO::FETCH_ASSOC) ?: $this->savedEarlier($c, $ext);
        if ($chat !== null && $chat['SRC_HASH'] === $hash) {
            $this->stats['unchanged']++;

            return;
        }
        [$chatId, $files] = MemStore::tx(fn(): array => $this->write($c, $ext, (int)($chat['ID'] ?? 0), $keepRaw));
        foreach ($files as $messageId => $refs) {
            foreach ($refs as $id => $name) {
                $this->attach(MemFiles::MESSAGE, $messageId, (string)$id, $this->dat[$id] ?? '', $name);
            }
        }
        // The hash goes last: a conversation interrupted between its text and its files is finished next time.
        $pdo->prepare('UPDATE base_mem_chats SET SRC_HASH = ? WHERE ID = ? AND OWNER_USER_ID = ?')->execute([$hash, $chatId, $this->uid]);
        $this->stats[$chat === null ? 'created' : 'updated']++;
    }

    /** A conversation sent by MemSync before the export knew it: takes it over by its first question. @param array<string,mixed> $c @return array<string,mixed>|null */
    private function savedEarlier(array $c, string $ext): ?array
    {
        $st = Database::pdo()->prepare(
            "SELECT c.ID, c.SRC_HASH, c.PROJECT_ID, (SELECT m.CONTENT FROM base_mem_messages m WHERE m.CHAT_ID = c.ID AND m.ROLE = 'user' ORDER BY m.ID LIMIT 1) FIRST
             FROM base_mem_chats c WHERE c.OWNER_USER_ID = ? AND c.SOURCE = 'mcp' AND c.EXT_ID LIKE ?"
        );
        $st->execute([$this->uid, MemSync::PREFIX . '%']);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $chat) {
            foreach ($c['mapping'] as $n) {
                $m = is_array($n['message'] ?? null) ? $n['message'] : [];
                if (($m['author']['role'] ?? '') !== 'user' || !MemSync::same($this->extract($m)['text'], (string)$chat['FIRST'])) {
                    continue;
                }
                $pext = (int)$chat['PROJECT_ID'] < 1 ? self::projectExt($c) : '';
                Database::pdo()->prepare("UPDATE base_mem_chats SET SOURCE = 'chatgpt', EXT_ID = ?, PROJECT_ID = ? WHERE ID = ? AND OWNER_USER_ID = ?")
                    ->execute([$ext, $pext !== '' ? $this->project($pext, '', (string)($c['title'] ?? '')) : (int)$chat['PROJECT_ID'], (int)$chat['ID'], $this->uid]);

                return $chat;
            }
        }

        return null;
    }

    /**
     * @param array<string,mixed> $c
     * @param int $chatId 0 = the conversation is new
     * @return array{0:int,1:array<int,array<string,string>>} chat id, files by message id
     */
    private function write(array $c, string $ext, int $chatId, bool $keepRaw): array
    {
        $pdo = Database::pdo();
        $created = (int)($c['create_time'] ?? 0);
        $updated = max($created, (int)($c['update_time'] ?? 0));
        $isNew = $chatId < 1;
        if ($isNew) {
            $pext = self::projectExt($c);
            $archived = !empty($c['is_archived']);
            $pdo->prepare("INSERT INTO base_mem_chats (OWNER_USER_ID, PROJECT_ID, SOURCE, EXT_ID, TITLE, ARCHIVED, PINNED, DT_CREATE, DT_UPDATE) VALUES (?,?,'chatgpt',?,?,?,?,?,?)")
                ->execute([$this->uid, $pext !== '' ? $this->project($pext, '', (string)($c['title'] ?? '')) : 0, $ext, mb_substr(trim((string)($c['title'] ?? '')), 0, 255, 'UTF-8'), $archived ? 1 : 0, self::pinned($c) && !$archived ? 1 : 0, $created, $updated]);
            $chatId = (int)$pdo->lastInsertId();
        }

        // Existing rows, including messages written here after an earlier import, are never removed.
        $st = $pdo->prepare("SELECT EXT_ID, ID, SRC_HASH, PARENT_ID, ROLE, IF(EXT_ID LIKE ?, CONTENT, '') CONTENT FROM base_mem_messages WHERE CHAT_ID = ? AND OWNER_USER_ID = ? ORDER BY ID");
        $st->execute([MemSync::PREFIX . '%', $chatId, $this->uid]);
        $known = $synced = $parents = $local = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $known[$r['EXT_ID']] = [(int)$r['ID'], (string)$r['SRC_HASH']];
            $parents[(int)$r['ID']] = (int)$r['PARENT_ID'];
            if (strpos((string)$r['EXT_ID'], MemSync::PREFIX) === 0) {
                $synced[(int)$r['ID']] = $r;
            } elseif ($r['SRC_HASH'] === '') {
                $local[(int)$r['ID']] = true; // written here
            }
        }
        $take = $pdo->prepare('UPDATE base_mem_messages SET EXT_ID = ?, PARENT_EXT_ID = ?, PARENT_ID = ?, MODEL = ?, DT = ? WHERE ID = ? AND OWNER_USER_ID = ?');
        $ins = $pdo->prepare('INSERT INTO base_mem_messages (OWNER_USER_ID, CHAT_ID, PARENT_ID, EXT_ID, PARENT_EXT_ID, ROLE, KIND, CONTENT, RAW_JSON, MODEL, INDEXABLE, SRC_HASH, DT) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $upd = $pdo->prepare('UPDATE base_mem_messages SET CONTENT = ?, RAW_JSON = ?, KIND = ?, INDEXABLE = ?, SRC_HASH = ? WHERE ID = ? AND OWNER_USER_ID = ?');
        $map = $c['mapping'];
        $ids = [];
        $files = [];
        foreach (self::order($map) as [$nodeId, $parentExt]) {
            $m = is_array($map[$nodeId]['message'] ?? null) ? $map[$nodeId]['message'] : null;
            if ($m === null) {
                $ids[$nodeId] = $ids[$parentExt] ?? 0; // structural root: children attach to its parent
                continue;
            }
            $raw = (string)json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $mh = sha1($this->rules . $raw);
            $extId = self::extId((string)$nodeId);
            [$id, $oldHash] = $known[$extId] ?? [0, ''];
            if ($id < 1 || $oldHash !== $mh) {
                $x = $this->extract($m);
                $dt = $x['dt'] ?: $created;
                if ($id < 1 && $x['index'] !== '') {
                    foreach ($synced as $sid => $r) {
                        if ($r['ROLE'] === $x['role'] && MemSync::same($x['text'], (string)$r['CONTENT'])) {
                            // The same message sent earlier by MemSync: the export has its exact text, time and files.
                            $id = $sid;
                            unset($synced[$sid]);
                            $take->execute([$extId, self::extId((string)$parentExt), isset($local[$parents[$sid]]) ? $parents[$sid] : ($ids[$parentExt] ?? 0), $x['model'], $dt, $sid, $this->uid]);
                            break;
                        }
                    }
                }
                if ($id > 0) {
                    $upd->execute([$x['text'], $keepRaw ? $raw : null, $x['kind'], $x['index'] !== '' ? 1 : 0, $mh, $id, $this->uid]);
                } else {
                    $ins->execute([$this->uid, $chatId, $ids[$parentExt] ?? 0, $extId, self::extId((string)$parentExt), $x['role'], $x['kind'], $x['text'], $keepRaw ? $raw : null, $x['model'], $x['index'] !== '' ? 1 : 0, $mh, $dt]);
                    $id = (int)$pdo->lastInsertId();
                }
                $this->stats['messages']++;
                $this->stats['chunks'] += $this->store->indexMessage($id, $chatId, $x['role'], $x['index'], $dt, true);
            }
            $ids[$nodeId] = $id;
            $refs = MemFiles::ready() ? $this->fileRefs($m) : [];
            if ($refs !== []) {
                $files[$id] = $refs;
            }
        }

        // Keep a branch the owner has continued here; otherwise follow the export.
        $st = $pdo->prepare('SELECT m.SRC_HASH, m.ID FROM base_mem_chats c JOIN base_mem_messages m ON m.ID = c.CUR_MESSAGE_ID WHERE c.ID = ? AND c.OWNER_USER_ID = ?');
        $st->execute([$chatId, $this->uid]);
        [$curHash, $cur] = $st->fetch(PDO::FETCH_NUM) ?: [null, 0];
        $continuedHere = !$isNew && $curHash === '';
        $leaf = $ids[(string)($c['current_node'] ?? '')] ?? (int)max($ids ?: [0]);
        if (isset($synced[(int)$cur])) {
            // An export older than the messages sent after it must not hide them.
            for ($id = (int)$cur, $n = count($parents); $id > 0 && $n-- > 0 && !$continuedHere; $id = $parents[$id] ?? 0) {
                $continuedHere = $id === $leaf;
            }
        }
        if ($leaf > 0 && !$continuedHere) {
            $this->store->activateBranch($chatId, $leaf);
        }
        $pdo->prepare('UPDATE base_mem_chats SET DT_UPDATE = GREATEST(DT_UPDATE, ?) WHERE ID = ? AND OWNER_USER_ID = ?')->execute([$updated, $chatId, $this->uid]);

        return [$chatId, $files];
    }

    /** Ids of group messages are longer than the column and differ only at the end. */
    private static function extId(string $id): string
    {
        return strlen($id) > 80 ? sha1($id) : $id;
    }

    /** @param array<string,mixed> $c */
    private static function pinned(array $c): bool
    {
        return !empty($c['pinned_time']) || !empty($c['is_starred']);
    }

    /** ChatGPT projects are templates with a "g-p-" id; the export carries no project name. @param array<string,mixed> $c */
    private static function projectExt(array $c): string
    {
        foreach (['conversation_template_id', 'gizmo_id', 'project_id'] as $k) {
            $v = (string)($c[$k] ?? '');
            if (strpos($v, 'g-p-') === 0) {
                return substr((string)preg_replace('/[^A-Za-z0-9_\-]/', '', $v), 0, 80);
            }
        }

        return '';
    }

    /**
     * Parents before children, siblings in export order. Broken parent links become roots.
     *
     * @param array<string,mixed> $map
     * @return list<array{0:string,1:string}>
     */
    private static function order(array $map): array
    {
        $kids = [];
        $roots = [];
        foreach ($map as $id => $n) {
            $p = is_array($n) ? (string)($n['parent'] ?? '') : '';
            if ($p !== '' && isset($map[$p]) && $p !== (string)$id) {
                $kids[$p][] = (string)$id;
            } else {
                $roots[] = [(string)$id, ''];
            }
        }
        $out = [];
        $seen = [];
        $stack = array_reverse($roots);
        while ($stack !== []) {
            [$id, $p] = array_pop($stack);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $out[] = [$id, $p];
            foreach (array_reverse($kids[$id] ?? []) as $k) {
                $stack[] = [$k, $id];
            }
        }

        return $out;
    }

    // ---- messages ---------------------------------------------------------------------------

    /** @param array<string,mixed> $m @return array{role:string,kind:string,text:string,model:string,dt:int,index:string} index = searchable text */
    private function extract(array $m): array
    {
        $c = is_array($m['content'] ?? null) ? $m['content'] : [];
        $meta = is_array($m['metadata'] ?? null) ? $m['metadata'] : [];
        $kind = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($c['content_type'] ?? 'text'))) ?: 'text';
        $role = (string)($m['author']['role'] ?? 'system');
        $role = in_array($role, ['user', 'assistant', 'system', 'tool'], true) ? $role : 'tool';
        $parts = [];
        foreach ((array)($c['parts'] ?? []) as $p) {
            if (is_string($p)) {
                $parts[] = $p;
            } elseif (is_array($p) && is_string($p['text'] ?? null)) {
                $parts[] = $p['text']; // voice transcripts
            }
        }
        // `content` is the "thought for N seconds" line, `thoughts` the reasoning itself.
        foreach (['text', 'result', 'user_profile', 'user_instructions', 'content'] as $k) {
            if (is_string($c[$k] ?? null)) {
                $parts[] = $c[$k];
            }
        }
        foreach ((array)($c['thoughts'] ?? []) as $th) {
            $head = trim((string)($th['summary'] ?? ''));
            $parts[] = ($head !== '' ? '**' . $head . "**\n" : '') . trim((string)($th['content'] ?? '')) . "\n";
        }
        $text = trim(MemCitations::clean(implode("\n", $parts), $meta));
        // Tool calls, reasoning and hidden system context are stored for fidelity but not searched.
        $search = in_array($role, ['user', 'assistant'], true)
            && in_array($kind, ['text', 'multimodal_text', MemStore::GROUP], true)
            && empty($meta['is_visually_hidden_from_conversation'])
            && in_array((string)($m['recipient'] ?? 'all'), ['all', ''], true);
        $index = $text;
        foreach ($this->fileRefs($m) as $name) {
            $text .= "\n[file: " . str_replace(["\n", ']'], ' ', $name !== '' ? $name : 'image') . ']';
            if ($name !== '' && preg_match('/\.(jpe?g|png|webp|gif)$/i', $name) !== 1) {
                $index .= "\n" . $name; // names of documents are searchable, "IMG_1234.png" is noise
            }
        }

        return [
            'role' => $role,
            'kind' => substr($kind, 0, 40),
            'text' => trim($text),
            'model' => mb_substr((string)($meta['model_slug'] ?? ''), 0, 80),
            'dt' => (int)($m['create_time'] ?? 0),
            'index' => $search ? trim($index) : '',
        ];
    }

    /** @param array<string,mixed> $m @return array<string,string> file id => name, '' when unknown */
    private function fileRefs(array $m): array
    {
        $out = [];
        foreach ((array)($m['metadata']['attachments'] ?? []) as $a) {
            if (is_array($a) && is_string($a['id'] ?? null) && $a['id'] !== '') {
                $out[$a['id']] = trim((string)($a['name'] ?? ''));
            }
        }
        self::pointers($m['content']['parts'] ?? null, '', $out);
        foreach ($out as $id => $name) {
            if ($name === '') {
                $out[$id] = $this->names[$id] ?? '';
            }
        }

        return $out;
    }

    /** Pictures, sound and video inside the text: "sediment://file_…". @param mixed $v @param array<string,string> $out */
    private static function pointers($v, string $key, array &$out): void
    {
        if (is_array($v)) {
            foreach ($v as $k => $x) {
                self::pointers($x, is_int($k) ? $key : $k, $out);
            }
        } elseif (is_string($v) && strpos($key, 'asset_pointer') !== false && preg_match('~^[a-z-]+://([^#?/]+)~', $v, $m)) {
            $out[$m[1]] ??= '';
        }
    }

    // ---- files, group chats, notes ----------------------------------------------------------

    /** @param string $entry name inside the archive, '' = the export has no such file */
    private function attach(string $table, int $ownerId, string $extId, string $entry, string $name): void
    {
        $tmp = $entry !== '' ? $this->zip->extract($entry) : '';
        try {
            if ($this->files->attach($table, $ownerId, $extId, $tmp, $name !== '' ? $name : $extId)) {
                $this->stats[$entry !== '' ? 'files' : 'missing']++;
            }
        } finally {
            if ($tmp !== '') {
                @unlink($tmp);
            }
        }
    }

    /** Files no message refers to: to their project, else to the message they came from, else to the import. @param array<string,mixed> $state */
    private function library(int $importId, array &$state, float $until): bool
    {
        $state['rest'] ??= array_map('strval', array_keys(array_diff_key($this->dat, $this->files->extIds())));
        $info = [];
        foreach ($this->zip->json('library_files.json') as $f) {
            if (is_array($f) && is_string($f['file_id'] ?? null)) {
                $info[$f['file_id']] = $f;
            }
        }
        $msg = Database::pdo()->prepare(
            'SELECT m.ID FROM base_mem_chats c JOIN base_mem_messages m ON m.CHAT_ID = c.ID AND m.EXT_ID = ? WHERE c.OWNER_USER_ID = ? AND c.EXT_ID = ? LIMIT 1'
        );
        $ready = $this->loop($state['rest'], $state, $until, function (string $id) use ($info, $importId, $msg): void {
            $f = $info[$id] ?? [];
            [$table, $owner] = [MemFiles::IMPORT, $importId];
            if (strpos((string)($f['gizmo_id'] ?? ''), 'g-p-') === 0) {
                [$table, $owner] = [MemFiles::PROJECT, $this->project((string)$f['gizmo_id'], '')];
            } elseif (($f['origination_message_id'] ?? '') !== '') {
                $msg->execute([(string)$f['origination_message_id'], $this->uid, (string)($f['origination_thread_id'] ?? '')]);
                $m = (int)$msg->fetchColumn();
                [$table, $owner] = $m > 0 ? [MemFiles::MESSAGE, $m] : [$table, $owner];
            }
            $this->attach($table, $owner, $id, $this->dat[$id], (string)($f['file_name'] ?? $this->names[$id] ?? ''));
        });
        if ($ready) {
            unset($state['rest']);
        }

        return $ready;
    }

    /** Group chats in the shape of ordinary conversations. Their lines have no author, so they never become facts. @return list<array<string,mixed>> */
    private function groupChats(): array
    {
        $out = [];
        foreach ((array)($this->zip->json('group_chats.json')['chats'] ?? []) as $g) {
            $rows = [];
            foreach ((array)($g['messages'] ?? []) as $m) {
                $text = trim((string)($m['text'] ?? ''));
                foreach ((array)($m['attachments'] ?? []) as $a) {
                    $text .= "\n" . trim((string)($a['title'] ?? '') . ' ' . (string)($a['url'] ?? ''));
                }
                $rows[(string)($m['id'] ?? '')] = [(string)($m['role'] ?? 'user'), trim($text), (int)strtotime((string)($m['created_at'] ?? ''))];
            }
            if ($rows !== []) {
                $out[] = self::chain('group-' . ($g['id'] ?? ''), (string)($g['name'] ?? ''), MemStore::GROUP, $rows);
            }
        }

        return $out;
    }

    /** What ChatGPT had written down about the user: a source for facts, not part of search. @return list<array<string,mixed>> */
    private function memoryNotes(): array
    {
        $rows = [];
        foreach ($this->zip->json('conversation_summaries.json') as $i => $s) {
            foreach (is_array($s) ? $s : [] as $k => $v) {
                $d = is_string($v) ? json_decode($v, true) : $v;
                $text = is_array($d) ? trim((string)($d['memory'] ?? '')) : '';
                if ($text !== '') {
                    $rows['note-' . $i . '-' . $k] = ['assistant', $text, 0];
                }
            }
        }

        return $rows === [] ? [] : [['is_archived' => true] + self::chain('memory-notes', t('memory.import.notes_title'), MemStore::NOTE, $rows)];
    }

    /** @param array<string,array{0:string,1:string,2:int}> $rows @return array<string,mixed> */
    private static function chain(string $id, string $title, string $kind, array $rows): array
    {
        $map = [];
        $prev = '';
        foreach ($rows as $key => [$role, $text, $dt]) {
            $map[$key] = ['parent' => $prev, 'message' => ['author' => ['role' => $role], 'create_time' => $dt, 'content' => ['content_type' => $kind, 'parts' => [$text]]]];
            $prev = (string)$key;
        }
        $times = array_filter(array_column($rows, 2)) ?: [0];

        return ['conversation_id' => $id, 'title' => $title, 'create_time' => min($times), 'update_time' => max($times), 'mapping' => $map, 'current_node' => $prev];
    }

    // ---- vectors ----------------------------------------------------------------------------

    /** @param array<string,mixed> $state */
    private function vectors(array &$state, float $until): bool
    {
        try {
            do {
                $n = MemEmbed::fill($this->scope, 32, 32);
            } while ($n > 0 && microtime(true) < $until);
            $state['vectors'] = 'ok';

            return $n === 0;
        } catch (RuntimeException $e) {
            $state['vectors'] = 'off'; // no local embedding server: search by words still works

            return true;
        }
    }
}
