<?php
declare(strict_types=1);

/**
 * Mine guest score phrases from cabin transcripts near oral invite creation
 * (±marginSec around DT_CREATE) and add missing keys to the score dictionary.
 */
final class PollSpeechDictEnrich
{
    /**
     * @param array{from_ts?:int,to_ts?:int,margin_sec?:int,dict_id?:int,dry_run?:bool} $opts
     * @return array{
     *   ok:bool,
     *   invites:int,
     *   records:int,
     *   candidates:array<string,int>,
     *   created:int,
     *   map_added:int,
     *   samples:list<array{invite_id:int,score:int,phrase:string,snippet:string}>
     * }
     */
    public static function enrichRange(array $opts = []): array
    {
        $from = (int)($opts['from_ts'] ?? 0);
        $to = (int)($opts['to_ts'] ?? 0);
        $margin = max(60, min(3600, (int)($opts['margin_sec'] ?? 900)));
        $dictId = max(1, (int)($opts['dict_id'] ?? PollSpeechConfig::dictId()));
        $dry = !empty($opts['dry_run']);

        $empty = [
            'ok' => false,
            'invites' => 0,
            'records' => 0,
            'candidates' => [],
            'created' => 0,
            'map_added' => 0,
            'samples' => [],
        ];
        if ($from < 1 || $to < $from
            || !Database::tableExists('base_poll_invites')
            || !Database::tableExists('base_records')
        ) {
            return $empty;
        }

        $pdo = Database::pdo();
        $st = $pdo->prepare(
            "SELECT i.ID AS id, i.DT_CREATE AS dt_create, i.ID_OPERATOR_LINKED AS id_linked,
                    i.ID_OPERATOR_CREATE AS id_create, i.ID_PROC AS id_proc,
                    p.ID_ADMIN AS proc_admin
             FROM base_poll_invites i
             INNER JOIN base_procedures p ON p.ID = i.ID_PROC
             WHERE i.ID_PROC > 0
               AND (i.CODE = '' OR i.LOG LIKE '%[ORAL_ASKED]%')
               AND i.DT_CREATE >= ? AND i.DT_CREATE <= ?
             ORDER BY i.ID ASC"
        );
        $st->execute([$from, $to]);
        $invites = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

        /** @var array<string,int> $candidates phrase => score */
        $candidates = [];
        /** @var list<array{invite_id:int,score:int,phrase:string,snippet:string}> $samples */
        $samples = [];
        $recordsSeen = [];

        foreach ($invites as $inv) {
            $inviteId = (int)$inv['id'];
            $created = (int)$inv['dt_create'];
            if ($created < 1) {
                continue;
            }
            $admins = [];
            foreach ([(int)$inv['id_linked'], (int)$inv['id_create'], (int)$inv['proc_admin']] as $aid) {
                if ($aid > 0) {
                    $admins[$aid] = $aid;
                }
            }
            if ($admins === []) {
                continue;
            }
            $winFrom = $created - $margin;
            $winTo = $created + $margin;
            $ph = implode(',', array_fill(0, count($admins), '?'));
            $sql = "SELECT ID AS id, ID_ADMIN AS id_admin, DT_RECORDED AS dt, TRANSCRIPTION AS t
                    FROM base_records
                    WHERE ID_ADMIN IN ($ph)
                      AND DT_RECORDED >= ? AND DT_RECORDED <= ?
                      AND TRANSCRIPTION IS NOT NULL AND TRANSCRIPTION <> ''";
            $params = array_merge(array_values($admins), [$winFrom, $winTo]);
            $rst = $pdo->prepare($sql);
            $rst->execute($params);
            while ($row = $rst->fetch(PDO::FETCH_ASSOC)) {
                $rid = (int)$row['id'];
                $recordsSeen[$rid] = true;
                $hits = self::extractScoresFromTranscription((string)$row['t']);
                foreach ($hits as $hit) {
                    $phrase = $hit['phrase'];
                    $score = $hit['score'];
                    if ($phrase === '' || $score < 1 || $score > 10) {
                        continue;
                    }
                    if (!isset($candidates[$phrase]) || $candidates[$phrase] === $score) {
                        $candidates[$phrase] = $score;
                    }
                    if (count($samples) < 40) {
                        $samples[] = [
                            'invite_id' => $inviteId,
                            'score' => $score,
                            'phrase' => $phrase,
                            'snippet' => $hit['snippet'],
                        ];
                    }
                }
            }
        }

        $created = 0;
        $mapAdded = 0;
        if (!$dry && $candidates !== [] && Database::tableExists('base_records_keys')) {
            $map = PollSpeechConfig::keyScoreMap();
            $find = $pdo->prepare(
                'SELECT ID FROM base_records_keys WHERE ID_DICTONARY = ? AND NAME = ? LIMIT 1'
            );
            $ins = $pdo->prepare(
                'INSERT INTO base_records_keys (DT_CREATE, NAME, DISABLED, ID_DICTONARY, ID_LOOKLIKE)
                 VALUES (?,?,0,?,0)'
            );
            foreach ($candidates as $phrase => $score) {
                $find->execute([$dictId, $phrase]);
                $kid = (int)$find->fetchColumn();
                if ($kid < 1) {
                    $ins->execute([time(), mb_substr($phrase, 0, 255), $dictId]);
                    $kid = (int)$pdo->lastInsertId();
                    $created++;
                }
                if ($kid > 0 && (!isset($map[$kid]) || (int)$map[$kid] !== $score)) {
                    $map[$kid] = $score;
                    $mapAdded++;
                }
            }
            Config::set('poll_speech', 'dict_id', (string)$dictId);
            Config::set(
                'poll_speech',
                'key_score_map',
                (string)json_encode($map, JSON_UNESCAPED_UNICODE)
            );
        }

        return [
            'ok' => true,
            'invites' => count($invites),
            'records' => count($recordsSeen),
            'candidates' => $candidates,
            'created' => $created,
            'map_added' => $mapAdded,
            'samples' => $samples,
        ];
    }

    /**
     * @return list<array{score:int,phrase:string,snippet:string}>
     */
    public static function extractScoresFromTranscription(string $transcription): array
    {
        $out = [];
        $plain = preg_replace('/\[\d{1,2}:\d{2}(?:->\d{1,2}:\d{2})?\]\s*/u', "\n", $transcription) ?? $transcription;
        $lines = preg_split('/\R+/u', $plain) ?: [];

        $n = count($lines);
        for ($i = 0; $i < $n; $i++) {
            $line = trim((string)$lines[$i]);
            // Ask for a numeric rating (not a generic «how was it»); the answer is read in the language of the question.
            $locale = '';
            foreach ($line !== '' ? I18n::supported() : [] as $loc) {
                if (preg_match('/' . I18n::wordsRe('poll_speech.words.ask', $loc) . '/iu', $line)) {
                    $locale = $loc;
                    break;
                }
            }
            if ($locale === '') {
                continue;
            }
            $re = static fn (string $key): string => I18n::wordsRe('poll_speech.words.' . $key, $locale);
            // Only guest replies AFTER the ask line (ask itself has «from 1 to 10»).
            $reply = [];
            for ($j = $i + 1; $j <= min($n - 1, $i + 4); $j++) {
                $t = trim((string)$lines[$j]);
                if ($t !== '') {
                    $reply[] = $t;
                }
            }
            // Same-line answer after ask (rare): keep text after «to 10».
            if (preg_match('/' . $re('to_ten') . '\s*[.?!]?\s*(.+)$/iu', $line, $sm)) {
                $tail = trim($sm[1]);
                if ($tail !== '' && !preg_match('/' . $re('ask') . '/iu', $tail)) {
                    array_unshift($reply, $tail);
                }
            }
            if ($reply === []) {
                continue;
            }
            $blob = implode(' ', $reply);
            // Drop admin thanks / next topic noise markers lightly.
            $snippet = mb_substr(trim($line . ' → ' . $blob), 0, 180);

            $hit = null;
            // Strong answer forms first (avoid «ten to seven» clock talk).
            foreach (self::scored('strong', $locale) as $word => $score) {
                if (preg_match('/' . preg_quote($word, '/') . '/iu', $blob)) {
                    $hit = ['score' => $score, 'phrase' => self::phrase($word, $locale), 'snippet' => $snippet];
                    break;
                }
            }
            $numbers = self::scored('numbers', $locale);
            if ($hit === null && preg_match('/(?:^|[^\d])(10|[1-9])(?!\d)(?!\s*' . $re('unit') . ')/iu', $blob, $m)) {
                // Ignore lone digits that are clearly time/price context.
                if (!preg_match('/\b(10|[1-9])\s*' . $re('unit') . '/iu', $blob)
                    && !preg_match('/' . $re('ten_to') . '/iu', $blob)
                ) {
                    $score = (int)$m[1];
                    $word = array_search($score, $numbers, true);
                    $hit = ['score' => $score, 'phrase' => self::phrase($word !== false ? (string)$word : (string)$score, $locale), 'snippet' => $snippet];
                }
            }
            if ($hit === null) {
                foreach (self::scored('praise', $locale) + $numbers as $word => $score) {
                    $w = preg_quote((string)$word, '/');
                    if (!preg_match('/\b' . $w . '\b/iu', $blob)
                        || preg_match('/\b' . $w . '\s+' . $re('minutes') . '/iu', $blob)
                        || preg_match('/' . $re('before') . '\s+' . $w . '/iu', $blob)
                    ) {
                        continue;
                    }
                    $hit = ['score' => $score, 'phrase' => self::phrase((string)$word, $locale), 'snippet' => $snippet];
                    break;
                }
            }
            if ($hit !== null) {
                $out[] = $hit;
            }
        }
        return $out;
    }

    /**
     * `word=score` lists of the dictionary.
     *
     * @return array<string,int>
     */
    private static function scored(string $key, string $locale): array
    {
        $out = [];
        foreach (I18n::words('poll_speech.words.' . $key, $locale) as $pair) {
            [$word, $score] = explode('=', $pair, 2) + [1 => '0'];
            $out[$word] = (int)$score;
        }
        return $out;
    }

    /** Key for the recognition dictionary: a bare number needs context («score eight»), a distinctive word does not. */
    private static function phrase(string $word, string $locale): string
    {
        if (in_array($word, I18n::words('poll_speech.words.distinctive', $locale), true)) {
            return $word;
        }
        return trim((I18n::words('poll_speech.words.score', $locale)[0] ?? '') . ' ' . $word);
    }
}
