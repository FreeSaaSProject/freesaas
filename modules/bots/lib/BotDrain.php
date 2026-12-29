<?php
declare(strict_types=1);

/** Drain pending base_telegram_sends to Telegram and/or Max. */
final class BotDrain
{
    /**
     * @return array{processed:int,sent:int,skipped:int,errors:int,items:list<array<string,mixed>>}
     */
    public static function run(int $limit = 20, ?string $audience = null): array
    {
        $out = [
            'processed' => 0,
            'sent' => 0,
            'skipped' => 0,
            'errors' => 0,
            'items' => [],
        ];
        $rows = BotSendsRepository::claimPending($limit, $audience);
        foreach ($rows as $row) {
            $out['processed']++;
            $result = self::processRow($row);
            $out['items'][] = $result;
            if (($result['status'] ?? '') === 'sent') {
                $out['sent']++;
            } elseif (($result['status'] ?? '') === 'skipped') {
                $out['skipped']++;
            } else {
                $out['errors']++;
            }
        }
        return $out;
    }

    /**
     * Token for a send: registry bot when the row pins BOT_CODE (strict: no fallback),
     * else the legacy staff|client channel of the row audience.
     */
    public static function token(string $botCode, string $audience, string $platform): string
    {
        if ($botCode !== '') {
            $ch = BotRegistry::channel($botCode, $platform);
            return $ch !== null ? $ch['token'] : '';
        }
        $ch = BotsConfig::channel($audience, $platform);
        return $ch !== null ? $ch['token'] : '';
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function processRow(array $row): array
    {
        $id = (int)($row['ID'] ?? 0);
        $userId = (int)($row['ID_USER'] ?? 0);
        $source = (int)($row['BOT_SOURCE'] ?? BotSendsRepository::SOURCE_STAFF);
        $audience = BotSendsRepository::sourceToAudience($source);
        $name = (string)($row['NAME'] ?? '');
        $now = time();

        $deadline = isset($row['DT_SEND_DEADLINE']) ? (int)$row['DT_SEND_DEADLINE'] : 0;
        if ($deadline > 0 && $now > $deadline) {
            BotSendsRepository::mark($id, BotSendsRepository::STATUS_SKIPPED, t('bots.send.skipped_deadline'));
            return ['id' => $id, 'name' => $name, 'status' => 'skipped', 'reason' => 'deadline'];
        }

        [$rawText, $images] = BotSendsRepository::extractImages((string)($row['TEXT'] ?? ''));
        [$text, $markup] = BotSendsRepository::extractButtons($rawText);
        if (trim($text) === '') {
            $text = t('bots.send.default_text');
        }

        $fixedChat = trim((string)($row['CHAT_ID'] ?? ''));
        $platform = BotSendsRepository::normalizePlatform((string)($row['PLATFORM'] ?? ''));
        // Direct mode: CHAT_ID + PLATFORM set (group / fixed recipient). Skip bot_links.
        if ($fixedChat !== '' && $platform !== '') {
            return self::sendDirect(
                $id,
                $name,
                $audience,
                $platform,
                $fixedChat,
                $text,
                $markup,
                $images,
                trim((string)($row['BOT_CODE'] ?? ''))
            );
        }

        $targets = $audience === 'client'
            ? BotIdentity::clientTargets($userId)
            : BotIdentity::staffTargets($userId);

        if (!empty($targets['bot_no_send'])) {
            BotSendsRepository::mark($id, BotSendsRepository::STATUS_SKIPPED, t('bots.send.skipped_no_send'));
            return ['id' => $id, 'name' => $name, 'status' => 'skipped', 'reason' => 'BOT_NO_SEND'];
        }

        $tgChat = $targets['telegram'];
        $maxChat = $targets['max'];
        if ($platform === 'telegram') {
            $maxChat = '';
        } elseif ($platform === 'max') {
            $tgChat = '';
        }
        if ($tgChat === '' && $maxChat === '') {
            BotSendsRepository::mark($id, BotSendsRepository::STATUS_ERROR, t('bots.send.err_no_chat'), 'no CHAT_ID');
            return ['id' => $id, 'name' => $name, 'status' => 'error', 'reason' => 'no_chat'];
        }
        if ($fixedChat === '') {
            BotSendsRepository::setChatId($id, $tgChat !== '' ? $tgChat : $maxChat);
        }

        $okTg = false;
        $okMax = false;
        $errTg = '';
        $errMax = '';
        $resTg = null;
        $resMax = null;

        $botCode = trim((string)($row['BOT_CODE'] ?? ''));
        if ($tgChat !== '') {
            $tok = self::token($botCode, $audience, 'telegram');
            if ($tok !== '') {
                $resTg = BotClient::sendWithImages('telegram', $tok, $tgChat, $text, $markup, $images);
                $okTg = !empty($resTg['ok']);
                if (!$okTg) {
                    $errTg = (string)($resTg['error'] ?? 'tg error');
                }
            }
        }
        if ($maxChat !== '') {
            $tok = self::token($botCode, $audience, 'max');
            if ($tok !== '') {
                $resMax = BotClient::sendWithImages('max', $tok, $maxChat, $text, $markup, $images);
                $okMax = !empty($resMax['ok']);
                if (!$okMax) {
                    $errMax = (string)($resMax['error'] ?? 'max error');
                }
            }
        }

        $platformMsgId = '';
        if ($okMax && is_array($resMax)) {
            $platformMsgId = (string)(BotClient::extractMessageId('max', $resMax['data'] ?? null) ?? '');
        }
        if ($platformMsgId === '' && $okTg && is_array($resTg)) {
            $platformMsgId = (string)(BotClient::extractMessageId('telegram', $resTg['data'] ?? null) ?? '');
        }

        if ($okTg || $okMax) {
            $where = ($okTg && $okMax) ? 'Telegram+Max' : ($okTg ? 'Telegram' : 'Max');
            BotSendsRepository::mark(
                $id,
                BotSendsRepository::STATUS_SENT,
                t('bots.send.sent', ['where' => $where]),
                '',
                $platformMsgId
            );
            return ['id' => $id, 'name' => $name, 'status' => 'sent', 'via' => $where, 'platform_msg_id' => $platformMsgId];
        }
        $err = $errTg !== '' ? $errTg : $errMax;
        if ($err === '') {
            $err = t('bots.send.err_no_token');
        }
        BotSendsRepository::mark($id, BotSendsRepository::STATUS_ERROR, t('bots.send.err_send'), $err);
        return ['id' => $id, 'name' => $name, 'status' => 'error', 'reason' => $err];
    }

    /**
     * @param array<string,mixed>|null $markup
     * @return array<string,mixed>
     */
    private static function sendDirect(
        int $id,
        string $name,
        string $audience,
        string $platform,
        string $chatId,
        string $text,
        ?array $markup,
        array $images = [],
        string $botCode = ''
    ): array {
        $wantTg = $platform === 'telegram' || $platform === 'both';
        $wantMax = $platform === 'max' || $platform === 'both';
        $okTg = false;
        $okMax = false;
        $errTg = '';
        $errMax = '';
        $resTg = null;
        $resMax = null;

        if ($wantTg) {
            $tok = self::token($botCode, $audience, 'telegram');
            if ($tok !== '') {
                $resTg = BotClient::sendWithImages('telegram', $tok, $chatId, $text, $markup, $images);
                $okTg = !empty($resTg['ok']);
                if (!$okTg) {
                    $errTg = (string)($resTg['error'] ?? 'tg error');
                }
            } else {
                $errTg = t('bots.send.err_no_token');
            }
        }
        if ($wantMax) {
            $tok = self::token($botCode, $audience, 'max');
            if ($tok !== '') {
                $resMax = BotClient::sendWithImages('max', $tok, $chatId, $text, $markup, $images);
                $okMax = !empty($resMax['ok']);
                if (!$okMax) {
                    $errMax = (string)($resMax['error'] ?? 'max error');
                }
            } else {
                $errMax = t('bots.send.err_no_token');
            }
        }

        $platformMsgId = '';
        if ($okMax && is_array($resMax)) {
            $platformMsgId = (string)(BotClient::extractMessageId('max', $resMax['data'] ?? null) ?? '');
        }
        if ($platformMsgId === '' && $okTg && is_array($resTg)) {
            $platformMsgId = (string)(BotClient::extractMessageId('telegram', $resTg['data'] ?? null) ?? '');
        }

        if ($okTg || $okMax) {
            $where = ($okTg && $okMax) ? 'Telegram+Max' : ($okTg ? 'Telegram' : 'Max');
            BotSendsRepository::mark(
                $id,
                BotSendsRepository::STATUS_SENT,
                t('bots.send.sent', ['where' => $where]),
                '',
                $platformMsgId
            );
            return [
                'id' => $id,
                'name' => $name,
                'status' => 'sent',
                'via' => $where,
                'direct' => true,
                'platform_msg_id' => $platformMsgId,
            ];
        }
        $err = $errTg !== '' ? $errTg : $errMax;
        if ($err === '') {
            $err = t('bots.send.err_no_token');
        }
        BotSendsRepository::mark($id, BotSendsRepository::STATUS_ERROR, t('bots.send.err_send'), $err);
        return ['id' => $id, 'name' => $name, 'status' => 'error', 'reason' => $err, 'direct' => true];
    }
}
