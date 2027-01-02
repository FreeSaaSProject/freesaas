<?php
declare(strict_types=1);

/** Searches saved contacts, then one channel window per tick. */
final class MessagesSearch
{
    public const TYPE = 'messages.find';

    /**
     * Checkboxes shown before a search runs.
     *
     * @param array<string,mixed>|null $contact
     * @param list<string> $pickedQueries
     * @param list<int> $pickedAccounts
     * @return array{q:string,queries:list<array{value:string,checked:bool}>,accounts:list<array{id:int,label:string,checked:bool}>}
     */
    public static function plan(int $userId, string $query, ?array $contact = null, array $pickedQueries = [], array $pickedAccounts = []): array
    {
        $query = trim($query);
        $name = '';
        $phone = '';
        $linked = [];
        if (is_array($contact)) {
            $name = trim((string)($contact['NAME'] ?? ''));
            $phone = MessagesContacts::digits((string)($contact['PHONE'] ?? ''));
            foreach (MessagesContacts::links($userId, (int)($contact['ID'] ?? 0)) as $link) {
                $linked[(int)($link['ACCOUNT_ID'] ?? 0)] = true;
            }
            if ($query === '') {
                $query = $name !== '' ? $name : $phone;
            }
        }
        $variants = [];
        $add = static function (string $value) use (&$variants): void {
            $value = trim($value);
            if ($value !== '' && !in_array($value, $variants, true)) {
                $variants[] = $value;
            }
        };
        if ($name !== '' || $phone !== '') {
            foreach (MessagesContacts::searchQueries($name, $phone) as $one) {
                $add($one);
            }
        }
        if ($query !== '') {
            foreach (MessagesContacts::searchQueries($query) as $one) {
                $add($one);
            }
        }
        $pickedQueries = self::stringList($pickedQueries);
        $pickedAccounts = self::intList($pickedAccounts);
        $norm = static function (string $value): string {
            return mb_strtolower(trim($value), 'UTF-8');
        };
        $has = static function (string $value, array $list) use ($norm): bool {
            $want = $norm($value);
            foreach ($list as $one) {
                if ($norm((string)$one) === $want) {
                    return true;
                }
            }
            return false;
        };
        $defaultQueries = [];
        if ($name !== '') {
            $defaultQueries[] = $name;
            $clean = implode(' ', MessagesContacts::nameTokens($name));
            if ($clean !== '') {
                $defaultQueries[] = $clean;
            }
        }
        if ($phone !== '' && strlen($phone) >= 7) {
            $defaultQueries[] = $phone;
        }
        if ($query !== '') {
            $defaultQueries[] = $query;
        }
        $queries = [];
        foreach ($variants as $value) {
            $checked = $pickedQueries !== []
                ? $has($value, $pickedQueries)
                : $has($value, $defaultQueries);
            $queries[] = ['value' => $value, 'checked' => $checked];
        }
        foreach ($pickedQueries as $value) {
            if (!$has($value, array_column($queries, 'value'))) {
                $queries[] = ['value' => $value, 'checked' => true];
            }
        }
        $accounts = [];
        foreach (MessagesFind::searchAccounts($userId, 0) as $account) {
            $id = (int)$account['ID'];
            if ($pickedAccounts !== []) {
                $checked = in_array($id, $pickedAccounts, true);
            } elseif ($linked !== []) {
                $checked = isset($linked[$id]);
            } else {
                $checked = false;
            }
            $accounts[] = [
                'id' => $id,
                'label' => (string)$account['label'],
                'checked' => $checked,
            ];
        }
        return ['q' => $query, 'queries' => $queries, 'accounts' => $accounts];
    }

    /**
     * @param mixed $raw
     * @return list<string>
     */
    public static function stringList($raw): array
    {
        if (is_string($raw)) {
            $trim = trim($raw);
            if ($trim === '') {
                return [];
            }
            if ($trim[0] === '[') {
                $decoded = json_decode($trim, true);
                $raw = is_array($decoded) ? $decoded : (preg_split('/\s*,\s*/', $trim) ?: []);
            } else {
                $raw = preg_split('/\s*,\s*/', $trim) ?: [];
            }
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $value) {
            $value = trim((string)$value);
            if ($value !== '' && !in_array($value, $out, true)) {
                $out[] = $value;
            }
        }
        return $out;
    }

    /**
     * Keep a name typed in the search field even when the checkboxes list other variants.
     *
     * @param list<string> $queries
     * @return list<string>
     */
    public static function mergeTyped(array $queries, string $typed): array
    {
        $queries = self::stringList($queries);
        $typed = trim($typed);
        if ($typed === '') {
            return $queries;
        }
        $want = mb_strtolower($typed, 'UTF-8');
        foreach ($queries as $one) {
            if (mb_strtolower($one, 'UTF-8') === $want) {
                return $queries;
            }
        }
        $queries[] = $typed;
        return $queries;
    }

    /**
     * @param mixed $raw
     * @return list<int>
     */
    public static function intList($raw): array
    {
        $out = [];
        foreach (self::stringList($raw) as $value) {
            $id = (int)$value;
            if ($id > 0 && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    public static function onStart(array $job, array $opts): array
    {
        $userId = MessagesOwner::userId();
        $job = MessagesOwner::stampJob($job);
        $query = trim((string)($job['query'] ?? ''));
        $contactId = (int)($job['contact_id'] ?? 0);
        $queries = self::stringList($job['queries'] ?? []);
        if ($contactId > 0) {
            $contact = MessagesContacts::find($userId, $contactId);
            if (!is_array($contact)) {
                throw new InvalidArgumentException(t('messages.err.not_found'));
            }
            if ($query === '') {
                $query = trim((string)$contact['NAME']);
            }
            if ($query === '') {
                $query = MessagesContacts::digits((string)($contact['PHONE'] ?? ''));
            }
        }
        if ($queries === [] && $query !== '') {
            $queries[] = $query;
        }
        if ($queries === []) {
            throw new InvalidArgumentException(t('messages.find.need_query'));
        }
        if ($query === '') {
            $query = $queries[0];
        }
        $accountIds = self::intList($job['account_ids'] ?? []);
        $accountId = (int)($job['account_id'] ?? 0);
        if ($accountIds === [] && $accountId > 0) {
            $accountIds[] = $accountId;
        }
        $scoped = !empty($job['scoped']);
        if ($scoped && $accountIds === []) {
            throw new InvalidArgumentException(t('messages.find.need_where'));
        }
        $accounts = [];
        if ($accountIds === []) {
            $accounts = MessagesFind::searchAccounts($userId, 0);
        } else {
            foreach ($accountIds as $id) {
                foreach (MessagesFind::searchAccounts($userId, $id) as $account) {
                    $accounts[] = $account;
                }
            }
        }
        if ($accounts === [] && $scoped) {
            throw new InvalidArgumentException(t('messages.find.need_where'));
        }
        $steps = [];
        foreach ($queries as $one) {
            $steps[] = ['kind' => 'local', 'query' => $one, 'label' => t('messages.longjob.search_local')];
            foreach ($accounts as $account) {
                $steps[] = [
                    'kind' => 'account',
                    'account_id' => (int)$account['ID'],
                    'query' => $one,
                    'label' => t('messages.longjob.search_worker', ['where' => (string)$account['label']]),
                ];
            }
        }
        $job['query'] = $query;
        $job['queries'] = $queries;
        $job['contact_id'] = $contactId;
        $job['account_id'] = count($accountIds) === 1 ? $accountIds[0] : 0;
        $job['account_ids'] = $accountIds;
        $job['steps'] = $steps;
        $job['step'] = 0;
        $job['people'] = [];
        $job['seen'] = [];
        $job['progress'] = 0;
        $job['progress_overall'] = 0;
        $job['message'] = t('messages.longjob.search_start', ['q' => $query]);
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
        $query = trim((string)($job['query'] ?? ''));
        $steps = is_array($job['steps'] ?? null) ? $job['steps'] : [];
        $step = (int)($job['step'] ?? 0);
        $people = is_array($job['people'] ?? null) ? $job['people'] : [];
        $seen = is_array($job['seen'] ?? null) ? $job['seen'] : [];
        if ($query === '' || $steps === []) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = t('messages.err.action');
            $job['message'] = (string)$job['error'];
            return $job;
        }
        if ($step >= count($steps)) {
            return self::finish($job, $people);
        }
        $current = is_array($steps[$step]) ? $steps[$step] : [];
        $stepQuery = trim((string)($current['query'] ?? $query));
        $label = trim((string)($current['label'] ?? ''));
        $job['message'] = t('messages.longjob.search_where', ['q' => $stepQuery, 'where' => $label]);
        LongJob::appendLog($job, (string)$job['message']);
        if ((string)($current['kind'] ?? '') === 'local') {
            $found = MessagesFind::searchLocal($userId, $stepQuery);
            $people = array_merge($people, $found);
            $seen = MessagesFind::seenKeys($people);
        } else {
            $account = MessagesRepository::account($userId, (int)($current['account_id'] ?? 0));
            if (is_array($account)) {
                $people = array_merge($people, MessagesFind::searchAccount($userId, $account, $stepQuery, $seen));
                $seen = MessagesFind::seenKeys($people);
            }
        }
        $step++;
        $job['step'] = $step;
        $job['people'] = $people;
        $job['seen'] = $seen;
        $total = max(1, count($steps));
        $pct = (int)floor(($step / $total) * 100);
        $job['progress'] = $pct;
        $job['progress_overall'] = $pct;
        if ($step >= count($steps)) {
            return self::finish($job, $people);
        }
        return $job;
    }

    /**
     * @param array<string,mixed> $job
     * @param list<array<string,mixed>> $people
     * @return array<string,mixed>
     */
    private static function finish(array $job, array $people): array
    {
        $accountIds = self::intList($job['account_ids'] ?? []);
        if ($accountIds === [] && (int)($job['account_id'] ?? 0) > 0) {
            $accountIds[] = (int)$job['account_id'];
        }
        $people = MessagesFind::present(
            MessagesOwner::jobUserId($job),
            MessagesFind::filterAccounts($people, $accountIds),
            (int)($job['contact_id'] ?? 0)
        );
        $job['status'] = LongJob::STATUS_DONE;
        $job['progress'] = 100;
        $job['progress_overall'] = 100;
        $job['people'] = $people;
        $job['result'] = [
            'people' => $people,
            'query' => (string)($job['query'] ?? ''),
            'account_id' => (int)($job['account_id'] ?? 0),
            'account_ids' => $accountIds,
            'contact_id' => (int)($job['contact_id'] ?? 0),
        ];
        $job['message'] = t('messages.longjob.search_done', ['n' => (string)count($people)]);
        LongJob::appendLog($job, (string)$job['message']);
        return $job;
    }
}
