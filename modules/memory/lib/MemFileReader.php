<?php
declare(strict_types=1);

/**
 * What a model gets from files of a chat. The files of the latest questions go with the talk: pictures as reduced copies
 * without metadata, PDF as text, its scanned pages as pictures. Older ones are one line with a description, and the model
 * opens them again with the tool `memory.file.view`.
 */
final class MemFileReader
{
    /** Files of one question. */
    public const MAX_FILES = 4;
    private const MAX_IMAGE_BYTES = 40 * 1048576;
    private const IMAGES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    /** Longest side of a picture for a model. */
    private const EDGE = 2048;
    /** Questions with files shown in full, and the limits of one request. */
    private const RECENT = 3;
    public const MAX_PICTURES = 10;
    private const MAX_CHARS = 60000;
    /** Characters of a document that take part in the search. */
    private const INDEX_CHARS = 100000;
    private const CACHE = 'var/memory/view';
    private const CACHE_DAYS = 14;

    private MemScope $scope;
    private int $uid;

    public function __construct(MemScope $scope)
    {
        $this->scope = $scope;
        $this->uid = $scope->ownerId();
    }

    public static function ready(): bool
    {
        return MemFiles::ready() && Database::tableExists('base_mem_files');
    }

    /** @param list<mixed> $args */
    private function run(string $sql, array $args): PDOStatement
    {
        $st = Database::pdo()->prepare($sql);
        $st->execute($args);

        return $st;
    }

    // ---- taking files -----------------------------------------------------------------------

    /**
     * Files of a browser form (`files[]`) as a flat list.
     *
     * @param mixed $f element of $_FILES
     * @return list<array{path:string,name:string}>
     */
    public static function uploaded($f): array
    {
        $out = [];
        foreach (is_array($f['error'] ?? null) ? $f['error'] : [] as $i => $err) {
            if ($err === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $path = (string)($f['tmp_name'][$i] ?? '');
            if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($path)) {
                throw new InvalidArgumentException(t(in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'memory.files.err.big' : 'memory.files.err.upload', ['mb' => (string)(int)ini_get('upload_max_filesize')]));
            }
            $out[] = ['path' => $path, 'name' => (string)($f['name'][$i] ?? '')];
        }

        return $out;
    }

    /**
     * Reads the files before anything is stored, so that a refused one leaves no trace in the chat.
     *
     * @param list<array{path:string,name:string}> $files
     * @param bool $sees the model of the chat accepts pictures
     * @return list<array{path:string,name:string,image:bool,pages:array<int,string>}>
     */
    public static function check(array $files, bool $sees): array
    {
        if ($files === []) {
            return [];
        }
        if (!self::ready()) {
            throw new InvalidArgumentException(t('memory.files.err.off'));
        }
        if (count($files) > self::MAX_FILES) {
            throw new InvalidArgumentException(t('memory.files.err.many', ['n' => (string)self::MAX_FILES]));
        }
        $out = [];
        foreach ($files as $f) {
            $mime = strtolower((string)(new finfo(FILEINFO_MIME_TYPE))->file($f['path']));
            $name = mb_substr(trim((string)preg_replace('/[\p{C}\[\]\/\\\\]+/u', ' ', $f['name'])), 0, 200, 'UTF-8');
            $image = in_array($mime, self::IMAGES, true);
            if (!$image && $mime !== 'application/pdf') {
                throw new InvalidArgumentException(t('memory.files.err.type', ['name' => $name]));
            }
            $max = $image ? self::MAX_IMAGE_BYTES : MemPdf::MAX_BYTES;
            if ((int)filesize($f['path']) > $max) {
                throw new InvalidArgumentException(t('memory.files.err.big', ['mb' => (string)intdiv($max, 1048576)]));
            }
            if ($image && !is_array(@getimagesize($f['path']))) {
                throw new InvalidArgumentException(t('memory.files.err.picture', ['name' => $name]));
            }
            $pages = $image ? [] : MemPdf::text($f['path']);
            if (!$sees && ($image || array_filter($pages) === [])) {
                throw new InvalidArgumentException(t('memory.files.err.blind'));
            }
            $out[] = ['path' => $f['path'], 'name' => $name !== '' ? $name : ($image ? 'image' : 'document.pdf'), 'image' => $image, 'pages' => $pages];
        }

        return $out;
    }

    /**
     * Pictures and PDF text of a turn that does not keep the files (a group question).
     *
     * @param list<array{path:string,name:string,image:bool,pages:array<int,string>}> $files result of check()
     * @return list<array<string,mixed>>
     */
    public static function shown(array $files, string $text): array
    {
        $out = [];
        $pictures = 0;
        $chars = self::MAX_CHARS;
        foreach ($files as $f) {
            $out[] = ['type' => 'text', 'text' => '[file: ' . $f['name'] . ']'];
            if (!empty($f['image'])) {
                $url = $pictures < self::MAX_PICTURES ? self::localPicture((string)$f['path'], self::mimeOf((string)$f['path'])) : '';
                if ($url !== '') {
                    $pictures++;
                    $out[] = ['type' => 'image_url', 'image_url' => ['url' => $url]];
                }
                continue;
            }
            foreach ($f['pages'] as $n => $pageText) {
                $pageText = (string)$pageText;
                if ($pageText !== '') {
                    if (mb_strlen($pageText, 'UTF-8') > $chars) {
                        $pageText = mb_substr($pageText, 0, $chars, 'UTF-8');
                    }
                    $chars -= mb_strlen($pageText, 'UTF-8');
                    $out[] = ['type' => 'text', 'text' => '--- page ' . (int)$n . " ---\n" . $pageText];
                    if ($chars < 1) {
                        break;
                    }
                    continue;
                }
                if ($pictures >= self::MAX_PICTURES) {
                    continue;
                }
                $drawn = MemPdf::page((string)$f['path'], (int)$n);
                $url = $drawn !== '' ? self::localPicture($drawn, 'image/jpeg') : '';
                if ($drawn !== '') {
                    @unlink($drawn);
                }
                if ($url !== '') {
                    $pictures++;
                    $out[] = ['type' => 'text', 'text' => '--- page ' . (int)$n . ' (a scan, shown below) ---'];
                    $out[] = ['type' => 'image_url', 'image_url' => ['url' => $url]];
                }
            }
        }
        if ($text !== '') {
            $out[] = ['type' => 'text', 'text' => $text];
        }

        return $out;
    }

    /** Reduced copy of a local picture as a data URI; '' = cannot be drawn. */
    private static function localPicture(string $path, string $mime): string
    {
        $small = class_exists('MediaImage', false) ? MediaImage::reduced($path, $mime, self::EDGE, 85) : '';
        if ($small === '') {
            return '';
        }
        $jpeg = (string)@file_get_contents($small);
        @unlink($small);

        return $jpeg !== '' ? 'data:image/jpeg;base64,' . base64_encode($jpeg) : '';
    }

    private static function mimeOf(string $path): string
    {
        $mime = strtolower((string)(new finfo(FILEINFO_MIME_TYPE))->file($path));

        return $mime !== '' ? $mime : 'image/jpeg';
    }

    /** A question of its own for files sent without words. @param list<array{image:bool}> $files result of check() */
    public static function question(array $files): string
    {
        $pictures = count(array_filter($files, static fn(array $f): bool => $f['image']));

        return $files === [] ? '' : t($pictures === count($files) ? 'memory.files.ask.picture' : 'memory.files.ask.document');
    }

    /** @param list<array{path:string,name:string,image:bool,pages:array<int,string>}> $files result of check() */
    public function save(int $messageId, array $files): void
    {
        if ($files === []) {
            return;
        }
        $store = new MemFiles($this->scope);
        foreach ($files as $f) {
            $id = $store->add($messageId, $f['path'], $f['name'], $f['image']);
            $this->keep($id, $messageId, $f['pages']);
        }
        $this->index($messageId);
    }

    /** @param array<int,string> $pages */
    private function keep(int $id, int $messageId, array $pages): void
    {
        $text = trim(implode("\n", $pages));
        // A text document describes itself; pictures and scans wait for the model (describe()).
        $this->run(
            'REPLACE INTO base_mem_files (ATTACHMENT_ID, OWNER_USER_ID, MESSAGE_ID, STATUS, PAGES, ABOUT, TEXT_JSON, DT) VALUES (?,?,?,?,?,?,?,?)',
            [
                $id, $this->uid, $messageId, $text !== '' ? 'done' : 'new', count($pages),
                $text !== '' ? mb_substr((string)preg_replace('/\s+/u', ' ', $text), 0, 300, 'UTF-8') : null,
                $pages !== [] ? (string)json_encode($pages, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null, time(),
            ]
        );
    }

    /** The same files for a new version of the question. */
    public function copy(int $fromMessage, int $toMessage): void
    {
        $rows = $this->files([$fromMessage])[$fromMessage] ?? [];
        $store = new MemFiles($this->scope);
        foreach ($rows as $r) {
            if ((string)$r['STORAGE_PATH'] === '') {
                continue;
            }
            $id = $store->duplicate((int)$r['ID'], $toMessage);
            $this->run(
                'INSERT INTO base_mem_files SELECT ?, OWNER_USER_ID, ?, STATUS, PAGES, ABOUT, TEXT_JSON, DT FROM base_mem_files WHERE ATTACHMENT_ID = ? AND OWNER_USER_ID = ?',
                [$id, $toMessage, (int)$r['ID'], $this->uid]
            );
        }
        if ($rows !== []) {
            $this->index($toMessage);
        }
    }

    /** Puts the message with the contents of its files into the search. */
    private function index(int $messageId): void
    {
        $store = new MemStore($this->scope);
        $m = $store->message($messageId);
        if ($m === null) {
            return;
        }
        $text = (string)$m['content'];
        foreach ($this->files([$messageId])[$messageId] ?? [] as $r) {
            $body = trim(implode("\n\n", self::pages($r)));
            $text .= "\n\n[file {$r['ID']}: {$r['ORIGINAL_NAME']}]\n" . ($body !== '' ? $body : (string)$r['ABOUT']);
        }
        MemStore::tx(static fn(): int => $store->indexMessage($messageId, (int)$m['chat_id'], (string)$m['role'], mb_substr($text, 0, self::INDEX_CHARS, 'UTF-8'), (int)$m['dt'], !empty($m['active'])));
    }

    // ---- what the model sees ------------------------------------------------------------------

    /**
     * @param list<int> $messages
     * @return array<int,list<array<string,mixed>>> attachments with ABOUT, PAGES, TEXT_JSON by message id
     */
    private function files(array $messages): array
    {
        $out = [];
        if ($messages === [] || !self::ready()) {
            return $out;
        }
        foreach ($this->run(
            "SELECT a.*, f.STATUS, f.PAGES, f.ABOUT, f.TEXT_JSON FROM base_media_attachments a
             LEFT JOIN base_mem_files f ON f.ATTACHMENT_ID = a.ID AND f.OWNER_USER_ID = a.ID_AUTHOR
             WHERE a.OWNER_TABLE = 'base_mem_messages' AND a.ID_AUTHOR = ? AND a.VISIBILITY = 2 AND a.OWNER_ID IN (" . implode(',', array_map('intval', $messages)) . ') ORDER BY a.ID',
            [$this->uid]
        )->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['OWNER_ID']][] = $r;
        }

        return $out;
    }

    /** @param array<string,mixed> $r @return array<int,string> */
    private static function pages(array $r): array
    {
        return array_map('strval', (array)json_decode((string)($r['TEXT_JSON'] ?? ''), true));
    }

    /** @param array<string,mixed> $r */
    private static function isPicture(array $r): bool
    {
        return in_array((string)$r['MIME'], self::IMAGES, true);
    }

    /**
     * Adds `parts` to the messages that have files: strings and {file, page} for pictures (see picture()).
     *
     * @param list<array<string,mixed>> $history messages with `id`
     * @return list<array<string,mixed>>
     */
    public function attach(array $history, bool $sees): array
    {
        $files = $this->files(array_values(array_filter(array_map(static fn(array $m): int => (int)($m['id'] ?? 0), $history))));
        if ($files === []) {
            return $history;
        }
        $budget = ['pictures' => $sees ? self::MAX_PICTURES : 0, 'chars' => self::MAX_CHARS];
        $recent = 0;
        for ($i = count($history) - 1; $i >= 0; $i--) {
            $own = $files[(int)($history[$i]['id'] ?? 0)] ?? [];
            if ($own === []) {
                continue;
            }
            $full = $history[$i]['role'] === 'user' && $recent++ < self::RECENT;
            $parts = [];
            foreach ($own as $r) {
                $parts = array_merge($parts, $full && (string)$r['STORAGE_PATH'] !== '' ? $this->read($r, 1, $budget) : [self::line($r)]);
            }
            $history[$i]['parts'] = $parts;
        }

        return $history;
    }

    /** @param array<string,mixed> $r */
    private static function line(array $r, string $note = ''): string
    {
        $about = trim((string)($r['ABOUT'] ?? ''));

        return "[file {$r['ID']}: {$r['ORIGINAL_NAME']}" . ((int)($r['PAGES'] ?? 0) > 0 ? ", {$r['PAGES']} pages" : '') . $note . ']'
            . ($note === '' && $about !== '' ? ' ' . $about : '');
    }

    /**
     * The file from page $from on, as much as fits.
     *
     * @param array<string,mixed> $r
     * @param array{pictures:int,chars:int} $budget what is left of the request
     * @return list<string|array{file:int,page:int}>
     */
    private function read(array $r, int $from, array &$budget): array
    {
        $id = (int)$r['ID'];
        if (self::isPicture($r)) {
            if ($budget['pictures'] < 1) {
                return [self::line($r)];
            }
            $budget['pictures']--;

            return [self::line($r, ', shown below'), ['file' => $id, 'page' => 0]];
        }
        if ((string)$r['MIME'] !== 'application/pdf') {
            return [self::line($r)];
        }
        $pages = self::pages($r);
        if ($pages === []) {
            // A document of an imported chat is read when it is needed for the first time.
            $pages = $this->withFile($r, static fn(string $path): array => MemPdf::text($path));
            $this->keep($id, (int)$r['OWNER_ID'], $pages);
            $r['PAGES'] = count($pages);
        }
        $out = [];
        $shown = [];
        for ($n = max(1, $from); $n <= count($pages); $n++) {
            $text = $pages[$n] ?? '';
            if ($text === '') {
                if ($budget['pictures'] > 0) {
                    $budget['pictures']--;
                    $shown[] = $n;
                    array_push($out, "--- page {$n} (a scan, shown below) ---", ['file' => $id, 'page' => $n]);
                }
                continue;
            }
            if ($budget['chars'] === self::MAX_CHARS) {
                $text = mb_substr($text, 0, self::MAX_CHARS, 'UTF-8');
            }
            if (mb_strlen($text, 'UTF-8') > $budget['chars']) {
                break;
            }
            $budget['chars'] -= mb_strlen($text, 'UTF-8');
            $shown[] = $n;
            $out[] = "--- page {$n} ---\n" . $text;
        }
        $note = $shown === [] ? ', not shown here' : ', shown below: pages ' . self::ranges($shown);
        $rest = array_diff(range(1, count($pages)), $shown, $from > 1 ? range(1, $from - 1) : []);
        if ($rest !== []) {
            $note .= '. You have not read pages ' . self::ranges($rest) . ": say so, and call memory.file.view with id={$id} and from=" . min($rest) . ' when they are needed';
        }

        return array_merge([self::line($r, $note)], $out);
    }

    /** 1, 2, 3, 7 → "1-3, 7". @param array<int> $pages ascending */
    private static function ranges(array $pages): string
    {
        $out = [];
        foreach ($pages as $n) {
            $last = count($out) - 1;
            if ($last >= 0 && $out[$last][1] === $n - 1) {
                $out[$last][1] = $n;
            } else {
                $out[] = [$n, $n];
            }
        }

        return implode(', ', array_map(static fn(array $r): string => $r[0] === $r[1] ? (string)$r[0] : $r[0] . '-' . $r[1], $out));
    }

    /**
     * An own file opened by a tool.
     *
     * @return array{name:string,pages:int,parts:list<string|array{file:int,page:int}>,chat:array<string,mixed>}
     */
    public function open(int $id, int $from): array
    {
        $r = self::ready() ? $this->run(
            "SELECT a.*, f.PAGES, f.ABOUT, f.TEXT_JSON, m.CHAT_ID FROM base_media_attachments a
             JOIN base_mem_messages m ON m.ID = a.OWNER_ID AND m.OWNER_USER_ID = a.ID_AUTHOR
             LEFT JOIN base_mem_files f ON f.ATTACHMENT_ID = a.ID AND f.OWNER_USER_ID = a.ID_AUTHOR
             WHERE a.ID = ? AND a.OWNER_TABLE = 'base_mem_messages' AND a.ID_AUTHOR = ? AND a.VISIBILITY = 2",
            [$id, $this->uid]
        )->fetch(PDO::FETCH_ASSOC) : false;
        if (!is_array($r) || (string)$r['STORAGE_PATH'] === '') {
            throw new InvalidArgumentException(t('memory.err.not_found'));
        }
        $budget = ['pictures' => self::MAX_PICTURES, 'chars' => self::MAX_CHARS];
        $parts = $this->read($r, $from, $budget);

        return [
            'name' => (string)$r['ORIGINAL_NAME'],
            'pages' => (int)$r['PAGES'],
            'parts' => $parts,
            'chat' => (new MemStore($this->scope))->requireChat((int)$r['CHAT_ID']),
        ];
    }

    /** Content of a message in the format of the model. @param list<string|array{file:int,page:int}> $parts @return list<array<string,mixed>> */
    public function content(string $text, array $parts): array
    {
        $out = [];
        $pictures = 0;
        foreach ($parts as $p) {
            // Several files opened by tools at once may exceed the budget of a single one.
            $url = is_array($p) && $pictures++ < self::MAX_PICTURES * 2 ? $this->picture((int)$p['file'], (int)$p['page']) : '';
            $out[] = $url !== ''
                ? ['type' => 'image_url', 'image_url' => ['url' => $url]]
                : ['type' => 'text', 'text' => is_string($p) ? $p : '(this picture could not be opened)'];
        }
        if ($text !== '') {
            $out[] = ['type' => 'text', 'text' => $text];
        }

        return $out;
    }

    /** Reduced copy of a picture or of a PDF page as a data URI; '' = cannot be drawn. */
    private function picture(int $id, int $page): string
    {
        $r = $this->run('SELECT * FROM base_media_attachments WHERE ID = ? AND ID_AUTHOR = ? AND VISIBILITY = 2', [$id, $this->uid])->fetch(PDO::FETCH_ASSOC);
        if (!is_array($r)) {
            return '';
        }
        $cached = base_path(self::CACHE . '/' . $this->uid . '-' . substr((string)$r['SHA256'], 0, 40) . '-' . $page . '.jpg');
        if (!is_file($cached)) {
            try {
                $made = $this->withFile($r, static function (string $path) use ($page, $r): string {
                    $drawn = $page > 0 ? MemPdf::page($path, $page) : $path;
                    $small = $drawn !== '' ? MediaImage::reduced($drawn, $page > 0 ? 'image/jpeg' : (string)$r['MIME'], self::EDGE, 85) : '';
                    if ($page > 0 && $drawn !== '') {
                        @unlink($drawn);
                    }

                    return $small;
                });
            } catch (Throwable $e) {
                $made = '';
            }
            if ($made === '') {
                return '';
            }
            if (!is_dir(dirname($cached))) {
                @mkdir(dirname($cached), 0750, true);
            }
            if (!@rename($made, $cached)) {
                $cached = $made;
            }
        }
        $jpeg = (string)@file_get_contents($cached);
        if (isset($made) && $cached === $made) {
            @unlink($made);
        }

        return $jpeg !== '' ? 'data:image/jpeg;base64,' . base64_encode($jpeg) : '';
    }

    /** @param array<string,mixed> $r @return mixed */
    private function withFile(array $r, callable $fn)
    {
        $store = MediaStore::make();
        $path = $store->materialize((string)$r['STORAGE_PATH']);
        try {
            return $fn($path);
        } finally {
            if ($store->isTempMaterialized($path)) {
                @unlink($path);
            }
        }
    }

    // ---- descriptions -------------------------------------------------------------------------

    public static function register(): void
    {
        Cron::register('memory.files', [
            'module' => 'memory',
            'label' => 'memory.cron.files',
            'every' => 5,
            'handler' => static fn(): array => self::nextDescriptions(),
        ]);
    }

    /** Describes new pictures with the model of their chat: the words by which they are found later. @return array<string,mixed> */
    private static function nextDescriptions(): array
    {
        if (!self::ready()) {
            return ['done' => 0];
        }
        foreach (glob(base_path(self::CACHE . '/*.jpg')) ?: [] as $f) {
            if ((int)filemtime($f) < time() - self::CACHE_DAYS * 86400) {
                @unlink($f);
            }
        }
        $done = 0;
        $until = microtime(true) + 30;
        $rows = Database::pdo()->query(
            "SELECT f.ATTACHMENT_ID, f.OWNER_USER_ID, f.MESSAGE_ID FROM base_mem_files f WHERE f.STATUS = 'new' AND f.DT > " . (time() - 86400) . ' ORDER BY f.ATTACHMENT_ID DESC LIMIT 20'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            if (microtime(true) > $until) {
                break;
            }
            $done += (int)Auth::runAs((int)$r['OWNER_USER_ID'], static fn(): bool => (new self(MemScope::current()))->describe((int)$r['ATTACHMENT_ID'], (int)$r['MESSAGE_ID']));
        }

        return ['done' => $done];
    }

    /** @return bool false = not now: the model of the chat is not allowed or cannot see */
    public function describe(int $id, int $messageId): bool
    {
        $file = $this->open($id, 1);
        $profile = (string)$file['chat']['profile'];
        if (!LlmConfig::seesImages($profile) || (LlmConfig::isExternal($profile) && empty($file['chat']['egress_allowed']))) {
            return false;
        }
        $r = LlmClient::complete(
            [['role' => 'user', 'content' => $this->content(t('memory.files.describe', ['language' => MemRefresh::language()]), array_slice(array_values(array_filter($file['parts'], 'is_array')), 0, 3))]],
            ['profile' => $profile, 'max_tokens' => 700, 'timeout' => 60, 'temperature' => 0.0]
        );
        $about = trim((string)$r['text']);
        if (!$r['ok'] || $about === '') {
            return false;
        }
        $this->run("UPDATE base_mem_files SET ABOUT = ?, STATUS = 'done' WHERE ATTACHMENT_ID = ? AND OWNER_USER_ID = ?", [mb_substr($about, 0, 3000, 'UTF-8'), $id, $this->uid]);
        $this->index($messageId);

        return true;
    }
}
