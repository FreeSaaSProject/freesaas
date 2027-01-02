<?php
declare(strict_types=1);

/** Connects selected search hits, one channel window per tick. */
final class MessagesConnect
{
    public const TYPE = 'messages.connect';

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    public static function onStart(array $job, array $opts): array
    {
        MessagesOwner::userId();
        $job = MessagesOwner::stampJob($job);
        $items = self::items($job['items'] ?? null);
        if ($items === []) {
            throw new InvalidArgumentException(t('messages.err.peer'));
        }
        $job['items'] = $items;
        $job['step'] = 0;
        $job['opened'] = [];
        $job['query'] = trim((string)($job['query'] ?? ''));
        $job['progress'] = 0;
        $job['progress_overall'] = 0;
        $job['message'] = t('messages.longjob.connect_start');
        LongJob::appendLog($job, (string)$job['message']);
        return $job;
    }

    /**
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    public static function tick(array $job): array
    {
        $userId = MessagesOwner::jobUserId($job);
        $items = self::items($job['items'] ?? null);
        $step = (int)($job['step'] ?? 0);
        $opened = is_array($job['opened'] ?? null) ? $job['opened'] : [];
        if ($items === []) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = t('messages.err.peer');
            $job['message'] = (string)$job['error'];
            return $job;
        }
        if ($step >= count($items)) {
            return self::finish($job, $opened);
        }
        $item = $items[$step];
        $account = MessagesRepository::account($userId, (int)$item['account_id']);
        $label = is_array($account) ? MessagesUi::accountLabel($account) : t('messages.channel.other');
        $job['message'] = t('messages.longjob.connect_where', ['where' => $label]);
        LongJob::appendLog($job, (string)$job['message']);
        $chat = MessagesFind::open(
            $userId,
            (int)$item['account_id'],
            (string)$item['peer_ext'],
            (string)$item['name'],
            (string)$item['phone'],
            (string)$item['chat_ext'],
            (string)$item['kind'],
            (int)$item['contact_id']
        );
        $opened[] = (int)$chat['ID'];
        $step++;
        $job['step'] = $step;
        $job['opened'] = $opened;
        $pct = (int)floor(($step / max(1, count($items))) * 100);
        $job['progress'] = $pct;
        $job['progress_overall'] = $pct;
        if ($step >= count($items)) {
            return self::finish($job, $opened);
        }
        return $job;
    }

    /**
     * @param mixed $raw
     * @return list<array{account_id:int,peer_ext:string,chat_ext:string,kind:string,name:string,phone:string,contact_id:int}>
     */
    public static function items($raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return [];
        }
        $items = [];
        foreach ($raw as $row) {
            if (!is_array($row)) {
                continue;
            }
            $peer = trim((string)($row['peer_ext'] ?? ''));
            $chatExt = trim((string)($row['chat_ext'] ?? ''));
            $accountId = (int)($row['account_id'] ?? 0);
            if ($accountId < 1 || ($peer === '' && $chatExt === '')) {
                continue;
            }
            $items[] = [
                'account_id' => $accountId,
                'peer_ext' => $peer,
                'chat_ext' => $chatExt,
                'kind' => in_array((string)($row['kind'] ?? ''), ['direct', 'group', 'bot', 'channel'], true) ? (string)$row['kind'] : 'direct',
                'name' => trim((string)($row['name'] ?? '')),
                'phone' => trim((string)($row['phone'] ?? '')),
                'contact_id' => (int)($row['contact_id'] ?? 0),
            ];
        }
        return $items;
    }

    /**
     * @param array<string,mixed> $job
     * @param list<int> $opened
     * @return array<string,mixed>
     */
    private static function finish(array $job, array $opened): array
    {
        $job['status'] = LongJob::STATUS_DONE;
        $job['progress'] = 100;
        $job['progress_overall'] = 100;
        $job['result'] = ['chat_ids' => $opened, 'query' => (string)($job['query'] ?? '')];
        $job['message'] = t('messages.longjob.connect_done', ['n' => (string)count($opened)]);
        LongJob::appendLog($job, (string)$job['message']);
        return $job;
    }
}
