<?php
declare(strict_types=1);

/**
 * Separate chats and project folders on /assistant. Storage and recall belong to the optional `memory`
 * module; without it the assistant keeps its single shared dialog (AssistantDialog), which the page
 * bubble and the bots always use.
 */
final class AssistantChats
{
    private const HISTORY_CHARS = 24000;
    public const PANEL_ICON = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="3"/><path d="M9 4v16"/></svg>';
    private const EGRESS_PREF = 'assistant.egress_all';

    public static function enabled(): bool
    {
        // MemFacts came last (memory 0.5.0): an older module lacks the import and the facts used by the pages.
        return class_exists('MemFacts', false) && Auth::userId() > 0 && Auth::can('memory.use');
    }

    public static function store(): MemStore
    {
        return new MemStore(MemScope::current());
    }

    /** The user allows external models in all own chats, new ones included. */
    public static function egressAll(): bool
    {
        return UserPrefsRepository::get(Auth::userId(), self::EGRESS_PREF) === '1';
    }

    /** One chat can still be forbidden afterwards; turning this off makes every chat ask again. */
    public static function setEgressAll(bool $on): void
    {
        if ($on === self::egressAll()) {
            // Saving the settings again must not undo choices made for single chats.
            return;
        }
        UserPrefsRepository::set(Auth::userId(), self::EGRESS_PREF, $on ? '1' : '0');
        self::store()->allowEgressAll($on);
    }

    public static function url(int $chatId, int $messageId = 0): string
    {
        return '/assistant?chat=' . $chatId . ($messageId > 0 ? '#m' . $messageId : '');
    }

    /** What the chat menu of the page needs to know. @param array<string,mixed> $c */
    public static function menuData(array $c): string
    {
        return (string)json_encode([
            'id' => (int)$c['id'],
            'title' => (string)$c['title'],
            'project' => (int)$c['project_id'],
            'pinned' => !empty($c['pinned']),
            'archived' => !empty($c['archived']),
            'egress' => !empty($c['egress_allowed']),
        ], JSON_UNESCAPED_UNICODE);
    }

    /** Ready model profiles with their destination. @return list<array{id:string,label:string,external:bool,is_default:bool}> */
    public static function profiles(): array
    {
        $out = [];
        foreach (LlmConfig::listForUi() as $p) {
            if ($p['enabled'] && $p['has_key']) {
                $out[] = ['id' => $p['id'], 'label' => $p['label'], 'external' => LlmConfig::isExternalUrl($p['api_base']), 'is_default' => $p['is_default']];
            }
        }

        return $out;
    }

    /**
     * Chat of this request; id 0 starts a new one named after its first message.
     *
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public static function open(array $in, string $message): array
    {
        $store = self::store();
        $id = (int)($in['chat_id'] ?? 0);
        if ($id < 1) {
            if ($message === '') {
                throw new InvalidArgumentException(t('assistant.chat.empty'));
            }
            $title = trim((string)preg_replace('/\s+/u', ' ', $message));
            $id = $store->createChat(mb_strlen($title, 'UTF-8') > 60 ? mb_substr($title, 0, 60, 'UTF-8') . '…' : $title, (int)($in['project_id'] ?? 0), self::egressAll());
        }
        if (isset($in['profile'])) {
            $store->updateChat($id, ['profile' => (string)$in['profile']]);
        }

        return $store->requireChat($id);
    }

    /** Newest messages that fit, for the model. @return list<array{role:string,content:string}> */
    public static function history(int $chatId): array
    {
        $out = [];
        $chars = 0;
        // Reasoning, tool calls and hidden context of an imported chat are kept for reading, not for the model.
        $rows = array_filter(self::store()->messages($chatId), static fn (array $m): bool => !empty($m['indexable']));
        foreach (array_reverse(AssistantDialog::normalizeMessages($rows)) as $m) {
            $chars += mb_strlen($m['content'], 'UTF-8');
            if ($out !== [] && $chars > self::HISTORY_CHARS) {
                break;
            }
            array_unshift($out, $m);
        }

        return $out;
    }

    /** The whole chat for the page, answers with the earlier chats they used. @return list<array<string,mixed>> */
    public static function uiHistory(int $chatId): array
    {
        $store = self::store();
        $sources = $store->sources($chatId);
        $out = [];
        $all = $store->messages($chatId, true);
        $versions = [];
        foreach ($all as $m) {
            if ($m['role'] === 'user') {
                $versions[(int)$m['parent_id']][] = (int)$m['id'];
            }
        }
        $files = (new MemFiles(MemScope::current()))->ofChat($chatId);
        $thoughts = [];
        foreach ($all as $m) {
            $text = trim((string)$m['content']);
            if (empty($m['active']) || !in_array($m['role'], ['user', 'assistant'], true) || $text === '') {
                continue;
            }
            if (in_array($m['kind'], ['thoughts', 'reasoning_recap'], true)) {
                $thoughts[] = $text;
                continue;
            }
            $own = $files[(int)$m['id']] ?? [];
            if (empty($m['indexable']) && $own === [] && $m['kind'] !== MemStore::NOTE) {
                continue; // tool calls and hidden context of an imported chat
            }
            $row = ['id' => (int)$m['id'], 'role' => $m['role'], 'content' => $text];
            if ($own !== []) {
                $row['files'] = $own;
                $row['content'] = trim((string)preg_replace('/^\[file: [^\]\n]*\]$/mu', '', $text));
            }
            if ($m['role'] === 'assistant' && $thoughts !== []) {
                $row['thoughts'] = implode("\n\n", $thoughts);
            }
            $thoughts = [];
            if ($m['role'] === 'user' && count($versions[(int)$m['parent_id']]) > 1) {
                $row['versions'] = $versions[(int)$m['parent_id']];
            }
            if ($m['usage_json'] !== '') {
                $row['usage'] = (array)json_decode((string)$m['usage_json'], true) + ['model' => (string)$m['model']];
            }
            if ((string)$m['blocks_json'] !== '') {
                $row['blocks'] = AssistantDialog::renderBlocks((array)json_decode((string)$m['blocks_json'], true));
            }
            foreach ($sources[(int)$m['id']] ?? [] as $s) {
                $row['sources'][(int)$s['chat_id']] ??= [
                    'href' => self::url((int)$s['chat_id'], (int)$s['message_id']),
                    'title' => (string)$s['title'],
                    'date' => date('d.m.Y', (int)$s['dt']),
                    'text' => (string)$s['body'],
                ];
            }
            if (isset($row['sources'])) {
                $row['sources'] = array_values($row['sources']);
            }
            $out[] = $row;
        }

        return $out;
    }

    /** A new version of an own question: the conversation continues from it, the old version stays as another branch. */
    public static function edit(int $chatId, int $messageId, string $text): int
    {
        $store = self::store();
        $m = $store->message($messageId);
        if ($m === null || (int)$m['chat_id'] !== $chatId || $m['role'] !== 'user') {
            throw new InvalidArgumentException(t('assistant.chats.err.not_found'));
        }

        return $store->addMessage($chatId, 'user', $text, '', (int)$m['parent_id']);
    }

    /** Adds a message to the chat or, without one, to the shared dialog. @param array<string,mixed>|null $chat */
    public static function say(?array $chat, string $role, string $text): int
    {
        if ($chat !== null) {
            return self::store()->addMessage((int)$chat['id'], $role, $text);
        }
        $uid = Auth::userId();
        AssistantDialog::saveHistory($uid, array_merge(AssistantDialog::getHistory($uid), [['role' => $role, 'content' => $text]]));

        return 0;
    }

    /**
     * Answers the last question of $history and keeps the answer. The only place a turn is run, for the page and for bots.
     *
     * @param array<string,mixed>|null $chat separate chat (its question is already stored); null = the shared dialog
     * @param list<array<string,mixed>> $history
     * @param array<string,mixed> $opts AssistantHarness::run() options
     * @return array<string,mixed> result of the harness; need_egress = the owner has not allowed this chat to leave
     */
    public static function answer(?array $chat, array $history, array $opts): array
    {
        $uid = Auth::userId();
        $t0 = microtime(true);
        $opts += ['user_id' => $uid, 'timeout' => 90];
        $recall = null;
        if ($chat !== null) {
            $opts['profile'] = (string)$chat['profile'];
            $external = LlmConfig::isExternal($opts['profile']);
            if ($external && empty($chat['egress_allowed'])) {
                return ['ok' => false, 'need_egress' => true, 'text' => '', 'error' => t('assistant.chats.err.egress'), 'pending_actions' => [], 'tool_trace' => [], 'profile' => null];
            }
            $own = array_values(array_map(static fn(array $m): string => (string)$m['content'], array_filter($history, static fn(array $m): bool => $m['role'] === 'user')));
            $recall = (new MemContext(MemScope::current()))->build($chat, (string)(end($history)['content'] ?? ''), $external, array_slice($own, 0, -1));
            $opts['system_extra'] = $recall['text'];
            if (!$external) {
                // A small local model is slow and drowns in the full catalog: start with help and let it unlock tools.
                $opts['timeout'] = max(300, $opts['timeout']);
                $allOps = AssistantTools::availableOps();
                $few = AssistantPageContext::filterOpsForPage(['module' => 'assistant', 'path' => '/assistant'], $allOps);
                if ($few !== []) {
                    $opts['ops'] = $few;
                    $opts['full_ops'] = $allOps;
                }
            }
        }
        $opts['system_extra'] = trim(($opts['system_extra'] ?? '') . "\n" . AssistantDialog::blocksForModel($history));
        @set_time_limit($opts['timeout'] + 60);

        $out = AssistantHarness::run($history, $opts);
        if ($out['ok'] && trim((string)$out['text']) === '' && $out['pending_actions'] === [] && $out['blocks'] === []) {
            $out['ok'] = false;
            $out['error'] = t('assistant.chat.empty_reply');
        }
        if (!$out['ok']) {
            $out['error'] = $out['error'] !== '' ? $out['error'] : t('assistant.chat.error');
            if ($chat === null) {
                AssistantDialog::saveHistory($uid, array_merge($history, [['role' => 'assistant', 'content' => $out['error']]]));
            }

            // Not stored in a separate chat: an error is not a memory. The caller offers a retry.
            return $out;
        }
        $reply = trim((string)$out['text']);
        if ($reply === '') {
            $reply = t('assistant.chat.thinking');
        }
        if ($out['pending_actions'] === [] && preg_match(
            '/(?:' . I18n::wordsRe('assistant.words.press') . '.{0,48}|' . I18n::wordsRe('assistant.words.button') . '.{0,24})'
            . I18n::wordsRe('assistant.words.press_what') . '/iu',
            $reply
        )) {
            // The model told the user to press Confirm without queueing a write.
            $reply = AssistantConfig::t('assistant.confirm.not_queued');
        }
        $out['text'] = $reply;
        $out['usage'] = AssistantDialog::usageBrief(['ms' => (int)round((microtime(true) - $t0) * 1000)] + $out['usage']);
        if ($chat !== null) {
            $store = self::store();
            $mid = $store->addMessage((int)$chat['id'], 'assistant', $reply, $out['usage']['model'], null, array_diff_key($out['usage'], ['model' => 1]), $out['blocks']);
            $store->logContext((int)$chat['id'], $mid, $recall['method'], $recall['found'], (int)ceil(mb_strlen($recall['text'], 'UTF-8') / 3), $recall['ms']);
        } else {
            AssistantDialog::saveHistory($uid, array_merge($history, [['role' => 'assistant', 'content' => $reply, 'usage' => $out['usage'], 'blocks' => $out['blocks']]]));
        }

        return $out;
    }

    /** Everything the side panel shows. @return array<string,mixed> */
    public static function side(int $projectId, bool $archived, bool $all): array
    {
        $store = self::store();
        $limit = $all ? 500 : 100;
        $projects = $archived ? [] : $store->projects();
        foreach ($projects as $i => $p) {
            $projects[$i]['items'] = $store->chats(['project_id' => (int)$p['id'], 'limit' => (int)$p['id'] === $projectId ? 500 : 6]);
        }

        return [
            'projects' => $projects,
            // Pinned chats of every project; inside its folder such a chat stays as well.
            'pinned' => $archived ? [] : $store->chats(['pinned' => true, 'limit' => 100]),
            'chats' => $store->chats(($archived ? ['archived' => true] : ['project_id' => 0, 'pinned' => false]) + ['limit' => $limit]),
            'archived' => $archived,
            'more' => !$all,
            'limit' => $limit,
        ];
    }

    /** `projects.card.sections`: chats of the viewer in this project. Other people's chats are never counted or named. @param mixed $payload @return mixed */
    public static function projectCard($payload, ?MemStore $store = null)
    {
        $id = (int)($payload['project']['ID'] ?? 0);
        $store = $store ?? (self::enabled() ? self::store() : null);
        if ($id < 1 || $store === null || $store->project($id) === null) {
            return $payload;
        }
        $total = 0;
        foreach ($store->projects() as $p) {
            $total = $p['id'] === $id ? $p['chats'] : $total;
        }
        $chats = $store->chats(['project_id' => $id, 'limit' => 10]);
        $payload['sections'][] = [
            'id' => 'assistant',
            'title' => t('assistant.chats.card.title', ['name' => AssistantConfig::displayName(), 'n' => max($total, count($chats))]),
            'html' => View::capture('_project_card', ['project_id' => $id, 'chats' => $chats], 'assistant'),
        ];
        // Titles of personal chats stay on the page: this answer is also read by outside agents.
        $payload['json_sections']['assistant'] = ['chats' => max($total, count($chats)), 'href' => '/assistant?project=' . $id];

        return $payload;
    }

    /** The owner searching own history by hand: isolated projects are included, isolation limits the model only. @return list<array<string,string>> */
    public static function search(string $q): array
    {
        $q = mb_substr(trim($q), 0, 300, 'UTF-8');
        if ($q === '') {
            return [];
        }
        $store = self::store();
        $out = [];
        foreach ($store->chats(['q' => $q, 'limit' => 8]) as $c) {
            $out[] = ['href' => self::url((int)$c['id']), 'title' => (string)$c['title'], 'text' => '', 'date' => date('d.m.Y', (int)$c['dt_update'])];
        }
        $search = new MemSearch(MemScope::current());
        $rows = $search->search($q, ['limit' => 20]);
        foreach ($store->projects() as $p) {
            if (!empty($p['isolated'])) {
                $rows = array_merge($rows, $search->search($q, ['limit' => 10, 'project_id' => (int)$p['id']]));
            }
        }
        usort($rows, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $seen = [];
        foreach ($rows as $r) {
            if (isset($seen[$r['message_id']]) || count($seen) >= 20) {
                continue;
            }
            $seen[$r['message_id']] = true;
            $out[] = [
                'href' => self::url((int)$r['chat_id'], (int)$r['message_id']),
                'title' => (string)$r['chat_title'],
                'text' => mb_substr((string)$r['body'], 0, 180, 'UTF-8'),
                'date' => date('d.m.Y', (int)$r['dt']),
            ];
        }

        return $out;
    }
}
