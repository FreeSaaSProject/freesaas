<?php
declare(strict_types=1);

/**
 * Which chat and project a person talks to in the messenger, and the menu to switch them there.
 * The choice is kept per user, so it is the same in every messenger. Without separate chats (module
 * `memory`) place() is null and the bot stays in the shared dialog. Call inside Auth::runAs().
 */
final class AssistantBotChats
{
    private const PREF = 'assistant.bot_place';
    private const PER_PAGE = 8;
    private const HISTORY_PAGE = 6;
    private const HISTORY_CLIP = 500;

    /** @return array{dialog:bool,chat:?array<string,mixed>,project:?array<string,mixed>}|null chat null and dialog false = a new chat starts with the next message */
    public static function place(): ?array
    {
        if (!AssistantChats::enabled()) {
            return null;
        }
        $p = (array)(UserPrefsRepository::getJson(Auth::userId(), self::PREF) ?? []);
        $store = AssistantChats::store();
        $chat = (int)($p['chat'] ?? 0) > 0 ? $store->chat((int)$p['chat']) : null;
        $projectId = (int)($chat['project_id'] ?? $p['project'] ?? 0);

        // A chat deleted on the site becomes a new one, not the shared dialog with its other rules.
        return ['dialog' => $p === [] || !empty($p['dialog']), 'chat' => $chat, 'project' => $projectId > 0 ? $store->project($projectId) : null];
    }

    public static function go(int $chatId, int $projectId = 0): void
    {
        UserPrefsRepository::setJson(Auth::userId(), self::PREF, ['chat' => $chatId, 'project' => $projectId]);
    }

    /** The chat for this message; starts one when needed. @param bool $separate never the shared dialog @return array<string,mixed>|null null = the shared dialog */
    public static function open(string $message, bool $separate = false): ?array
    {
        $p = self::place();
        if ($p === null || ($p['dialog'] && !$separate)) {
            return null;
        }
        if ($p['chat'] !== null) {
            return $p['chat'];
        }
        $chat = AssistantChats::open(['project_id' => (int)($p['project']['id'] ?? 0)], $message);
        self::go((int)$chat['id']);

        return $chat;
    }

    /** Line under every bot message, HTML. */
    public static function label(): string
    {
        $p = self::place();
        if ($p === null) {
            return '';
        }
        $bold = static fn(string $s): string => '<b>' . self::esc($s) . '</b>';
        if ($p['dialog']) {
            return $bold(t('assistant.chats.side.shared'));
        }
        $chat = $bold($p['chat'] !== null ? self::title($p['chat']) : t('assistant.chats.side.new'));

        return $p['project'] !== null
            ? t('assistant.bot.place', ['project' => $bold((string)$p['project']['name']), 'chat' => $chat])
            : t('assistant.bot.place_chat', ['chat' => $chat]);
    }

    public static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Text of a person or a model for a bot message: safe HTML with the simple Markdown a messenger can show. */
    public static function html(string $s): string
    {
        $safe = self::esc(self::withoutCards($s));
        $out = (string)preg_replace(
            ['/^```\w*\s*$/mu', '/`([^`\n]+)`/u', '/\[([^\]\n]+)\]\((https?:\/\/[^\s()"]+)\)/u'],
            ['', '<code>$1</code>', '<a href="$2">$1</a>'],
            $safe
        );
        $out = (string)preg_replace_callback('/^#{1,6}\s+(.+)$/mu', static fn(array $m): string => '**' . str_replace('**', '', $m[1]) . '**', $out);
        $out = (string)preg_replace('/\*\*(?=\S)([^*\n]+?)(?<=\S)\*\*/u', '<b>$1</b>', $out);

        // A longer text is cut into several messages, a cut inside a tag would break it.
        return mb_strlen($out, 'UTF-8') > BotClient::MESSAGE_MAX - 500 ? $safe : $out;
    }

    /** A messenger cannot draw cards (assets/js/cards.js): only their text is left. */
    private static function withoutCards(string $s): string
    {
        if (!preg_match('/<(?:card|box|row|grid|svg|list|title|text|caption|WritingBlock|Cite|MemoryCite|FileCite|Link|Entity)[\s>]|\{@body\s|\{#(?:each|if)\s/', $s)) {
            return $s;
        }
        $out = '';
        // Fenced code stays as it is.
        foreach (preg_split('/(^```.*?^```[^\n]*$)/msu', $s, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$s] as $i => $part) {
            if ($i % 2 === 0) {
                $part = (string)preg_replace('/\{(?:[^{}]++|(?R))*+\}/u', '', $part);
                $part = (string)preg_replace('#<svg\b.*?</svg>#su', '', $part);
                $part = (string)preg_replace('#</(?:card|box|row|grid|grid-item|title|text|caption|label|list-item|table-row)>#u', "\n", $part);
                $part = (string)preg_replace('#</?[A-Za-z][\w-]*(?:\s+[\w-]+(?:=(?:"[^"]*"|[^\s<>"]*))?)*\s*/?>#u', ' ', $part);
                // Expressions are gone, so **{guests}** would stay as empty bold marks.
                $part = (string)preg_replace('/\*\*\s*\*\*/u', '', $part);
                $part = (string)preg_replace(['/[ \t]+/u', '/ ?\n\s*\n\s*/u', '/\n +/u'], [' ', "\n\n", "\n"], $part);
            }
            $out .= $part;
        }

        return trim($out);
    }

    private static function clip(string $s, int $max): string
    {
        return mb_strlen($s, 'UTF-8') > $max ? mb_substr($s, 0, $max, 'UTF-8') . '…' : $s;
    }

    /** Buttons under an answer: they open a menu below it. @return list<array{text:string,callback_data:string}> */
    public static function answerButtons(): array
    {
        return [self::btn(t('assistant.bot.history'), 'gohist'), self::btn(t('assistant.bot.change'), 'go'), self::btn(t('assistant.bot.settings'), 'ac')];
    }

    /** @param array<string,mixed> $chat */
    private static function title(array $chat): string
    {
        $s = trim((string)$chat['title']);

        return $s !== '' ? $s : t('assistant.chats.chat.untitled');
    }

    /** @return array{text:string,callback_data:string} */
    private static function btn(string $text, string $data): array
    {
        return ['text' => mb_strlen($text, 'UTF-8') > 40 ? mb_substr($text, 0, 39, 'UTF-8') . '…' : $text, 'callback_data' => 'assistant:' . $data];
    }

    /**
     * Menu screens and choices: here, home[:offset], hist[:offset], projects[:offset], p:ID[:offset], c:ID, new:PROJECT,
     * dialog; go and gohist = home and hist pressed under an answer. The text is HTML.
     *
     * @return array{text:string,rows:list<list<array<string,string>>>}|null null = not a menu command
     */
    public static function screen(string $cmd): ?array
    {
        if (!preg_match('/^(go|gohist|here|home|hist|projects|p|c|new|dialog)(?::(\d{1,10}))?(?::(\d{1,6}))?$/', $cmd, $m) || !AssistantChats::enabled()) {
            return null;
        }
        $n = (int)($m[2] ?? 0);
        $store = AssistantChats::store();
        switch ($m[1]) {
            case 'here':
                return self::here();

            case 'hist':
            case 'gohist':
                return self::history($n);

            case 'projects':
                $all = $store->projects();
                $rows = [];
                foreach (array_slice($all, $n, self::PER_PAGE) as $p) {
                    $rows[] = [self::btn($p['name'] . ($p['chats'] > 0 ? ' (' . $p['chats'] . ')' : ''), 'p:' . $p['id'])];
                }
                if (count($all) > $n + self::PER_PAGE) {
                    $rows[] = [self::btn(t('assistant.bot.more'), 'projects:' . ($n + self::PER_PAGE))];
                }
                $rows[] = [self::btn(t('assistant.bot.back'), 'home')];

                return ['text' => $all === [] ? t('assistant.chats.side.no_projects') : t('assistant.bot.pick_project'), 'rows' => $rows];

            case 'p':
                $p = $store->project($n);
                if ($p === null) {
                    return self::home(0);
                }
                $rows = self::chatRows(['project_id' => $n], (int)($m[3] ?? 0), 'p:' . $n);

                return [
                    'text' => t('assistant.bot.project', ['name' => '<b>' . self::esc((string)$p['name']) . '</b>']),
                    'rows' => array_merge([[self::btn(t('assistant.bot.new_in_project'), 'new:' . $n)]], $rows, [[self::btn(t('assistant.bot.back'), 'projects')]]),
                ];

            case 'c':
                $chat = $store->chat($n);
                if ($chat === null) {
                    return self::home(0);
                }
                self::go($n);

                return self::here();

            case 'new':
                self::go(0, $n > 0 && $store->project($n) !== null ? $n : 0);

                return self::here();

            case 'dialog':
                UserPrefsRepository::setJson(Auth::userId(), self::PREF, ['dialog' => 1]);

                return self::here();
        }

        return self::home($n);
    }

    /** Where the person is now and what to do next. @return array{text:string,rows:list<list<array<string,string>>>} */
    public static function here(): array
    {
        $all = self::messages();
        $last = $all === [] ? '' : trim((string)preg_replace('/\s+/u', ' ', end($all)['content']));
        $nav = [self::btn(t('assistant.bot.change'), 'home'), self::btn(t('assistant.bot.settings'), 'ac')];
        if ($last !== '') {
            array_unshift($nav, self::btn(t('assistant.bot.history'), 'hist'));
        }

        return [
            'text' => self::label()
                . ($last !== '' ? "\n\n" . t('assistant.bot.last', ['text' => self::esc(self::clip($last, 300))]) : '')
                . "\n\n" . self::hint(),
            'rows' => [$nav, [['text' => t('bots.cabinet.refresh'), 'callback_data' => 'cabinet']]],
        ];
    }

    public static function hint(): string
    {
        return t('assistant.bot.hint' . (AssistantVoice::enabled() ? '_voice' : '') . (AssistantChats::enabled() && MemFileReader::ready() ? '_files' : ''));
    }

    /** Messages of the current place, oldest first; dt is unknown in the shared dialog. @return list<array{role:string,content:string,dt:int}> */
    private static function messages(): array
    {
        $p = self::place();
        if ($p === null || ($p['chat'] === null && !$p['dialog'])) {
            return [];
        }
        $out = [];
        foreach ($p['chat'] !== null ? AssistantChats::store()->messages((int)$p['chat']['id']) : AssistantDialog::getHistory(Auth::userId()) as $m) {
            if (in_array($m['role'], ['user', 'assistant'], true) && trim((string)$m['content']) !== '') {
                $out[] = ['role' => (string)$m['role'], 'content' => trim((string)$m['content']), 'dt' => (int)($m['dt'] ?? 0)];
            }
        }

        return $out;
    }

    /** One page of the current chat, $back messages before the newest. @return array{text:string,rows:list<list<array<string,string>>>} */
    private static function history(int $back): array
    {
        $all = self::messages();
        $end = max(0, count($all) - $back);
        $start = max(0, $end - self::HISTORY_PAGE);
        $parts = [];
        foreach (array_slice($all, $start, $end - $start) as $m) {
            $parts[] = '<b>' . self::esc($m['role'] === 'user' ? t('assistant.chat.you') : AssistantConfig::displayName()) . '</b>'
                . ($m['dt'] > 0 ? ' · ' . date('d.m H:i', $m['dt']) : '') . "\n" . self::esc(self::clip($m['content'], self::HISTORY_CLIP));
        }
        $turn = [];
        if ($start > 0) {
            $turn[] = self::btn(t('assistant.bot.older'), 'hist:' . ($back + self::HISTORY_PAGE));
        }
        if ($back > 0) {
            $turn[] = self::btn(t('assistant.bot.newer'), 'hist:' . max(0, $back - self::HISTORY_PAGE));
        }
        $chat = self::place()['chat'] ?? null;

        return [
            'text' => self::label() . "\n\n" . ($parts === [] ? t('assistant.bot.history_empty') : implode("\n\n", $parts)),
            'rows' => array_values(array_filter([
                $turn,
                [['text' => t('assistant.bot.open_site'), 'url' => AssistantLinks::base() . ($chat !== null ? AssistantChats::url((int)$chat['id']) : '/assistant')]],
                [self::btn(t('assistant.bot.back'), 'here')],
            ])),
        ];
    }

    /** @return array{text:string,rows:list<list<array<string,string>>>} */
    private static function home(int $offset): array
    {
        $rows = [
            [self::btn(t('assistant.chats.side.new'), 'new:0'), self::btn(t('assistant.chats.side.projects'), 'projects')],
        ];
        $rows = array_merge($rows, self::chatRows([], $offset, 'home'));
        $p = self::place();
        $rows[] = $p !== null && $p['dialog']
            ? [self::btn(t('assistant.bot.clear'), 'clear')]
            : [self::btn(t('assistant.chats.side.shared'), 'dialog')];
        $rows[] = [self::btn(t('assistant.bot.settings'), 'ac')];
        $rows[] = [['text' => t('bots.cabinet.refresh'), 'callback_data' => 'cabinet']];

        return ['text' => t('assistant.bot.now', ['place' => self::label()]) . "\n" . t('assistant.bot.pick_chat'), 'rows' => $rows];
    }

    /** @param array<string,mixed> $filter @return list<list<array<string,string>>> */
    private static function chatRows(array $filter, int $offset, string $more): array
    {
        $current = (int)(self::place()['chat']['id'] ?? 0);
        $list = AssistantChats::store()->chats($filter + ['limit' => self::PER_PAGE + 1, 'offset' => $offset]);
        $rows = [];
        foreach (array_slice($list, 0, self::PER_PAGE) as $c) {
            $rows[] = [self::btn(((int)$c['id'] === $current ? '✓ ' : '') . self::title($c), 'c:' . $c['id'])];
        }
        if (count($list) > self::PER_PAGE) {
            $rows[] = [self::btn(t('assistant.bot.more'), $more . ':' . ($offset + self::PER_PAGE))];
        }

        return $rows;
    }
}
