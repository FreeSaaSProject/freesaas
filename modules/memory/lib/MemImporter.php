<?php
declare(strict_types=1);

/**
 * ChatGPT export importer (ZIP, folder or conversations*.json). Reads the array as a stream, writes one
 * conversation per transaction, so a run can stop anywhere and continue. Re-running changes nothing.
 */
final class MemImporter
{
    private MemScope $scope;
    private MemStore $store;
    private int $uid;
    /** @var array<string,int> */
    private array $stats = ['conversations' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'messages' => 0, 'chunks' => 0, 'errors' => 0];

    public function __construct(MemScope $scope)
    {
        $this->scope = $scope;
        $this->store = new MemStore($scope);
        $this->uid = $scope->ownerId();
    }

    /**
     * @param array{max?:int,only?:array<string,bool>,raw?:bool} $opts max = conversations per run,
     *        only = conversation ids to import, raw = keep the vendor JSON of every message
     * @return array<string,mixed>
     */
    public function import(string $path, array $opts = []): array
    {
        $files = self::sources($path);
        if ($files === []) {
            throw new RuntimeException('No conversations*.json found');
        }
        $only = $opts['only'] ?? null;
        // The selection is part of the identity: another selection of the same file is another run.
        $hash = hash('sha256', self::fingerprint($path) . '|' . ($only === null ? '*' : implode(',', array_keys($only))));
        $pdo = Database::pdo();
        $pdo->prepare('INSERT IGNORE INTO base_mem_imports (OWNER_USER_ID, FILE_HASH, FILE_NAME, DT_CREATE, DT_UPDATE) VALUES (?,?,?,?,?)')
            ->execute([$this->uid, $hash, mb_substr(basename($path), 0, 190), time(), time()]);
        $st = $pdo->prepare('SELECT ID, POS, STATUS FROM base_mem_imports WHERE OWNER_USER_ID = ? AND FILE_HASH = ?');
        $st->execute([$this->uid, $hash]);
        $run = $st->fetch(PDO::FETCH_ASSOC);
        // A finished file is scanned again from the start: unchanged conversations are skipped by hash.
        $from = $run['STATUS'] === 'done' ? 0 : (int)$run['POS'];
        $max = (int)($opts['max'] ?? 0);
        $save = $pdo->prepare('UPDATE base_mem_imports SET POS = ?, STATUS = ?, STATS_JSON = ?, DT_UPDATE = ? WHERE ID = ? AND OWNER_USER_ID = ?');

        $pos = 0;
        $done = 0;
        $status = 'done';
        foreach ($files as $file) {
            foreach (self::elements($file) as $json) {
                if ($pos++ < $from) {
                    continue;
                }
                $this->stats['conversations']++;
                try {
                    $conv = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
                    MemStore::tx(function () use ($conv, $json, $only, $opts): void {
                        $this->conversation((array)$conv, sha1($json), $only, !empty($opts['raw']));
                    });
                } catch (JsonException | InvalidArgumentException $e) {
                    $this->stats['errors']++;
                }
                $done++;
                $stop = $max > 0 && $done >= $max;
                $save->execute([$pos, 'running', json_encode($this->stats), time(), $run['ID'], $this->uid]);
                if ($stop) {
                    $status = 'running';
                    break 2;
                }
            }
        }
        $save->execute([$pos, $status, json_encode($this->stats), time(), $run['ID'], $this->uid]);

        return ['status' => $status, 'position' => $pos] + $this->stats;
    }

    /** Titles and dates only, so the owner can choose conversations before anything is imported. @return Generator */
    public static function catalog(string $path): Generator
    {
        foreach (self::sources($path) as $file) {
            foreach (self::elements($file) as $json) {
                $c = json_decode($json, true);
                if (!is_array($c)) {
                    continue;
                }
                yield [
                    'id' => (string)($c['conversation_id'] ?? $c['id'] ?? ''),
                    'title' => (string)($c['title'] ?? ''),
                    'date' => date('Y-m-d', (int)($c['create_time'] ?? 0)),
                    'updated' => date('Y-m-d', (int)($c['update_time'] ?? 0)),
                    'messages' => count((array)($c['mapping'] ?? [])),
                    'project' => self::projectExt($c),
                ];
            }
        }
    }

    /** @param array<string,mixed> $c @param array<string,bool>|null $only */
    private function conversation(array $c, string $hash, ?array $only, bool $keepRaw): void
    {
        $ext = substr((string)($c['conversation_id'] ?? $c['id'] ?? ''), 0, 80);
        $map = $c['mapping'] ?? null;
        if ($ext === '' || !is_array($map)) {
            throw new InvalidArgumentException('Conversation without id or mapping');
        }
        if ($only !== null && !isset($only[$ext])) {
            $this->stats['skipped']++;

            return;
        }
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT ID, SRC_HASH FROM base_mem_chats WHERE OWNER_USER_ID = ? AND SOURCE = 'chatgpt' AND EXT_ID = ?");
        $st->execute([$this->uid, $ext]);
        $chat = $st->fetch(PDO::FETCH_ASSOC);
        if ($chat && $chat['SRC_HASH'] === $hash) {
            $this->stats['unchanged']++;

            return;
        }
        $title = mb_substr(trim((string)($c['title'] ?? '')), 0, 255, 'UTF-8');
        $created = (int)($c['create_time'] ?? 0);
        $updated = max($created, (int)($c['update_time'] ?? 0));
        if ($chat) {
            $chatId = (int)$chat['ID'];
            $this->stats['updated']++;
        } else {
            $pext = self::projectExt($c);
            $projectId = $pext !== '' ? ProjectsRepository::personalByExternalId($this->uid, $pext, 'ChatGPT ' . substr($pext, -6)) : 0;
            $pdo->prepare("INSERT INTO base_mem_chats (OWNER_USER_ID, PROJECT_ID, SOURCE, EXT_ID, TITLE, ARCHIVED, DT_CREATE, DT_UPDATE) VALUES (?,?,'chatgpt',?,?,?,?,?)")
                ->execute([$this->uid, $projectId, $ext, $title, !empty($c['is_archived']) ? 1 : 0, $created, $updated]);
            $chatId = (int)$pdo->lastInsertId();
            $this->stats['created']++;
        }

        // Existing rows, including messages written here after an earlier import, are never removed.
        $st = $pdo->prepare('SELECT EXT_ID, ID, SRC_HASH FROM base_mem_messages WHERE CHAT_ID = ? AND OWNER_USER_ID = ?');
        $st->execute([$chatId, $this->uid]);
        $known = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $known[$r['EXT_ID']] = [(int)$r['ID'], (string)$r['SRC_HASH']];
        }
        $ins = $pdo->prepare('INSERT INTO base_mem_messages (OWNER_USER_ID, CHAT_ID, PARENT_ID, EXT_ID, PARENT_EXT_ID, ROLE, KIND, CONTENT, RAW_JSON, MODEL, INDEXABLE, SRC_HASH, DT) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $upd = $pdo->prepare('UPDATE base_mem_messages SET CONTENT = ?, RAW_JSON = ?, KIND = ?, INDEXABLE = ?, SRC_HASH = ? WHERE ID = ? AND OWNER_USER_ID = ?');
        $ids = [];
        foreach (self::order($map) as [$nodeId, $parentExt]) {
            $node = $map[$nodeId];
            $m = is_array($node['message'] ?? null) ? $node['message'] : null;
            if ($m === null) {
                $ids[$nodeId] = $ids[$parentExt] ?? 0; // structural root: children attach to its parent
                continue;
            }
            $x = self::extract($m);
            $raw = (string)json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $mh = sha1($raw);
            $extId = substr((string)$nodeId, 0, 80);
            if (isset($known[$extId])) {
                [$id, $oldHash] = $known[$extId];
                $ids[$nodeId] = $id;
                if ($oldHash === $mh) {
                    continue;
                }
                $upd->execute([$x['text'], $keepRaw ? $raw : null, $x['kind'], $x['index'] ? 1 : 0, $mh, $id, $this->uid]);
            } else {
                $ins->execute([$this->uid, $chatId, $ids[$parentExt] ?? 0, $extId, substr((string)$parentExt, 0, 80), $x['role'], $x['kind'], $x['text'], $keepRaw ? $raw : null, $x['model'], $x['index'] ? 1 : 0, $mh, $x['dt'] ?: $created]);
                $ids[$nodeId] = $id = (int)$pdo->lastInsertId();
            }
            $this->stats['messages']++;
            $this->stats['chunks'] += $this->store->indexMessage($id, $chatId, $x['role'], $x['index'] ? $x['text'] : '', $x['dt'] ?: $created, true);
        }

        // Keep a branch the owner has continued here; otherwise follow the export.
        $st = $pdo->prepare("SELECT m.SRC_HASH FROM base_mem_chats c JOIN base_mem_messages m ON m.ID = c.CUR_MESSAGE_ID WHERE c.ID = ? AND c.OWNER_USER_ID = ?");
        $st->execute([$chatId, $this->uid]);
        $continuedHere = $chat && $st->fetchColumn() === '';
        $leaf = $ids[(string)($c['current_node'] ?? '')] ?? (int)max($ids ?: [0]);
        if ($leaf > 0 && !$continuedHere) {
            $this->store->activateBranch($chatId, $leaf);
        }
        $pdo->prepare('UPDATE base_mem_chats SET SRC_HASH = ?, DT_UPDATE = GREATEST(DT_UPDATE, ?) WHERE ID = ? AND OWNER_USER_ID = ?')
            ->execute([$hash, $updated, $chatId, $this->uid]);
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

    /** @param array<string,mixed> $m @return array{role:string,kind:string,text:string,model:string,dt:int,index:bool} */
    private static function extract(array $m): array
    {
        $c = is_array($m['content'] ?? null) ? $m['content'] : [];
        $kind = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($c['content_type'] ?? 'text'))) ?: 'text';
        $role = (string)($m['author']['role'] ?? 'system');
        $role = in_array($role, ['user', 'assistant', 'system', 'tool'], true) ? $role : 'tool';
        $parts = [];
        foreach ((array)($c['parts'] ?? []) as $p) {
            if (is_string($p)) {
                $parts[] = $p;
            } elseif (is_array($p)) {
                if (isset($p['text']) && is_string($p['text'])) {
                    $parts[] = $p['text']; // voice transcripts
                } elseif (isset($p['asset_pointer'])) {
                    $parts[] = '[' . (string)($p['content_type'] ?? 'attachment') . ': ' . (string)$p['asset_pointer'] . ']';
                }
            }
        }
        foreach (['text', 'result', 'user_profile', 'user_instructions'] as $k) {
            if (isset($c[$k]) && is_string($c[$k])) {
                $parts[] = $c[$k];
            }
        }
        $text = trim(implode("\n", $parts));
        $meta = is_array($m['metadata'] ?? null) ? $m['metadata'] : [];
        foreach ((array)($meta['attachments'] ?? []) as $a) {
            if (is_array($a) && ($a['name'] ?? '') !== '') {
                $text .= "\n[file: " . $a['name'] . ']';
            }
        }
        // Tool calls, reasoning and hidden system context are stored for fidelity but not searched.
        $index = $text !== ''
            && in_array($role, ['user', 'assistant'], true)
            && in_array($kind, ['text', 'multimodal_text'], true)
            && empty($meta['is_visually_hidden_from_conversation'])
            && in_array((string)($m['recipient'] ?? 'all'), ['all', ''], true);

        return [
            'role' => $role,
            'kind' => substr($kind, 0, 40),
            'text' => $text,
            'model' => mb_substr((string)($meta['model_slug'] ?? ''), 0, 80),
            'dt' => (int)($m['create_time'] ?? 0),
            'index' => $index,
        ];
    }

    // ---- file access ----------------------------------------------------------------------

    /** @return list<string> stream URIs in numeric order */
    private static function sources(string $path): array
    {
        if (is_dir($path)) {
            $out = glob(rtrim($path, '/') . '/conversations*.json') ?: [];
        } elseif (preg_match('/\.zip$/i', $path)) {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                throw new RuntimeException('Cannot open ZIP');
            }
            $out = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $n = (string)$zip->getNameIndex($i);
                if (preg_match('~(^|/)conversations[^/]*\.json$~i', $n)) {
                    $out[] = 'zip://' . $path . '#' . $n;
                }
            }
            $zip->close();
        } else {
            $out = is_file($path) ? [$path] : [];
        }
        natsort($out);

        return array_values($out);
    }

    private static function fingerprint(string $path): string
    {
        if (is_dir($path)) {
            return implode('|', array_map(static fn(string $f): string => (string)hash_file('sha256', $f), self::sources($path)));
        }

        return (string)hash_file('sha256', $path);
    }

    /** Yields the JSON text of every object in a top-level array without loading the file. @return Generator<string> */
    private static function elements(string $uri): Generator
    {
        $h = fopen($uri, 'rb');
        if ($h === false) {
            throw new RuntimeException('Cannot read export');
        }
        $depth = 0;
        $inStr = false;
        $esc = false;
        $buf = '';
        try {
            while (!feof($h)) {
                $data = (string)fread($h, 1 << 18);
                $len = strlen($data);
                $i = 0;
                $start = $depth > 0 ? 0 : -1;
                while ($i < $len) {
                    if ($esc) {
                        $esc = false;
                        $i++;
                        continue;
                    }
                    if ($inStr) {
                        $i += strcspn($data, "\"\\", $i);
                        if ($i >= $len) {
                            break;
                        }
                        if ($data[$i] === '\\') {
                            $esc = true;
                        } else {
                            $inStr = false;
                        }
                        $i++;
                        continue;
                    }
                    $i += strcspn($data, '"{}', $i);
                    if ($i >= $len) {
                        break;
                    }
                    $ch = $data[$i];
                    if ($ch === '"') {
                        $inStr = true;
                    } elseif ($ch === '{') {
                        if ($depth++ === 0) {
                            $start = $i;
                        }
                    } elseif (--$depth === 0) {
                        yield $buf . substr($data, $start, $i - $start + 1);
                        $buf = '';
                        $start = -1;
                    }
                    $i++;
                }
                if ($depth > 0 && $start >= 0) {
                    $buf .= substr($data, $start);
                }
            }
        } finally {
            fclose($h);
        }
        if ($depth !== 0) {
            throw new RuntimeException('Export file is truncated');
        }
    }
}
