<?php
declare(strict_types=1);

/** Build and parse Infoclinica.RU XML envelopes. Extra identity/clinical fields drop unless settings keep them. */
final class InfodentXml
{
    /** Identity extras dropped during dual-run. */
    public const STRIP_IDENTITY = [
        'SNILS', 'PADDR', 'PADDR2', 'PASSPORT', 'PASPSER', 'PASPNUM', 'PASPVID', 'PASPDATE',
        'TREATPLACE', 'WORKPLACE', 'WORK_PLACE', 'COMMENT',
    ];

    /** Clinical extras dropped during dual-run. */
    public const STRIP_CLINICAL = [
        'DIAGNOSIS', 'MKB', 'ICD', 'PROTOCOL',
    ];

    /** Nested markup kept as inner XML (visit protocol). */
    private const HTML_FIELDS = ['PROTOCOL'];

    /**
     * @param array<string, scalar|null> $fields
     */
    public static function envelope(string $method, array $fields = [], ?int $filial = null): string
    {
        $ts = date('YmdHis');
        $id = bin2hex(random_bytes(8));
        $msh99 = $filial !== null && $filial > 0
            ? '<MSH.99>' . self::esc((string)$filial) . '</MSH.99>'
            : '';
        $inner = '';
        foreach ($fields as $k => $v) {
            if ($v === null) {
                continue;
            }
            $inner .= '<' . $k . '>' . self::esc((string)$v) . '</' . $k . '>';
        }
        $root = 'WEB_' . $method;
        $in = $method . '_IN';
        return '<' . $root . ' xmlns="http://sdsys.ru/" xmlns:tns="http://sdsys.ru/">'
            . '<MSH><MSH.7><TS.1>' . $ts . '</TS.1></MSH.7>'
            . '<MSH.9><MSG.1>WEB</MSG.1><MSG.2>' . self::esc($method) . '</MSG.2></MSH.9>'
            . '<MSH.10>' . $id . '</MSH.10><MSH.18>UTF-8</MSH.18>'
            . $msh99
            . '</MSH><' . $in . '>' . $inner . '</' . $in . '></' . $root . '>';
    }

    /**
     * @param list<string> $changeIds
     */
    public static function acceptEnvelope(string $method, array $changeIds, ?int $filial = null): string
    {
        $ts = date('YmdHis');
        $id = bin2hex(random_bytes(8));
        $msh99 = $filial !== null && $filial > 0
            ? '<MSH.99>' . self::esc((string)$filial) . '</MSH.99>'
            : '';
        $chunks = '';
        foreach ($changeIds as $cid) {
            $cid = trim($cid);
            if ($cid === '') {
                continue;
            }
            $chunks .= '<CHANGE_INFO><CHANGEID>' . self::esc($cid) . '</CHANGEID></CHANGE_INFO>';
        }
        $root = 'WEB_' . $method;
        $in = $method . '_IN';
        return '<' . $root . ' xmlns="http://sdsys.ru/" xmlns:tns="http://sdsys.ru/">'
            . '<MSH><MSH.7><TS.1>' . $ts . '</TS.1></MSH.7>'
            . '<MSH.9><MSG.1>WEB</MSG.1><MSG.2>' . self::esc($method) . '</MSG.2></MSH.9>'
            . '<MSH.10>' . $id . '</MSH.10><MSH.18>UTF-8</MSH.18>'
            . $msh99
            . '</MSH><' . $in . '>' . $chunks . '</' . $in . '></' . $root . '>';
    }

    public static function methodFromXml(string $xml): string
    {
        if (preg_match('#<MSG\.2>\s*([A-Z0-9_]+)\s*</MSG\.2>#', $xml, $m)) {
            return $m[1];
        }
        return '';
    }

    /**
     * @return array{ok:bool,spresult:int,spcomment:string,rows:list<array<string,string>>,raw:string,error?:string}
     */
    public static function parse(string $xml): array
    {
        $xml = trim($xml);
        if ($xml === '') {
            return ['ok' => false, 'spresult' => 0, 'spcomment' => '', 'rows' => [], 'raw' => '', 'error' => 'empty xml'];
        }
        $prev = libxml_use_internal_errors(true);
        $sx = simplexml_load_string($xml);
        libxml_use_internal_errors($prev);
        if ($sx === false) {
            return ['ok' => false, 'spresult' => 0, 'spcomment' => '', 'rows' => [], 'raw' => $xml, 'error' => 'xml parse failed'];
        }
        $sp = self::firstText($sx, 'SPRESULT');
        $comment = self::firstText($sx, 'SPCOMMENT');
        $spresult = is_numeric($sp) ? (int)$sp : 1;
        $rows = [];
        foreach ($sx->xpath('//*') ?: [] as $node) {
            if (!$node instanceof SimpleXMLElement) {
                continue;
            }
            $kids = $node->children();
            if (count($kids) < 1) {
                continue;
            }
            $hasNested = false;
            $flat = [];
            foreach ($kids as $child) {
                $name = (string)$child->getName();
                if (count($child->children()) > 0) {
                    if (in_array($name, self::HTML_FIELDS, true)) {
                        $flat[$name] = self::innerXml($child);
                        continue;
                    }
                    $hasNested = true;
                    break;
                }
                $flat[$name] = trim((string)$child);
            }
            if ($hasNested || $flat === []) {
                continue;
            }
            if (isset($flat['SPRESULT']) && count($flat) <= 2) {
                continue;
            }
            $rows[] = self::stripRow($flat);
        }
        $ok = $spresult === 1 || ($sp === '' && $rows !== []);
        return [
            'ok' => $ok,
            'spresult' => $spresult,
            'spcomment' => $comment,
            'rows' => $rows,
            'raw' => $xml,
            'error' => $ok ? null : ($comment !== '' ? $comment : 'SPRESULT=' . $spresult),
        ];
    }

    /**
     * @param array<string,string> $row
     * @return array<string,string>
     */
    public static function stripRow(array $row): array
    {
        $drop = [];
        if (!InfodentConfig::keepIdentity()) {
            $drop = array_merge($drop, self::STRIP_IDENTITY);
        }
        if (!InfodentConfig::keepClinical()) {
            $drop = array_merge($drop, self::STRIP_CLINICAL);
        }
        foreach ($drop as $k) {
            unset($row[$k]);
        }
        return $row;
    }

    private static function innerXml(SimpleXMLElement $el): string
    {
        $html = '';
        foreach ($el->children() as $child) {
            $chunk = $child->asXML();
            if (is_string($chunk)) {
                $html .= $chunk;
            }
        }
        $html = trim($html);
        return $html !== '' ? $html : trim((string)$el);
    }

    public static function firstText(SimpleXMLElement $sx, string $name): string
    {
        $found = $sx->xpath('.//*[local-name()="' . $name . '"]');
        if (!is_array($found) || $found === []) {
            return '';
        }
        return trim((string)$found[0]);
    }

    public static function ymdToDate(string $ymd): string
    {
        $ymd = preg_replace('/\D+/', '', $ymd) ?? '';
        if (strlen($ymd) !== 8) {
            return '';
        }
        return substr($ymd, 0, 4) . '-' . substr($ymd, 4, 2) . '-' . substr($ymd, 6, 2);
    }

    public static function tsFromParts(string $ymd, int $hour, int $min): int
    {
        $date = self::ymdToDate($ymd);
        if ($date === '') {
            return 0;
        }
        $ts = strtotime(sprintf('%s %02d:%02d:00', $date, $hour, $min));
        return $ts !== false ? $ts : 0;
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
