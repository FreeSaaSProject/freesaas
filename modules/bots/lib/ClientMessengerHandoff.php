<?php
declare(strict_types=1);

/**
 * Purpose client_messenger: client DM → human TYPE=2 ticket → staff reply back via same bot.
 */
final class ClientMessengerHandoff
{
    public const PURPOSE = 'client_messenger';
    public const PLUGIN = 'client_messenger';
    public const BOT_CODE = 'se15234958';
    public const COLOR_IN = 'm_in';

    public static function register(): void
    {
        EventBus::on('bots.purposes.collect', static function (array $payload): array {
            $purposes = is_array($payload['purposes'] ?? null) ? $payload['purposes'] : [];
            $purposes[self::PURPOSE] = [
                'label' => t('bots.purpose.client_messenger'),
                'module' => 'bots',
            ];
            $payload['purposes'] = $purposes;
            return $payload;
        });

        if (!class_exists('BotPlugins', false)) {
            return;
        }
        BotPlugins::register(self::PLUGIN, [
            'priority' => 20,
            'audiences' => ['client'],
            'purpose' => self::PURPOSE,
            'label' => 'bots.plugin.client_messenger',
            'module' => 'bots',
            'handle_text' => [self::class, 'handleText'],
            'handle_message' => [self::class, 'handleText'],
        ]);

        EventBus::on('comments.created', [self::class, 'onCommentCreated']);
        EventBus::on('clients.context.collect', [self::class, 'onContextCollect']);
    }

    /** @param array<string,mixed> $ctx */
    public static function handleText(array $ctx): ?bool
    {
        if (($ctx['audience'] ?? '') !== 'client') {
            return null;
        }
        $text = trim((string)($ctx['text'] ?? ''));
        if ($text === '') {
            return null;
        }
        $user = is_array($ctx['user'] ?? null) ? $ctx['user'] : null;
        $platform = (string)($ctx['platform'] ?? '');
        $chatId = (string)($ctx['chat_id'] ?? '');
        $bot = (string)($ctx['bot'] ?? '');
        $mid = (string)($ctx['message_id'] ?? '');

        $clientId = (int)($user['id'] ?? 0);
        $inboundId = 0;
        if (class_exists('BotInboundRepository', false)) {
            $inboundId = BotInboundRepository::add([
                'platform' => $platform,
                'bot_code' => $bot,
                'chat_id' => $chatId,
                'client_id' => $clientId,
                'direction' => 'in',
                'text' => $text,
                'external_mid' => $mid,
            ]);
        }

        if ($clientId < 1) {
            // Unlinked: BotWebhook already prompts auth when user is null; if we got here without user, stay quiet.
            return null;
        }

        if (class_exists('ClientIdentity', false) && $platform !== '' && $chatId !== '') {
            ClientIdentity::syncMessengerChannel($clientId, $platform, $chatId);
        }

        $newsId = self::ensureTicket($clientId, (string)($user['name'] ?? ''));
        if ($newsId > 0 && $inboundId > 0) {
            BotInboundRepository::setNewsId($inboundId, $newsId);
        }
        if ($newsId > 0 && class_exists('CommentsRepository', false)) {
            $authorId = self::systemAuthorId();
            try {
                CommentsRepository::add($newsId, $authorId, $text, [
                    'COLOR' => self::COLOR_IN,
                    'touch_readers' => 'assignees',
                ]);
            } catch (Throwable $e) {
                // keep inbound even if comment fails
            }
        }

        $token = (string)($ctx['token'] ?? '');
        if ($token !== '' && $chatId !== '' && class_exists('BotClient', false)) {
            BotClient::replyUi($ctx, t('bots.messenger.ack'), null);
        }
        return true;
    }

    public static function ensureTicket(int $clientId, string $clientName): int
    {
        if ($clientId < 1 || !class_exists('NewsRepository', false)) {
            return 0;
        }
        $existing = BotInboundRepository::findOpenTicket($clientId);
        if ($existing > 0) {
            return $existing;
        }
        $authorId = self::systemAuthorId();
        $name = $clientName !== ''
            ? t('bots.messenger.ticket_title', ['name' => $clientName])
            : t('bots.messenger.ticket_title_id', ['id' => $clientId]);
        $resp = '';
        $managerId = self::defaultManagerId();
        if ($managerId > 0) {
            $resp = '#' . $managerId . '#';
        }
        return NewsRepository::create([
            'TYPE' => 2,
            'NAME' => $name,
            'SHORT' => BotInboundRepository::ticketShort($clientId),
            'BIG' => t('bots.messenger.ticket_body', [
                'name' => $clientName !== '' ? $clientName : ('#' . $clientId),
                'id' => $clientId,
            ]),
            'USERS_RESP' => $resp,
            'ID_CURATOR' => $managerId > 0 ? $managerId : $authorId,
            'PID' => 0,
        ], $authorId);
    }

    /** @param array<string,mixed> $payload */
    public static function onCommentCreated(array $payload): array
    {
        $newsId = (int)($payload['news_id'] ?? 0);
        $commentId = (int)($payload['id'] ?? 0);
        $userId = (int)($payload['user_id'] ?? 0);
        if ($newsId < 1 || $commentId < 1 || !class_exists('NewsRepository', false)) {
            return $payload;
        }
        $news = NewsRepository::find($newsId);
        if (!is_array($news) || (int)($news['TYPE'] ?? 0) !== 2) {
            return $payload;
        }
        $clientId = BotInboundRepository::parseTicketClientId((string)($news['SHORT'] ?? ''));
        if ($clientId < 1) {
            return $payload;
        }
        $st = Database::pdo()->prepare('SELECT TEXT, COLOR, ID_USER FROM base_comments WHERE ID = ? LIMIT 1');
        $st->execute([$commentId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return $payload;
        }
        if ((string)($row['COLOR'] ?? '') === self::COLOR_IN) {
            return $payload; // client inbound — do not echo back
        }
        $text = trim((string)($row['TEXT'] ?? ''));
        if ($text === '' || !class_exists('BotSend', false)) {
            return $payload;
        }
        try {
            BotSend::enqueue([
                'audience' => 'client',
                'client_id' => $clientId,
                'purpose' => self::PURPOSE,
                'bot' => self::BOT_CODE,
                'text' => $text,
                'name' => 'messenger_reply',
                'id_operator' => $userId,
            ]);
            if (class_exists('BotInboundRepository', false)) {
                $targets = class_exists('BotIdentity', false) ? BotIdentity::clientTargets($clientId) : ['max' => '', 'telegram' => ''];
                $platform = $targets['max'] !== '' ? 'max' : ($targets['telegram'] !== '' ? 'telegram' : 'max');
                BotInboundRepository::add([
                    'platform' => $platform,
                    'bot_code' => self::BOT_CODE,
                    'chat_id' => $platform === 'max' ? (string)$targets['max'] : (string)$targets['telegram'],
                    'client_id' => $clientId,
                    'news_id' => $newsId,
                    'direction' => 'out',
                    'text' => $text,
                ]);
            }
        } catch (Throwable $e) {
            // queue may fail without token — ticket comment still saved
        }
        return $payload;
    }

    /** @param array<string,mixed> $payload */
    public static function onContextCollect(array $payload): array
    {
        $clientId = (int)($payload['client_id'] ?? 0);
        if ($clientId < 1 || !class_exists('BotInboundRepository', false) || !BotInboundRepository::tableReady()) {
            return $payload;
        }
        $limit = max(1, min(200, (int)($payload['limit'] ?? 80)));
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        $sources = is_array($payload['sources'] ?? null) ? $payload['sources'] : [];
        foreach (BotInboundRepository::listForClient($clientId, $limit) as $row) {
            $dir = (string)($row['DIRECTION'] ?? 'in') === 'out' ? 'out' : 'in';
            $preview = trim(mb_substr((string)($row['TEXT'] ?? ''), 0, 160));
            $newsId = (int)($row['NEWS_ID'] ?? 0);
            $items[] = [
                'source' => $dir === 'out' ? 'messenger_out' : 'messenger_in',
                'dir' => $dir,
                'id' => (int)$row['ID'],
                'at' => (int)($row['DTCREATE'] ?? 0),
                'subject' => $preview,
                'title' => $preview !== '' ? $preview : t('bots.messenger.context_empty_body'),
                'href' => $newsId > 0 ? '/news/' . $newsId : '/clients/' . $clientId,
                'meta' => [
                    'platform' => (string)($row['PLATFORM'] ?? ''),
                    'bot' => (string)($row['BOT_CODE'] ?? ''),
                ],
            ];
        }
        // Outbound queue rows for this client (legacy sends).
        if (class_exists('BotSendsRepository', false) && BotSendsRepository::tableReady()) {
            $botCol = Database::columnExists('base_telegram_sends', 'BOT_CODE') ? ', BOT_CODE' : '';
            $st = Database::pdo()->prepare(
                'SELECT ID, TEXT, STATUS, DTSEND, DTCREATE' . $botCol . '
                 FROM base_telegram_sends
                 WHERE BOT_SOURCE = ? AND ID_USER = ? AND STATUS IN (1,2,3)
                 ORDER BY CASE WHEN DTSEND > 0 THEN DTSEND ELSE DTCREATE END DESC, ID DESC
                 LIMIT ' . (int)$limit
            );
            $st->execute([BotLinksRepository::SOURCE_CLIENT, $clientId]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $at = (int)($row['DTSEND'] ?? 0);
                if ($at < 1) {
                    $at = (int)($row['DTCREATE'] ?? 0);
                }
                $preview = trim(mb_substr(preg_replace('/\[\[.*?\]\]/s', '', (string)($row['TEXT'] ?? '')) ?? '', 0, 160));
                $items[] = [
                    'source' => 'messenger_queue',
                    'dir' => 'out',
                    'id' => (int)$row['ID'],
                    'at' => $at,
                    'subject' => $preview,
                    'title' => $preview !== '' ? $preview : t('bots.messenger.context_empty_body'),
                    'href' => '/bots/sends',
                    'meta' => [
                        'status' => (int)($row['STATUS'] ?? 0),
                        'bot' => (string)($row['BOT_CODE'] ?? ''),
                    ],
                ];
            }
        }
        $sources[] = 'messenger';
        $payload['items'] = $items;
        $payload['sources'] = $sources;
        return $payload;
    }

    private static function systemAuthorId(): int
    {
        $m = self::defaultManagerId();
        if ($m > 0) {
            return $m;
        }
        if (class_exists('UsersRepository', false)) {
            foreach (UsersRepository::listEnabledStaff() as $u) {
                $id = (int)($u['id'] ?? 0);
                if ($id > 0) {
                    return $id;
                }
            }
        }
        return 1;
    }

    private static function defaultManagerId(): int
    {
        $cfg = (int)Config::get('bots', 'messenger_manager_user_id', 0);
        if ($cfg > 0) {
            return $cfg;
        }
        if (!class_exists('UsersRepository', false)) {
            return 0;
        }
        foreach (UsersRepository::listEnabledStaff() as $u) {
            $id = (int)($u['id'] ?? 0);
            if ($id > 0) {
                return $id;
            }
        }
        return 0;
    }
}
