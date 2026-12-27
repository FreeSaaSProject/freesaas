<?php
declare(strict_types=1);

/** Imports of one owner: upload in parts, overview, progress, result. The uploaded file lives in var/ until the import is done. */
final class MemImportRuns
{
    public const PART = 4194304;
    private const MAX_SIZE = 21474836480; // 20 GB

    private int $uid;
    private MemFiles $files;

    public function __construct(MemScope $scope)
    {
        $this->files = new MemFiles($scope);
        $this->uid = $scope->ownerId();
    }

    /** @param list<mixed> $args */
    private function run(string $sql, array $args): PDOStatement
    {
        $st = Database::pdo()->prepare($sql);
        $st->execute($args);

        return $st;
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    private static function row(array $r): array
    {
        return [
            'id' => (int)$r['ID'],
            'name' => (string)$r['FILE_NAME'],
            'path' => (string)$r['FILE_PATH'],
            'size' => (int)$r['FILE_SIZE'],
            'status' => (string)$r['STATUS'],
            'state' => (array)json_decode((string)$r['STATE_JSON'], true),
            'stats' => (array)json_decode((string)$r['STATS_JSON'], true),
            'dt' => (int)$r['DT_UPDATE'],
        ];
    }

    /** Imports made on the screen, newest first. @return list<array<string,mixed>> */
    public function all(): array
    {
        return array_map([self::class, 'row'], $this->run("SELECT * FROM base_mem_imports WHERE OWNER_USER_ID = ? AND FILE_SIZE > 0 ORDER BY ID DESC LIMIT 20", [$this->uid])->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string,mixed> */
    public function require(int $id): array
    {
        $r = $this->run('SELECT * FROM base_mem_imports WHERE ID = ? AND OWNER_USER_ID = ?', [$id, $this->uid])->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            throw new InvalidArgumentException(t('memory.err.not_found'));
        }

        return self::row($r);
    }

    /** @return array<string,mixed> the run with this identity, created when absent */
    public function byHash(string $hash, string $name): array
    {
        $this->run('INSERT IGNORE INTO base_mem_imports (OWNER_USER_ID, FILE_HASH, FILE_NAME, DT_CREATE, DT_UPDATE) VALUES (?,?,?,?,?)', [$this->uid, $hash, mb_substr($name, 0, 190, 'UTF-8'), time(), time()]);

        return self::row($this->run('SELECT * FROM base_mem_imports WHERE OWNER_USER_ID = ? AND FILE_HASH = ?', [$this->uid, $hash])->fetch(PDO::FETCH_ASSOC));
    }

    /** @param array<string,mixed> $state @param array<string,int> $stats */
    public function save(int $id, string $status, array $state, array $stats): void
    {
        $this->run('UPDATE base_mem_imports SET STATUS = ?, STATE_JSON = ?, STATS_JSON = ?, DT_UPDATE = ? WHERE ID = ? AND OWNER_USER_ID = ?', [
            $status, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), json_encode($stats), time(), $id, $this->uid,
        ]);
    }

    // ---- upload -----------------------------------------------------------------------------

    public function file(array $run): string
    {
        return base_path($run['path']);
    }

    /** Starts an upload or continues the interrupted one of the same file. @return array{id:int,offset:int,part:int} */
    public function begin(string $name, int $size, int $modified): array
    {
        if (preg_match('/\.zip$/i', $name) !== 1) {
            throw new InvalidArgumentException(t('memory.import.err.only_zip'));
        }
        if ($size < 1 || $size > self::MAX_SIZE) {
            throw new InvalidArgumentException(t('memory.import.err.too_big'));
        }
        $run = $this->byHash(hash('sha256', "upload|{$name}|{$size}|{$modified}"), $name);
        $path = $run['path'] !== '' ? $run['path'] : 'var/memory/import/' . $this->uid . '-' . bin2hex(random_bytes(12)) . '.zip';
        $abs = base_path($path);
        $dir = dirname($abs);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException(t('memory.import.err.disk'));
        }
        $have = is_file($abs) ? (int)filesize($abs) : 0;
        $free = @disk_free_space($dir);
        if (is_float($free) && $free < ($size - $have) + $size) {
            // The archive itself and about as much again for what is taken out of it.
            throw new InvalidArgumentException(t('memory.import.err.disk'));
        }
        if ($have < $size) {
            $this->run("UPDATE base_mem_imports SET FILE_PATH = ?, FILE_SIZE = ?, STATUS = 'upload', DT_UPDATE = ? WHERE ID = ? AND OWNER_USER_ID = ?", [$path, $size, time(), $run['id'], $this->uid]);
        }

        // The part must fit into post_max_size of the host.
        return ['id' => $run['id'], 'offset' => $have, 'part' => max(262144, min(self::PART, (int)(self::iniBytes('post_max_size') * 0.9) ?: self::PART))];
    }

    private static function iniBytes(string $key): int
    {
        $v = trim((string)ini_get($key));

        return (int)$v * (['k' => 1024, 'm' => 1048576, 'g' => 1073741824][strtolower(substr($v, -1))] ?? 1);
    }

    /** Appends one part. A part sent twice or out of order is not written, the answer tells where to continue. @return array{offset:int,done:bool} */
    public function part(int $id, int $offset, string $data): array
    {
        $run = $this->require($id);
        if ($run['status'] !== 'upload' || $run['path'] === '') {
            return ['offset' => $run['size'], 'done' => true];
        }
        $h = fopen($this->file($run), 'cb');
        if ($h === false || !flock($h, LOCK_EX)) {
            throw new RuntimeException(t('memory.import.err.disk'));
        }
        @chmod($this->file($run), 0600);
        $have = (int)fstat($h)['size'];
        if ($offset === $have && $have + strlen($data) <= $run['size']) {
            fseek($h, $have);
            if (fwrite($h, $data) !== strlen($data)) {
                ftruncate($h, $have);
                fclose($h);
                throw new RuntimeException(t('memory.import.err.disk'));
            }
            $have += strlen($data);
        }
        fclose($h);
        if ($have === $run['size']) {
            $this->save($id, 'scan', [], []);
        }

        return ['offset' => $have, 'done' => $have === $run['size']];
    }

    /** The content is known now: a second upload of the same export continues the first import. @return int id to work with */
    public function identify(int $id, string $hash): int
    {
        $run = $this->require($id);
        $old = $this->run('SELECT * FROM base_mem_imports WHERE OWNER_USER_ID = ? AND FILE_HASH = ? AND ID <> ?', [$this->uid, $hash, $id])->fetch(PDO::FETCH_ASSOC);
        if (!$old) {
            $this->run('UPDATE base_mem_imports SET FILE_HASH = ? WHERE ID = ? AND OWNER_USER_ID = ?', [$hash, $id, $this->uid]);

            return $id;
        }
        $old = self::row($old);
        if ($old['path'] !== '' && $old['path'] !== $run['path']) {
            @unlink($this->file($old));
        }
        $this->run('DELETE FROM base_mem_imports WHERE ID = ? AND OWNER_USER_ID = ?', [$id, $this->uid]);
        $this->run("UPDATE base_mem_imports SET FILE_PATH = ?, FILE_SIZE = ?, STATUS = 'scan' WHERE ID = ? AND OWNER_USER_ID = ?", [$run['path'], $run['size'], $old['id'], $this->uid]);

        return $old['id'];
    }

    public function removeFile(int $id): void
    {
        $run = $this->require($id);
        if ($run['path'] !== '') {
            @unlink($this->file($run));
            $this->run("UPDATE base_mem_imports SET FILE_PATH = '' WHERE ID = ? AND OWNER_USER_ID = ?", [$id, $this->uid]);
        }
    }

    /** Cancels an import: the archive is deleted, chats already imported stay. */
    public function discard(int $id): void
    {
        $this->removeFile($id);
        // A repeated upload has no counters yet, but files of the earlier import may belong to this row.
        if ($this->require($id)['stats'] === [] && $this->files->idsOf(MemFiles::IMPORT, $id) === []) {
            $this->run('DELETE FROM base_mem_imports WHERE ID = ? AND OWNER_USER_ID = ?', [$id, $this->uid]);
        } else {
            $this->run("UPDATE base_mem_imports SET STATUS = 'cancelled' WHERE ID = ? AND OWNER_USER_ID = ?", [$id, $this->uid]);
        }
    }

    // ---- user card --------------------------------------------------------------------------

    /** Phone as it is stored in base_users: ten digits for Russian numbers. */
    private static function tel(string $s): string
    {
        $d = (string)preg_replace('/\D+/', '', $s);

        return strlen($d) === 11 && ($d[0] === '7' || $d[0] === '8') ? substr($d, 1) : $d;
    }

    /** Values of the export that differ from the card of the owner. @return array<string,array{card:string,export:string}> */
    public function profileDiff(array $run): array
    {
        $new = (array)($run['state']['overview']['profile'] ?? []);
        $u = UsersRepository::findForEdit($this->uid) ?? []; // find() leaves the birth date out
        $card = ['mail' => trim((string)($u['mail'] ?? '')), 'tel' => (string)($u['tel'] ?? ''), 'bday' => UsersRepository::bdayCivilYmd((int)($u['bday'] ?? 0))];
        $out = [];
        foreach ($card as $k => $v) {
            $n = (string)($new[$k] ?? '');
            $same = $k === 'tel' ? self::tel($n) === self::tel($v) : strcasecmp(substr($n, 0, $k === 'bday' ? 10 : 190), $v) === 0;
            if ($n !== '' && !$same) {
                $out[$k] = ['card' => $v, 'export' => $n];
            }
        }

        return $out;
    }

    /** Names typed by the owner: the export has none. @param array<string,mixed> $names project id of the export => name */
    public function setNames(int $id, array $names): void
    {
        $run = $this->require($id);
        foreach (array_keys((array)($run['state']['overview']['projects'] ?? [])) as $ext) {
            if (isset($names[$ext])) {
                $run['state']['names'][$ext] = mb_substr(trim((string)$names[$ext]), 0, 190, 'UTF-8');
            }
        }
        $this->save($id, $run['status'], $run['state'], $run['stats']);
    }

    /** @param array<string,string> $choice field => 'export' | 'card' */
    public function applyProfile(int $id, array $choice): void
    {
        $run = $this->require($id);
        $set = [];
        foreach ($this->profileDiff($run) as $k => $v) {
            if (($choice[$k] ?? '') === 'export') {
                $set[$k] = $k === 'bday' ? (int)strtotime(substr($v['export'], 0, 10) . ' 12:00:00') : ($k === 'tel' ? self::tel($v['export']) : $v['export']);
            }
        }
        if (isset($set['tel']) && strlen($set['tel']) !== 10) {
            throw new InvalidArgumentException(t('memory.import.err.tel'));
        }
        if ($set !== []) {
            UsersRepository::update($this->uid, $set);
        }
        unset($run['state']['overview']['profile']); // decided: no second copy of contacts is kept
        $this->save($id, $run['status'], $run['state'], $run['stats']);
    }
}
