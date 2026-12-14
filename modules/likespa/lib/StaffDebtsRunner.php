<?php
declare(strict_types=1);

/**
 * Oper gens/debts.php: scan staff NFC bracelets via 1C debt_detail, post hits to a news ticket.
 * Optional soft bots: DM debtor a configurable warning (once per day per user).
 */
final class StaffDebtsRunner
{
    /**
     * @return array{
     *   ok:bool,
     *   skipped:int,
     *   scanned:int,
     *   with_debt:int,
     *   posted:int,
     *   bot_queued:int,
     *   errors:int,
     *   excluded:int,
     *   message:string,
     *   lines:list<string>
     * }
     */
    public static function run(): array
    {
        $empty = static function (string $message, bool $ok = true, int $skipped = 1): array {
            return [
                'ok' => $ok,
                'skipped' => $skipped,
                'scanned' => 0,
                'with_debt' => 0,
                'posted' => 0,
                'bot_queued' => 0,
                'errors' => 0,
                'excluded' => 0,
                'message' => $message,
                'lines' => [],
            ];
        };

        if (!LikespaConfig::staffDebtsEnabled()) {
            return $empty(t('likespa.staff_debts.err.disabled'));
        }
        if (!ModuleManager::isEnabled('terminals')
            || !class_exists(StaffBraceletsRepository::class, false)
            || !class_exists(OnecClient::class, false)
            || !class_exists(TerminalsConfig::class, false)
        ) {
            return $empty(t('likespa.staff_debts.err.need_terminals'), false);
        }
        if (!ModuleManager::isEnabled('comments') || !class_exists(CommentsRepository::class, false)) {
            return $empty(t('likespa.staff_debts.err.need_comments'), false);
        }
        if (!TerminalsConfig::onecLive()) {
            return $empty(
                TerminalsConfig::onecEnabled()
                    ? t('likespa.staff_debts.err.onec_config')
                    : t('likespa.staff_debts.err.onec_disabled'),
                false
            );
        }

        $newsId = LikespaConfig::staffDebtsNewsId();
        $authorId = LikespaConfig::staffDebtsCommentUserId();
        if ($newsId < 1) {
            return $empty(t('likespa.staff_debts.err.need_news'), false);
        }
        if ($authorId < 1) {
            return $empty(t('likespa.staff_debts.err.need_author'), false);
        }
        if (!StaffBraceletsRepository::tableReady()) {
            return $empty(t('likespa.staff_debts.err.no_bracelets_table'), false);
        }

        $rows = StaffBraceletsRepository::listAll();
        $exclude = array_fill_keys(LikespaConfig::staffDebtsExcludeUserIds(), true);
        $botWarn = LikespaConfig::staffDebtsBotWarnEnabled();
        $scanned = 0;
        $withDebt = 0;
        $posted = 0;
        $botQueued = 0;
        $errors = 0;
        $excluded = 0;
        $lines = [];

        foreach ($rows as $row) {
            $userId = (int)($row['user_id'] ?? 0);
            $uid = (string)($row['uid'] ?? '');
            $name = trim((string)($row['name'] ?? ''));
            if ($name === '') {
                $name = '#' . $userId;
            }
            if ($uid === '') {
                continue;
            }
            if ($userId > 0 && isset($exclude[$userId])) {
                $excluded++;
                $lines[] = t('likespa.staff_debts.line.excluded', ['name' => $name]);
                continue;
            }
            $scanned++;

            $card = OnecClient::braceletUidToCard($uid);
            $cardRes = OnecClient::raw('GET', 'client_by_card/?card=' . rawurlencode($card));
            if (empty($cardRes['ok']) || !is_array($cardRes['decoded'] ?? null)) {
                $errors++;
                $lines[] = t('likespa.staff_debts.line.card_fail', [
                    'name' => $name,
                    'err' => (string)($cardRes['error'] ?? 'client_by_card'),
                ]);
                continue;
            }
            $decoded = $cardRes['decoded'];
            $cardRow = is_array($decoded['data'] ?? null) ? $decoded['data'] : $decoded;
            if ($cardRow === $decoded && isset($decoded[0]) && is_array($decoded[0])) {
                $cardRow = $decoded[0];
            }
            $clientId = (string)($cardRow['client_id'] ?? $cardRow['ClientId'] ?? $cardRow['id'] ?? '');
            if ($clientId === '' || $clientId === '00000000-0000-0000-0000-000000000000') {
                $errors++;
                $lines[] = t('likespa.staff_debts.line.no_client', ['name' => $name]);
                continue;
            }

            $debtRes = OnecClient::raw('GET', 'debt_detail/?client_id=' . rawurlencode($clientId));
            if (empty($debtRes['ok']) || !is_array($debtRes['decoded'] ?? null)) {
                $errors++;
                $lines[] = t('likespa.staff_debts.line.debt_fail', [
                    'name' => $name,
                    'err' => (string)($debtRes['error'] ?? 'debt_detail'),
                ]);
                continue;
            }
            $debt = $debtRes['decoded'];
            $totalCost = (float)($debt['TotalCost'] ?? $debt['totalCost'] ?? 0);
            if ($totalCost <= 0) {
                $lines[] = t('likespa.staff_debts.line.clear', ['name' => $name]);
                continue;
            }

            $withDebt++;
            $itemsHtml = '';
            $items = $debt['data'] ?? null;
            if (is_array($items)) {
                foreach ($items as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $itemsHtml .= '<li>'
                        . e((string)($item['date'] ?? ''))
                        . ' / '
                        . e((string)($item['operation'] ?? ''))
                        . ': '
                        . e((string)($item['cost'] ?? ''))
                        . '</li>';
                }
            }
            $sumDisp = rtrim(rtrim(number_format($totalCost, 2, '.', ''), '0'), '.');
            $log = ' ' . e($name) . ' <b>' . te('likespa.staff_debts.marker') . '</b>: ' . e($sumDisp);
            if ($itemsHtml !== '') {
                $log .= '<br><ul>' . $itemsHtml . '</ul>';
            }

            try {
                CommentsRepository::add($newsId, $authorId, $log, ['touch_readers' => 'none']);
                $posted++;
                $lines[] = t('likespa.staff_debts.line.posted', [
                    'name' => $name,
                    'sum' => $sumDisp,
                ]);
            } catch (Throwable $e) {
                $errors++;
                $lines[] = t('likespa.staff_debts.line.post_fail', [
                    'name' => $name,
                    'err' => $e->getMessage(),
                ]);
            }

            if ($botWarn) {
                $botQueued += self::enqueueBotWarn($userId, $name, $sumDisp, $lines, $errors);
            }
        }

        $message = t('likespa.staff_debts.summary', [
            'scanned' => (string)$scanned,
            'with_debt' => (string)$withDebt,
            'posted' => (string)$posted,
            'bot_queued' => (string)$botQueued,
            'errors' => (string)$errors,
            'excluded' => (string)$excluded,
        ]);

        return [
            'ok' => $errors === 0,
            'skipped' => $excluded,
            'scanned' => $scanned,
            'with_debt' => $withDebt,
            'posted' => $posted,
            'bot_queued' => $botQueued,
            'errors' => $errors,
            'excluded' => $excluded,
            'message' => $message,
            'lines' => $lines,
        ];
    }

    /**
     * Soft bots DM. Returns 1 if queued (or already pending same dedupe), else 0.
     *
     * @param list<string> $lines
     */
    private static function enqueueBotWarn(int $userId, string $name, string $sumDisp, array &$lines, int &$errors): int
    {
        if ($userId < 1) {
            $lines[] = t('likespa.staff_debts.line.bot_skip_no_user', ['name' => $name]);
            return 0;
        }
        if (!ModuleManager::isEnabled('bots') || !class_exists(BotSend::class, false)) {
            $lines[] = t('likespa.staff_debts.line.bot_skip_no_bots', ['name' => $name]);
            return 0;
        }

        $custom = LikespaConfig::staffDebtsBotWarnText();
        if ($custom !== '') {
            $text = str_replace('{sum}', $sumDisp, $custom);
        } else {
            $text = t('likespa.staff_debts.bot.warn', ['sum' => $sumDisp]);
        }
        $text = trim($text);
        if ($text === '') {
            $lines[] = t('likespa.staff_debts.line.bot_fail', [
                'name' => $name,
                'err' => 'empty text',
            ]);
            $errors++;
            return 0;
        }

        try {
            $qid = BotSend::enqueue([
                'audience' => 'staff',
                'user_id' => $userId,
                'text' => $text,
                'name' => 'likespa_staff_debt',
                'dedupe_key' => 'likespa.staff_debt.' . $userId . '.' . date('Ymd'),
                'id_event' => $userId,
                'id_operator' => 0,
            ]);
            if ($qid > 0) {
                $lines[] = t('likespa.staff_debts.line.bot_queued', ['name' => $name]);
                return 1;
            }
            $lines[] = t('likespa.staff_debts.line.bot_fail', [
                'name' => $name,
                'err' => 'not queued',
            ]);
            $errors++;
            return 0;
        } catch (Throwable $e) {
            $errors++;
            $lines[] = t('likespa.staff_debts.line.bot_fail', [
                'name' => $name,
                'err' => $e->getMessage(),
            ]);
            return 0;
        }
    }
}
