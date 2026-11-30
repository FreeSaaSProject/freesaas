<?php
declare(strict_types=1);

/**
 * Dictionary key hits (base_records_instances) of ONE record in the coordinates of the cleaned transcript
 * that audio.transcripts.batch delivers, i.e. what the UI highlighter shows.
 *
 * Source coordinates: instance STRING_NUM = 1-based explode('[') index of the raw line, STRING_POSITION /
 * LENGTH = characters inside the raw line text (after `]`). The delivered text differs from the source in two
 * ways: trash lines are dropped (lines are renumbered) and approved ASR corrections replace fragments
 * (offsets shift). Both are mapped here, so a mark always satisfies
 *   mb_substr(<delivered line text after `]`>, from, to - from) === text.
 */
final class TranscriptMarks
{
    /**
     * @param string $raw raw base_records.TRANSCRIPTION
     * @param list<array<string,mixed>> $instances RecordsRepository::instancesForRecords rows of this record
     * @param list<int> $keptOrig TranscriptGarbage::filterTranscription kept_orig_lines (source line numbers)
     * @param array<int,bool>|null $dictSet only these dictionaries (null = all); corrections of other
     *        dictionaries still shift the offsets because the delivered text contains them
     * @return array<int,list<array<string,mixed>>> delivered line number (1-based) => marks sorted by position
     */
    public static function forRecord(string $raw, array $instances, array $keptOrig, ?array $dictSet = null): array
    {
        if ($instances === [] || $keptOrig === [] || strpos($raw, '[') === false) {
            return [];
        }
        $cleanOf = [];
        foreach ($keptOrig as $i => $orig) {
            $cleanOf[(int)$orig] = (int)$i + 1;
        }
        /** @var array<int,list<array<string,mixed>>> $byOrig */
        $byOrig = [];
        foreach ($instances as $inst) {
            $n = (int)($inst['string_num'] ?? 0);
            if ($n > 0 && isset($cleanOf[$n])) {
                $byOrig[$n][] = $inst;
            }
        }
        if ($byOrig === []) {
            return [];
        }

        $parts = explode('[', $raw);
        array_shift($parts);

        $out = [];
        foreach ($byOrig as $n => $list) {
            $chunk = (string)($parts[$n - 1] ?? '');
            if (strpos($chunk, ']') === false) {
                continue;
            }
            $text = rtrim((string)(explode(']', $chunk, 2)[1] ?? ''), "\r\n");
            $lenText = mb_strlen($text, 'UTF-8');
            if ($lenText === 0) {
                continue;
            }

            $hits = [];
            foreach ($list as $inst) {
                $repl = trim((string)($inst['replace_name'] ?? ''));
                if ($repl !== '') {
                    $hits[] = [
                        'pos' => (int)($inst['string_position'] ?? 0),
                        'len' => (int)($inst['length'] ?? 0),
                        'replace' => $repl,
                    ];
                }
            }
            $edits = TranscriptCorrector::lineEdits($text, $hits);
            $delivered = TranscriptCorrector::applyEdits($text, $edits);

            $marks = [];
            foreach ($list as $inst) {
                $dict = (int)($inst['id_dictonary'] ?? 0);
                if ($dictSet !== null && !isset($dictSet[$dict])) {
                    continue;
                }
                $pos = max(0, (int)($inst['string_position'] ?? 0));
                $len = (int)($inst['length'] ?? 0);
                $name = (string)($inst['key_name'] ?? '');
                if ($len < 1) {
                    $len = mb_strlen($name, 'UTF-8');
                }
                if ($len < 1 || $pos >= $lenText) {
                    continue;
                }
                $orig = '';
                $rawStart = $pos;
                $rawEnd = min($lenText, $pos + $len);
                if (trim((string)($inst['replace_name'] ?? '')) !== '') {
                    foreach ($edits as $e) {
                        if ($e['start'] < $rawEnd && $e['end'] > $pos) {
                            $rawStart = $e['start'];
                            $rawEnd = $e['end'];
                            $orig = (string)$e['orig'];
                            break;
                        }
                    }
                }
                if ($orig === '') {
                    if (mb_substr($text, $pos, 1, 'UTF-8') === ' ') {
                        $rawStart = $pos + 1;
                    }
                    $rawEnd = min($lenText, $rawStart + $len);
                }
                if ($rawStart >= $rawEnd) {
                    continue;
                }
                $from = self::mapStart($edits, $rawStart);
                $to = self::mapEnd($edits, $rawEnd);
                $frag = $to > $from ? mb_substr($delivered, $from, $to - $from, 'UTF-8') : '';
                if ($frag === '') {
                    continue;
                }
                $mark = [
                    'key_id' => (int)($inst['id_key'] ?? 0),
                    'key' => $name,
                    'dict' => $dict,
                    'text' => $frag,
                    'from' => $from,
                    'to' => $to,
                ];
                if ($orig !== '') {
                    $mark['orig'] = $orig;
                }
                $marks[] = $mark;
            }
            if ($marks === []) {
                continue;
            }
            usort($marks, static fn (array $a, array $b): int => [$a['from'], $a['key_id']] <=> [$b['from'], $b['key_id']]);
            $out[$cleanOf[$n]] = $marks;
        }
        ksort($out);
        return $out;
    }

    /** @param list<array{start:int,end:int,text:string,orig:string}> $edits */
    private static function mapStart(array $edits, int $p): int
    {
        $delta = 0;
        foreach ($edits as $e) {
            if ($e['end'] <= $p) {
                $delta += mb_strlen($e['text'], 'UTF-8') - ($e['end'] - $e['start']);
            } elseif ($e['start'] <= $p) {
                return $e['start'] + $delta;
            } else {
                break;
            }
        }
        return $p + $delta;
    }

    /** @param list<array{start:int,end:int,text:string,orig:string}> $edits */
    private static function mapEnd(array $edits, int $q): int
    {
        $delta = 0;
        foreach ($edits as $e) {
            $d = mb_strlen($e['text'], 'UTF-8') - ($e['end'] - $e['start']);
            if ($e['end'] <= $q) {
                $delta += $d;
            } elseif ($e['start'] < $q) {
                return $e['end'] + $delta + $d;
            } else {
                break;
            }
        }
        return $q + $delta;
    }
}
