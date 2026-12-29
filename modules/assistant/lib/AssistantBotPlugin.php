<?php
declare(strict_types=1);

/** Staff bot channel for the operational assistant. Chats and projects: AssistantBotChats; the turn itself: AssistantChats::answer(). */
final class AssistantBotPlugin
{
    private const MODULE = 'assistant';
    private const TTL = 3600;

    public static function register(): void
    {
        if (!ModuleManager::isEnabled('bots') || !class_exists('BotPlugins', false)) {
            return;
        }

        BotPlugins::register('assistant', [
            'priority' => 25,
            'audiences' => ['staff'],
            'label' => 'assistant.bot.cabinet',
            'module' => 'assistant',
            'cabinet_buttons' => static function (array $ctx): array {
                if (($ctx['audience'] ?? '') !== 'staff') {
                    return [];
                }
                return [[[
                    'text' => AssistantConfig::t('assistant.bot.cabinet'),
                    'callback_data' => 'assistant_hint',
                ]]];
            },
            'handle_callback' => static function (array $ctx) {
                $data = (string)($ctx['callback_data'] ?? '');
                if (($ctx['audience'] ?? '') !== 'staff' || ($data !== 'assistant_hint' && strpos($data, 'assistant:') !== 0)) {
                    return null;
                }
                $handled = true;
                self::asUser($ctx, static function (int $uid) use ($ctx, $data, &$handled): void {
                    $handled = self::onCallback($ctx, $data, $uid);
                });

                return $handled ? true : null;
            },
            'handle_text' => static function (array $ctx) {
                $text = trim((string)($ctx['text'] ?? ''));
                if ($text !== '' && self::onFiles($ctx)) {
                    return true;
                }
                if (!self::listening($ctx) || $text === '' || ($text[0] === '/' && strpos($text, ' ') === false)) {
                    return null;
                }
                self::asUser($ctx, static function (int $uid) use ($ctx, $text): void {
                    self::ask($ctx, $uid, $text);
                });

                return true;
            },
            'handle_message' => static function (array $ctx) {
                if (self::onFiles($ctx)) {
                    return true;
                }
                if (!self::listening($ctx) || !AssistantVoice::enabled()) {
                    return null;
                }
                $handled = null;
                self::asUser($ctx, static function (int $uid) use ($ctx, &$handled): void {
                    $text = AssistantVoice::fromBot($ctx, $uid);
                    if ($text !== null) {
                        $handled = true;
                        self::setState($ctx, 'await_input', ['user_id' => $uid]);
                        BotClient::replyUi($ctx, $text);
                    }
                });

                return $handled;
            },
        ]);
    }

    /** Photos and PDF: with words it is a question, without them the bot asks what to do. @param array<string,mixed> $ctx @return bool false = no such files here */
    private static function onFiles(array $ctx): bool
    {
        $files = AssistantBotFiles::found($ctx);
        // A photo sent without opening the assistant is still for it, unless another module is waiting for an answer in this chat.
        $state = $files !== [] && ($ctx['audience'] ?? '') === 'staff' ? self::state($ctx) : null;
        $free = $state === null || ($state['module_id'] ?? '') === self::MODULE || !BotChatState::isFresh($state, self::TTL);
        if ($files === [] || ($ctx['audience'] ?? '') !== 'staff' || !$free || (int)($ctx['user']['id'] ?? 0) < 1) {
            return false;
        }
        self::asUser($ctx, static function (int $uid) use ($ctx, $files): void {
            self::setState($ctx, 'await_input', ['user_id' => $uid] + (self::state($ctx)['data'] ?? []));
            if (!AssistantChats::enabled() || !MemFileReader::ready()) {
                BotClient::replyKeep($ctx, t('memory.files.err.off'));
                return;
            }
            $error = AssistantBotFiles::gathered($ctx) ? '' : AssistantBotFiles::keep($ctx, $files);
            if ($error !== '') {
                AssistantBotFiles::drop($ctx);
                BotClient::replyKeep($ctx, $error);
                return;
            }
            $text = AssistantBotFiles::inAlbum($ctx) ? AssistantBotFiles::album($ctx) : AssistantBotFiles::caption($ctx);
            if ($text === null) {
                return;
            }
            if ($text !== '') {
                self::ask($ctx, $uid, $text);
                return;
            }
            BotClient::replyUi($ctx, t('assistant.bot.file_ask'), self::kb([[self::btn('assistant.bot.file_what', 'files'), self::btn('assistant.chats.attach_remove', 'nofiles')]]));
        });

        return true;
    }

    /** bots.voice.transcription_result: the text of a voice question. @param mixed $payload @return mixed */
    public static function onVoice($payload)
    {
        $job = is_array($payload) && is_array($payload['job'] ?? null) ? $payload['job'] : [];
        if (($job['consumer_module'] ?? '') !== AssistantVoice::CONSUMER) {
            return $payload;
        }
        $payload['handled'] = true;
        if (($job['platform'] ?? '') === 'web' || !class_exists('BotRegistry', false)) {
            // The page asks for the text itself.
            return $payload;
        }
        $ctx = [
            'audience' => 'staff',
            'bot' => (string)($job['bot'] ?? 'staff'),
            'platform' => (string)$job['platform'],
            'chat_id' => (string)($job['chat_id'] ?? ''),
            'token' => (string)(BotRegistry::channel((string)($job['bot'] ?? 'staff'), (string)$job['platform'])['token'] ?? ''),
            'user' => ['id' => (int)($job['user_id'] ?? 0)],
        ];
        // The recognition worker may hang up before the model answers.
        ignore_user_abort(true);
        self::asUser($ctx, static function (int $uid) use ($ctx, $payload): void {
            $text = trim((string)($payload['text'] ?? ''));
            if ($text === '') {
                self::reply($ctx, t(trim((string)($payload['error'] ?? '')) !== '' ? 'assistant.voice.err.failed' : 'assistant.voice.err.empty'));
                return;
            }
            BotClient::replyKeep($ctx, t('assistant.bot.you_said', ['text' => AssistantBotChats::esc($text)]), null, 'HTML');
            self::ask($ctx, $uid, $text);
        });

        return $payload;
    }

    /** Runs $fn(user id) with the rights of the person behind the chat. @param array<string,mixed> $ctx */
    private static function asUser(array $ctx, callable $fn): void
    {
        $uid = (int)($ctx['user']['id'] ?? 0);
        if ($uid < 1) {
            return;
        }
        try {
            Auth::runAs($uid, static function () use ($fn, $uid): void {
                $fn($uid);
            });
        } catch (Throwable $e) {
            error_log('[assistant.bot] ' . $e->getMessage());
            BotClient::replyKeep($ctx, t('assistant.chat.error'));
        }
    }

    /** @param array<string,mixed> $ctx @return bool false = not a command of this plugin */
    private static function onCallback(array $ctx, string $data, int $uid): bool
    {
        if ($data === 'assistant_hint') {
            self::setState($ctx, 'await_input', ['user_id' => $uid]);
            if (AssistantChats::enabled()) {
                $here = AssistantBotChats::here();
                BotClient::replyUi($ctx, $here['text'], self::kb($here['rows']), 'HTML');
            } else {
                BotClient::replyUi($ctx, AssistantBotChats::hint(), self::kbChrome());
            }
            return true;
        }
        $cmd = substr($data, strlen('assistant:'));
        if ($cmd === 'clear') {
            self::setState($ctx, 'await_input', ['user_id' => $uid]);
            AssistantDialog::clearSession($uid);
            self::reply($ctx, t('assistant.bot.cleared'));
            return true;
        }
        if ($cmd === 'ok_all' || $cmd === 'no_all' || $cmd === 'ok_always' || $cmd === 'ok_always_all'
            || preg_match('/^(ok|no|ok_always):([a-f0-9]{16})$/', $cmd, $m)
        ) {
            $always = strpos($cmd, 'ok_always') === 0;
            $action = strpos($cmd, 'no') === 0 ? 'cancel' : 'confirm';
            $token = (string)($m[2] ?? '');
            $tokens = $token !== '' ? [$token] : array_map('strval', (array)(self::state($ctx)['data']['pending_batch'] ?? []));
            self::setState($ctx, 'await_input', ['user_id' => $uid]);
            $grant = $always ? self::pendingOpIdsFromTokens($tokens) : [];
            if ($always && $grant === [] && $token !== '') {
                $grant = self::pendingOpIdsFromTokens([$token]);
            }
            if ($token !== '') {
                $result = AssistantHarness::resolvePending($token, $action, $uid);
                $done = !empty($result['ok']);
                $text = AssistantHarness::formatConfirmBatchDone($result);
            } else {
                $result = AssistantHarness::resolvePendingBatch($tokens, $action, $uid);
                $done = !empty($result['ok']) || (int)($result['done'] ?? 0) > 0;
                $text = AssistantHarness::formatConfirmBatchDone($result);
            }
            if (!$done) {
                self::reply($ctx, (string)($result['error'] ?? t('assistant.chat.error')));
                return true;
            }
            if ($always && $grant !== []) {
                AssistantPrefs::allowBotAutoOps($uid, $grant);
                $text .= "\n\n" . t('assistant.confirm.always_on', ['ops' => self::opTitles($grant)]);
            }
            AssistantChats::say(AssistantBotChats::place()['chat'] ?? null, 'assistant', $text);
            self::reply($ctx, $text);
            return true;
        }
        if ($cmd === 'ac' || preg_match('/^acr:(\d{1,3})$/', $cmd, $acr) || preg_match('/^acs:(\d{1,4})$/', $cmd, $acs)) {
            $offset = isset($acs[1]) ? (int)$acs[1] : 0;
            if (isset($acr[1])) {
                $ops = AssistantPrefs::listBotAutoOps($uid);
                $idx = (int)$acr[1];
                if (isset($ops[$idx])) {
                    AssistantPrefs::revokeBotAutoOps($uid, [$ops[$idx]]);
                }
                $offset = 0;
            }
            self::setState($ctx, 'await_input', ['user_id' => $uid]);
            $screen = self::autoOpsScreen($uid, $offset);
            BotClient::replyUi($ctx, $screen['text'], self::kb($screen['rows']));
            return true;
        }
        if ($cmd === 'files') {
            if (AssistantBotFiles::waiting($ctx)) {
                self::ask($ctx, $uid, '');
            }
            return true;
        }
        if ($cmd === 'nofiles') {
            AssistantBotFiles::drop($ctx);
            BotClient::clearUi($ctx);
            return true;
        }
        if ($cmd === 'allow' || $cmd === 'allow_all' || $cmd === 'retry') {
            $chat = AssistantBotChats::place()['chat'] ?? null;
            if ($chat !== null) {
                if ($cmd === 'allow_all') {
                    AssistantChats::setEgressAll(true);
                }
                if ($cmd !== 'retry') {
                    AssistantChats::store()->updateChat((int)$chat['id'], ['egress_allowed' => true]);
                }
                self::ask($ctx, $uid, null);
            }
            return true;
        }
        $screen = AssistantBotChats::screen($cmd);
        if ($screen === null) {
            return false;
        }
        if ($cmd === 'go' || $cmd === 'gohist') {
            // Pressed under an answer: open the menu below it, the answer itself stays without buttons.
            BotClient::dropKeptButtons($ctx, trim((string)($ctx['message_id'] ?? '')));
            BotClient::beginUiSession((string)($ctx['audience'] ?? 'staff'));
            $ctx['message_id'] = '';
        }
        self::setState($ctx, 'await_input', ['user_id' => $uid]);
        BotClient::replyUi($ctx, $screen['text'], self::kb($screen['rows']), 'HTML');

        return true;
    }

    /** One question with the files that wait for it; null text repeats the last unanswered one of the current chat. @param array<string,mixed> $ctx */
    private static function ask(array $ctx, int $uid, ?string $text): void
    {
        self::setState($ctx, 'await_input', ['user_id' => $uid]);
        $files = $text !== null && AssistantBotFiles::waiting($ctx);
        if ($text !== null && !$files) {
            $done = AssistantHarness::tryResolveConfirmText($text, $uid);
            if (is_array($done) && !empty($done['handled'])) {
                $reply = !empty($done['ok']) || (int)($done['done'] ?? 0) > 0
                    ? AssistantHarness::formatConfirmBatchDone($done)
                    : (string)($done['error'] ?? t('assistant.chat.error'));
                $chat = AssistantBotChats::place()['chat'] ?? null;
                AssistantChats::say($chat, 'user', $text);
                AssistantChats::say($chat, 'assistant', $reply);
                self::reply($ctx, $reply);
                return;
            }
        }
        if ($files) {
            try {
                $chat = AssistantBotFiles::take($ctx, static function (array $files) use ($text): ?array {
                    $files = AssistantChats::takeFiles($files, (string)(AssistantBotChats::place()['chat']['profile'] ?? ''));
                    $text = $text !== '' ? $text : MemFileReader::question($files);
                    // The shared dialog keeps no files: a chat of their own is started.
                    $chat = AssistantBotChats::open($text, true);
                    AssistantChats::say($chat, 'user', $text, [], $files);

                    return $chat;
                });
            } catch (InvalidArgumentException $e) {
                self::reply($ctx, $e->getMessage());
                return;
            }
            // Stored with its files: from here on it is an unanswered question of the chat.
            $text = null;
        } else {
            $chat = $text !== null ? AssistantBotChats::open($text) : (AssistantBotChats::place()['chat'] ?? null);
        }
        $history = $chat !== null ? AssistantChats::history((int)$chat['id']) : AssistantDialog::getHistory($uid);
        if ($text !== null) {
            $history[] = ['role' => 'user', 'content' => $text];
            if ($chat !== null) {
                AssistantChats::say($chat, 'user', $text);
            }
        } elseif ($history === [] || end($history)['role'] !== 'user') {
            return;
        }
        if ($chat === null) {
            $history = AssistantDialog::trim($history);
        }

        BotClient::replyUi($ctx, t('assistant.bot.working'));
        $out = AssistantChats::answer($chat, $history, [
            'user_id' => $uid,
            'on_progress' => static function (array $ev) use ($ctx): void {
                // Live «calling…»; skip ok/pending noise (batch UI lists pending once).
                if (($ev['phase'] ?? '') === 'done' && in_array($ev['status'] ?? '', ['ok', 'pending'], true)) {
                    return;
                }
                $line = AssistantHarness::formatProgressEvent($ev);
                if ($line !== '') {
                    BotClient::replyKeep($ctx, AssistantBotChats::html($line), null, 'HTML');
                }
            },
        ]);
        if (!empty($out['need_egress'])) {
            BotClient::replyUi($ctx, AssistantBotChats::esc($out['error']) . "\n\n" . AssistantBotChats::label(), self::kb([
                [self::btn('assistant.chats.js.allow', 'allow')],
                [self::btn('assistant.chats.js.allow_all', 'allow_all')],
                [self::btn('assistant.bot.change', 'home')],
            ]), 'HTML');
            return;
        }
        if (!$out['ok']) {
            self::reply($ctx, $out['error'], $chat !== null ? [[self::btn('assistant.chats.js.retry', 'retry')]] : []);
            return;
        }
        [$more, $rows, $tokens] = self::pendingBlock($out['pending_actions']);
        $charts = $out['blocks'] === [] ? '' : "\n\n" . t('assistant.bot.chart', [
            'url' => AssistantLinks::base() . ($chat !== null ? AssistantChats::url((int)$chat['id']) : '/assistant'),
        ]);
        if ($tokens !== [] && AssistantPrefs::pendingBotAutoAllowed($uid, $out['pending_actions']) && AssistantHarness::pendingConfirmable($out['pending_actions'])) {
            $result = count($tokens) === 1
                ? AssistantHarness::resolvePending($tokens[0], 'confirm', $uid)
                : AssistantHarness::resolvePendingBatch($tokens, 'confirm', $uid);
            $done = !empty($result['ok']) || (int)($result['done'] ?? 0) > 0;
            $report = $done
                ? AssistantHarness::formatConfirmBatchDone($result)
                : (string)($result['error'] ?? t('assistant.chat.error'));
            AssistantChats::say($chat, 'assistant', $report);
            self::reply($ctx, $out['text'] . $charts . "\n\n" . $report);
            return;
        }
        if (count($tokens) > 1) {
            self::setState($ctx, 'await_input', ['user_id' => $uid, 'pending_batch' => $tokens]);
        }
        self::reply($ctx, $out['text'] . $charts . $more, $rows);
    }

    /**
     * Writes waiting for a confirmation: text for the answer, buttons, tokens.
     *
     * @param list<mixed> $pending
     * @return array{0:string,1:list<list<array<string,string>>>,2:list<string>}
     */
    private static function pendingBlock(array $pending): array
    {
        $lines = [];
        $tokens = [];
        foreach ($pending as $p) {
            $token = is_array($p) ? (string)($p['token'] ?? '') : '';
            if ($token === '') {
                continue;
            }
            $tokens[] = $token;
            $headline = trim((string)($p['headline'] ?? ''));
            $details = is_array($p['lines'] ?? null) ? $p['lines'] : [];
            $summary = trim((string)($p['summary'] ?? ''));
            if ($headline === '' && $summary !== '') {
                $parts = preg_split('/\n+/u', $summary) ?: [$summary];
                $headline = trim((string)array_shift($parts));
                $details = $details !== [] ? $details : $parts;
            }
            if ($headline === '') {
                continue;
            }
            $block = '• ' . $headline;
            foreach ($details as $ln) {
                $ln = trim((string)$ln);
                $block .= $ln !== '' ? "\n  " . $ln : '';
            }
            $lines[] = $block;
        }
        if ($tokens === []) {
            return ['', [], []];
        }
        $one = count($tokens) === 1;
        $rows = [];
        if (AssistantHarness::pendingConfirmable($pending)) {
            $rows[] = [
                self::btn('assistant.confirm.yes', $one ? 'ok:' . $tokens[0] : 'ok_all'),
                self::btn('assistant.confirm.yes_always', $one ? 'ok_always:' . $tokens[0] : 'ok_always_all'),
            ];
        }
        $rows[] = [self::btn('assistant.confirm.cancel', $one ? 'no:' . $tokens[0] : 'no_all')];

        return ["\n\n" . t('assistant.confirm.pending_n', ['n' => (string)count($tokens)]) . ($lines !== [] ? "\n" . implode("\n", $lines) : ''), $rows, $tokens];
    }

    /**
     * @return array{text:string,rows:list<list<array<string,string>>>}
     */
    private static function autoOpsScreen(int $uid, int $offset): array
    {
        $ops = AssistantPrefs::listBotAutoOps($uid);
        $per = 8;
        $offset = max(0, $offset);
        $rows = [];
        $lines = [t('assistant.bot.auto_ops')];
        if ($ops === []) {
            $lines[] = t('assistant.bot.auto_ops_empty');
        } else {
            foreach (array_slice($ops, $offset, $per, true) as $i => $opId) {
                $title = AssistantHarness::humanOpTitle($opId);
                $lines[] = '• ' . $title;
                $label = t('assistant.bot.auto_ops_ask');
                $btn = mb_strlen($title, 'UTF-8') > 28 ? mb_substr($title, 0, 27, 'UTF-8') . '…' : $title;
                $rows[] = [['text' => $label . ': ' . $btn, 'callback_data' => 'assistant:acr:' . $i]];
            }
            if (count($ops) > $offset + $per) {
                $rows[] = [self::btn('assistant.bot.more', 'acs:' . ($offset + $per))];
            }
        }
        if (AssistantChats::enabled()) {
            $rows[] = [self::btn('assistant.bot.back', 'home')];
        }
        $rows[] = [['text' => t('bots.cabinet.refresh'), 'callback_data' => 'cabinet']];

        return ['text' => implode("\n", $lines), 'rows' => $rows];
    }

    /**
     * @param list<string> $tokens
     * @return list<string>
     */
    private static function pendingOpIdsFromTokens(array $tokens): array
    {
        $pending = [];
        foreach ($tokens as $token) {
            $row = class_exists('PendingActionsRepository', false) ? PendingActionsRepository::findByToken($token) : null;
            if ($row === null) {
                continue;
            }
            $pending[] = ['op_id' => (string)($row['OP_ID'] ?? '')];
        }

        return AssistantPrefs::pendingOpIds($pending);
    }

    /** @param list<string> $opIds */
    private static function opTitles(array $opIds): string
    {
        $titles = [];
        foreach ($opIds as $id) {
            $titles[] = AssistantHarness::humanOpTitle($id);
        }

        return implode(', ', $titles);
    }

    /** @return array{text:string,callback_data:string} */
    private static function btn(string $key, string $cmd): array
    {
        return ['text' => t($key), 'callback_data' => 'assistant:' . $cmd];
    }

    /** @param list<list<array<string,string>>> $rows @return array{inline_keyboard:list<list<array<string,string>>>} */
    private static function kb(array $rows): array
    {
        return ['inline_keyboard' => $rows];
    }

    /** Buttons of the bot without separate chats. @param list<list<array<string,string>>> $rows @return array{inline_keyboard:list<list<array<string,string>>>} */
    private static function kbChrome(array $rows = []): array
    {
        $rows[] = [self::btn('assistant.bot.settings', 'ac')];
        $rows[] = [self::btn('assistant.bot.clear', 'clear'), ['text' => t('bots.cabinet.refresh'), 'callback_data' => 'cabinet']];

        return self::kb($rows);
    }

    /**
     * A message that stays in the chat, with the project and chat it belongs to and a button to change them.
     * $rows are one-off buttons (confirm, retry): they live in a separate menu message that is removed later.
     * $text is plain or Markdown.
     *
     * @param array<string,mixed> $ctx
     * @param list<list<array<string,string>>> $rows
     */
    private static function reply(array $ctx, string $text, array $rows = []): void
    {
        $place = AssistantBotChats::label();
        $text = AssistantBotChats::html($text);
        if ($place === '') {
            BotClient::replyKeep($ctx, $text, null, 'HTML');
            BotClient::replyUi($ctx, t('assistant.bot.actions_bar'), self::kbChrome($rows));
            return;
        }
        // With a question to the person open, its buttons are the only ones.
        BotClient::replyKeep($ctx, $text . "\n\n" . $place, $rows === [] ? self::kb([AssistantBotChats::answerButtons()]) : null, 'HTML');
        if ($rows !== []) {
            BotClient::replyUi($ctx, t('assistant.bot.actions_bar'), self::kb($rows));
        } else {
            BotClient::clearUi($ctx);
        }
    }

    /** The person opened the assistant and has not left it. @param array<string,mixed> $ctx */
    private static function listening(array $ctx): bool
    {
        $state = ($ctx['audience'] ?? '') === 'staff' ? self::state($ctx) : null;

        return $state !== null && ($state['module_id'] ?? '') === self::MODULE && BotChatState::isFresh($state, self::TTL);
    }

    /** @param array<string,mixed> $ctx */
    private static function state(array $ctx): ?array
    {
        if (!class_exists('BotChatState', false) || !class_exists('BotLinksRepository', false)) {
            return null;
        }
        return BotChatState::get(
            BotLinksRepository::audienceToSource((string)($ctx['audience'] ?? 'staff')),
            (string)($ctx['platform'] ?? 'telegram'),
            (string)($ctx['chat_id'] ?? '')
        );
    }

    /**
     * @param array<string,mixed> $ctx
     * @param array<string,mixed> $data
     */
    private static function setState(array $ctx, string $mode, array $data): void
    {
        if (!class_exists('BotChatState', false) || !class_exists('BotLinksRepository', false)) {
            return;
        }
        BotChatState::set(
            BotLinksRepository::audienceToSource((string)($ctx['audience'] ?? 'staff')),
            (string)($ctx['platform'] ?? 'telegram'),
            (string)($ctx['chat_id'] ?? ''),
            self::MODULE,
            $mode,
            $data
        );
    }
}
