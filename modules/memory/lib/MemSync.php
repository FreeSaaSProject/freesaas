<?php
declare(strict_types=1);

/**
 * "Save this conversation": an outside assistant (any model connected over MCP) sends the messages of the chat it is
 * in, only what is missing here is added. Rows carry the prefix below until an export of the same
 * conversation arrives: MemImporter then takes them over instead of adding a second copy.
 */
final class MemSync
{
    public const PREFIX = 'sync-';
    public const MAX_MESSAGES = 100;
    private const MAX_CHARS = 400000;
    private const TAIL = 200;
    /** One answer with news; a tool result over MCP has a size limit of its own. */
    private const NEWS_BYTES = 40000;
    /** Shorter coincidences ("yes", "thanks") prove nothing. */
    private const SOLID = 20;

    private MemStore $store;
    private int $uid;

    public function __construct(MemScope $scope)
    {
        $this->store = new MemStore($scope);
        $this->uid = $scope->ownerId();
    }

    /**
     * Chats this conversation can be, best first. A phrase of the user found in a chat is stronger than its title.
     *
     * @param list<string> $phrases messages of the user, word for word
     * @return array{chat_id:int,candidates:list<array<string,mixed>>} chat_id 0 = nobody can tell for sure
     */
    public function find(string $title, string $project, array $phrases): array
    {
        $names = array_column($this->store->projects(), 'name', 'id');
        $title = self::plain($title);
        $project = self::plain($project);
        $byText = $this->byPhrases($phrases);
        $found = [];
        foreach ($this->allChats() as $c) {
            $id = (int)$c['ID'];
            $t = self::plain((string)$c['TITLE']);
            $score = 4 * ($byText[$id] ?? 0);
            if ($title !== '' && $t !== '') {
                $score += $t === $title ? 3 : (self::contains($t, $title) ? 1.5 : (self::alike($t, $title) >= 0.6 ? 1 : 0));
            }
            if ($score <= 0) {
                continue;
            }
            $p = self::plain((string)($names[(int)$c['PROJECT_ID']] ?? ''));
            $score += $project !== '' && $p !== '' ? ($p === $project ? 1 : (self::contains($p, $project) ? 0.5 : 0)) : 0;
            $found[] = [
                'chat_id' => $id,
                'title' => (string)$c['TITLE'],
                'project' => (string)($names[(int)$c['PROJECT_ID']] ?? ''),
                'updated' => date('Y-m-d H:i', (int)$c['DT_UPDATE']),
                'score' => $score,
            ];
        }
        usort($found, static fn (array $a, array $b): int => [$b['score'], $b['updated']] <=> [$a['score'], $a['updated']]);
        // Sure = the exact title or a phrase, and nothing else fits as well.
        $sure = $found !== [] && $found[0]['score'] >= 3 && (!isset($found[1]) || $found[1]['score'] < $found[0]['score']);
        $id = $sure ? $found[0]['chat_id'] : 0;

        return ['chat_id' => $id, 'candidates' => array_map(static function (array $f): array {
            unset($f['score']);

            return $f;
        }, array_slice($found, 0, 5))];
    }

    /** The end of the stored chat: the outside assistant continues after it. @return list<array{role:string,text:string}> */
    public function tail(int $chatId): array
    {
        $this->store->requireChat($chatId);

        return array_map(static fn (array $m): array => [
            'role' => (string)$m['role'],
            'text' => mb_strlen($m['content'], 'UTF-8') > 400 ? mb_substr($m['content'], 0, 400, 'UTF-8') . '…' : (string)$m['content'],
        ], array_slice($this->spoken($chatId), -4));
    }

    /** Messages written here after the last one brought from outside: the outside assistant has not seen them. */
    public function newsCount(int $chatId): int
    {
        $list = $this->spoken($chatId);

        return count($list) - 1 - self::lastOutside($list);
    }

    /**
     * What was said here since the outside assistant was last in this chat, oldest first.
     *
     * @param list<string> $phrases its latest messages, word for word: a match later than the last saved one wins
     * @param int $after continue after this message id (next part of a long answer)
     * @return array{messages:list<array{id:int,role:string,at:string,text:string}>,left:int,after:int}
     */
    public function news(int $chatId, array $phrases, int $after = 0): array
    {
        $chat = $this->store->requireChat($chatId);
        if (empty($chat['egress_allowed'])) {
            throw new InvalidArgumentException(t('memory.sync.err.closed'));
        }
        $list = $this->spoken($chatId);
        $from = self::lastOutside($list) + 1;
        if ($after > 0) {
            $from = count(array_filter($list, static fn (array $m): bool => (int)$m['id'] <= $after));
        } else {
            $phrases = array_filter($phrases, static fn (string $p): bool => mb_strlen(self::plain($p), 'UTF-8') >= self::SOLID);
            for ($i = count($list) - 1; $i >= $from; $i--) {
                foreach ($phrases as $p) {
                    if (self::same($p, (string)$list[$i]['content'])) {
                        $from = $i + 1; // loaded there earlier
                        break 2;
                    }
                }
            }
        }
        $out = [];
        $bytes = 0;
        foreach (array_slice($list, $from) as $m) {
            $text = mb_strcut((string)$m['content'], 0, self::NEWS_BYTES, 'UTF-8');
            $bytes += strlen($text);
            if ($out !== [] && $bytes > self::NEWS_BYTES) {
                break;
            }
            $out[] = ['id' => (int)$m['id'], 'role' => (string)$m['role'], 'at' => date('Y-m-d H:i', (int)$m['dt']), 'text' => $text];
        }

        return ['messages' => $out, 'left' => count($list) - $from - count($out), 'after' => $out !== [] ? (int)end($out)['id'] : $after];
    }

    /** Position of the last message that came from an export or from save; -1 = the whole chat was written here. @param list<array<string,mixed>> $list */
    private static function lastOutside(array $list): int
    {
        for ($i = count($list) - 1; $i >= 0 && (string)$list[$i]['src_hash'] === ''; $i--) {
            continue;
        }

        return $i;
    }

    /** A chat the export does not know yet. */
    public function create(string $title, string $project): int
    {
        $pid = 0;
        if (trim($project) !== '') {
            foreach ($this->store->projects() as $p) {
                if (self::plain((string)$p['name']) === self::plain($project)) {
                    $pid = (int)$p['id'];
                }
            }
            if ($pid < 1) {
                throw new InvalidArgumentException(t('memory.sync.err.project', ['name' => $project]));
            }
        }
        if (trim($title) === '') {
            throw new InvalidArgumentException(t('memory.sync.err.title'));
        }
        $id = $this->store->createChat($title, $pid, class_exists('AssistantChats', false) && AssistantChats::egressAll());
        Database::pdo()->prepare("UPDATE base_mem_chats SET SOURCE = 'mcp', EXT_ID = ? WHERE ID = ? AND OWNER_USER_ID = ?")
            ->execute([self::PREFIX . bin2hex(random_bytes(12)), $id, $this->uid]);

        return $id;
    }

    /**
     * Adds what the chat does not have yet.
     *
     * @param list<array{role:string,text:string}> $messages in the order of the conversation
     * @return array{added:int,known:int}
     */
    public function append(int $chatId, array $messages): array
    {
        $this->store->requireChat($chatId);
        $all = array_slice($this->spoken($chatId), -self::TAIL);
        // Messages written here in between are not part of the conversation outside, unless it has loaded them.
        $outside = array_filter($all, static fn (array $m): bool => (string)$m['src_hash'] !== '');
        $from = null;
        $error = null;
        foreach (count($outside) === count($all) ? [$all] : [$all, $outside] as $rows) {
            $have = array_map(static fn (array $m): array => ['role' => (string)$m['role'], 'text' => (string)$m['content']], array_values($rows));
            try {
                $from = max((int)$from, self::firstNew($have, $messages));
            } catch (InvalidArgumentException $e) {
                $error = $e;
            }
        }
        if ($error !== null && (int)$from === 0) {
            throw $error;
        }
        $from = (int)$from;
        $new = array_slice($messages, $from);
        if ($new === []) {
            return ['added' => 0, 'known' => $from];
        }
        MemStore::tx(function () use ($chatId, $new): void {
            $st = Database::pdo()->prepare('UPDATE base_mem_messages SET EXT_ID = ?, SRC_HASH = ? WHERE ID = ? AND OWNER_USER_ID = ?');
            foreach ($new as $m) {
                $id = $this->store->addMessage($chatId, $m['role'], $m['text']);
                // The hash marks the row as brought from outside, an import must not take it for a continuation written here.
                $st->execute([self::PREFIX . bin2hex(random_bytes(12)), sha1($m['text']), $id, $this->uid]);
            }
        });

        return ['added' => count($new), 'known' => $from];
    }

    /** Checks what came from outside. @param mixed $raw @return list<array{role:string,text:string}> */
    public static function messages($raw): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        $out = [];
        $chars = 0;
        foreach (is_array($raw) ? $raw : [] as $m) {
            $role = is_array($m) ? (string)($m['role'] ?? '') : '';
            $text = is_array($m) && is_scalar($m['text'] ?? $m['content'] ?? null) ? trim((string)($m['text'] ?? $m['content'])) : '';
            if ($text === '') {
                continue;
            }
            if (!in_array($role, ['user', 'assistant'], true)) {
                throw new InvalidArgumentException(t('memory.sync.err.role'));
            }
            $chars += mb_strlen($text, 'UTF-8');
            $out[] = ['role' => $role, 'text' => $text];
        }
        if ($out === []) {
            throw new InvalidArgumentException(t('memory.sync.err.empty'));
        }
        if (count($out) > self::MAX_MESSAGES || $chars > self::MAX_CHARS) {
            throw new InvalidArgumentException(t('memory.sync.err.many', ['n' => (string)self::MAX_MESSAGES]));
        }

        return $out;
    }

    /**
     * Index of the first sent message the chat does not have. The sent part and the end of the chat must
     * overlap: the same question asked in the middle of an old chat is a new message, not a known one.
     *
     * @param list<array{role:string,text:string}> $have
     * @param list<array{role:string,text:string}> $sent
     */
    public static function firstNew(array $have, array $sent): int
    {
        $prep = static fn (array $list): array => array_map(static fn (array $m): array => ['role' => $m['role']] + self::print($m['text']), $list);
        [$h, $s] = [$prep($have), $prep($sent)];
        [$hn, $sn] = [count($h), count($s)];
        $best = 0;
        $seen = [];
        $run = [];
        for ($i = 0; $i < $sn; $i++) {
            $next = [];
            for ($j = 0; $j < $hn; $j++) {
                if ($s[$i]['role'] !== $h[$j]['role'] || !self::samePrint($s[$i], $h[$j])) {
                    continue;
                }
                [$len, $chars] = $run[$j - 1] ?? [0, 0];
                $next[$j] = [++$len, $chars += mb_strlen($s[$i]['plain'], 'UTF-8')];
                if ($chars >= self::SOLID) {
                    $seen[$i] = true;
                }
                $gap = $hn - 1 - $j;
                if ($gap === 0 || ($gap <= 2 && $len >= 3) || ($i === $sn - 1 && $len === $sn && $chars >= self::SOLID)) {
                    $best = max($best, $i + 1);
                }
            }
            $run = $next;
        }
        // Mostly known, yet the ends do not meet: adding would double the chat.
        $doubled = count(array_filter(array_keys($seen), static fn (int $i): bool => $i >= $best));
        if ($doubled >= 3 && $doubled * 2 >= $sn - $best) {
            throw new InvalidArgumentException(t('memory.sync.err.overlap'));
        }

        return $best;
    }

    /** The same message, even when it was retyped with small differences. */
    public static function same(string $a, string $b): bool
    {
        return self::samePrint(self::print($a), self::print($b));
    }

    /** @return array{plain:string,words:array<string,true>} */
    private static function print(string $text): array
    {
        $plain = self::plain((string)preg_replace('/^\[file: [^\]\n]*\]$/mu', '', $text));

        return ['plain' => $plain, 'words' => array_fill_keys(explode(' ', $plain), true)];
    }

    /** @param array{plain:string,words:array<string,true>} $a @param array{plain:string,words:array<string,true>} $b */
    private static function samePrint(array $a, array $b): bool
    {
        if ($a['plain'] === '' || $b['plain'] === '') {
            return false;
        }
        if ($a['plain'] === $b['plain']) {
            return true;
        }
        [$n, $m] = [count($a['words']), count($b['words'])];
        if (min($n, $m) < 8 || min($n, $m) / max($n, $m) < 0.6) {
            return false;
        }
        $both = count(array_intersect_key($a['words'], $b['words']));

        return $both / ($n + $m - $both) >= 0.75;
    }

    /** Letters and digits only: markup, emoji and punctuation change when a text is retyped. */
    private static function plain(string $text): string
    {
        return trim((string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', str_replace('ё', 'е', mb_strtolower($text, 'UTF-8'))));
    }

    private static function contains(string $a, string $b): bool
    {
        return mb_strlen($b, 'UTF-8') >= 4 && strpos(' ' . $a . ' ', ' ' . $b . ' ') !== false;
    }

    private static function alike(string $a, string $b): float
    {
        [$x, $y] = [array_unique(explode(' ', $a)), array_unique(explode(' ', $b))];
        $both = count(array_intersect($x, $y));

        return $both / (count($x) + count($y) - $both);
    }

    /** @return list<array<string,mixed>> what people see in the chat, oldest first */
    private function spoken(int $chatId): array
    {
        return array_values(array_filter($this->store->messages($chatId), static fn (array $m): bool => !empty($m['indexable'])
            && in_array($m['role'], ['user', 'assistant'], true) && trim((string)$m['content']) !== ''));
    }

    /** @return list<array<string,mixed>> */
    private function allChats(): array
    {
        $st = Database::pdo()->prepare('SELECT ID, PROJECT_ID, TITLE, DT_UPDATE FROM base_mem_chats WHERE OWNER_USER_ID = ?');
        $st->execute([$this->uid]);

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** How many of the phrases each chat has. @param list<string> $phrases @return array<int,int> */
    private function byPhrases(array $phrases): array
    {
        $out = [];
        $st = Database::pdo()->prepare("SELECT DISTINCT CHAT_ID FROM base_mem_messages WHERE OWNER_USER_ID = ? AND ROLE = 'user' AND CONTENT LIKE ? LIMIT 50");
        foreach (array_slice($phrases, 0, 5) as $p) {
            $p = trim($p);
            if (mb_strlen($p, 'UTF-8') < self::SOLID) {
                continue;
            }
            $st->execute([$this->uid, addcslashes(mb_substr($p, 0, 80, 'UTF-8'), '%_\\') . '%']);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $out[(int)$id] = ($out[(int)$id] ?? 0) + 1;
            }
        }

        return $out;
    }
}
