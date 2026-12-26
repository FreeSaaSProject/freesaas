<?php
declare(strict_types=1);

/** Tokenizing, lemmas, transliteration and splitting. */
final class MemText
{
    private const STOP = [
        'и', 'в', 'во', 'не', 'на', 'я', 'с', 'со', 'как', 'а', 'то', 'все', 'она', 'так', 'его', 'но', 'да', 'ты',
        'к', 'у', 'же', 'вы', 'за', 'бы', 'по', 'ее', 'мне', 'вот', 'от', 'меня', 'о', 'из', 'ему', 'ли', 'если',
        'или', 'ни', 'быть', 'был', 'него', 'до', 'вас', 'он', 'мы', 'они', 'это', 'что', 'для', 'при', 'об', 'мой',
        'the', 'a', 'an', 'and', 'or', 'of', 'to', 'in', 'on', 'is', 'it', 'for', 'with', 'as', 'at', 'by', 'be',
        'was', 'are', 'were', 'i', 'you', 'my', 'me', 'your', 'that', 'this', 'do', 'did', 'have', 'has', 'had', 'can',
    ];

    private const RU_LAT = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ж' => 'zh', 'з' => 'z', 'и' => 'i',
        'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's',
        'т' => 't', 'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'c', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch', 'ъ' => '',
        'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
    ];

    private const LAT_RU = [
        'sch' => 'щ', 'sh' => 'ш', 'ch' => 'ч', 'zh' => 'ж', 'yu' => 'ю', 'ya' => 'я', 'ts' => 'ц', 'ck' => 'к',
        'ph' => 'ф', 'oo' => 'у', 'ee' => 'и', 'x' => 'кс', 'a' => 'а', 'b' => 'б', 'c' => 'к', 'd' => 'д', 'e' => 'е',
        'f' => 'ф', 'g' => 'г', 'h' => 'х', 'i' => 'и', 'j' => 'дж', 'k' => 'к', 'l' => 'л', 'm' => 'м', 'n' => 'н',
        'o' => 'о', 'p' => 'п', 'q' => 'к', 'r' => 'р', 's' => 'с', 't' => 'т', 'u' => 'у', 'v' => 'в', 'w' => 'в',
        'y' => 'и', 'z' => 'з',
    ];

    /** @return list<string> normalized raw words */
    public static function words(string $text): array
    {
        $text = str_replace('ё', 'е', mb_strtolower($text, 'UTF-8'));
        if (!preg_match_all('/[\p{L}\p{N}]+/u', $text, $m)) {
            return [];
        }
        static $stop = null;
        $stop = $stop ?? array_flip(self::STOP);
        $out = [];
        foreach ($m[0] as $w) {
            if (isset($stop[$w]) || (mb_strlen($w, 'UTF-8') < 2 && !ctype_digit($w))) {
                continue;
            }
            $out[] = $w;
        }

        return $out;
    }

    /** @return array<string,int> term => frequency; an ambiguous form is indexed under each of its lemmas */
    public static function terms(string $text): array
    {
        $out = [];
        foreach (self::words($text) as $w) {
            foreach (self::lemmas($w) as $l) {
                $out[$l] = ($out[$l] ?? 0) + 1;
            }
        }

        return $out;
    }

    /**
     * Query terms with weights: lemmas share the weight of their word, plus a weaker transliterated
     * twin (Sony / сони).
     *
     * @return array<string,float>
     */
    public static function queryTerms(string $query): array
    {
        $out = [];
        $add = static function (string $w, float $weight) use (&$out): void {
            $lemmas = self::lemmas($w);
            foreach ($lemmas as $l) {
                $out[$l] = max($out[$l] ?? 0.0, $weight / count($lemmas));
            }
        };
        foreach (self::words($query) as $w) {
            $add($w, 1.0);
            $alt = preg_match('/^[a-z]+$/', $w)
                ? strtr($w, self::LAT_RU)
                : (preg_match('/^[а-я]+$/u', $w) ? strtr($w, self::RU_LAT) : '');
            if ($alt !== '' && mb_strlen($alt, 'UTF-8') > 2) {
                $add($alt, 0.6);
                if (substr($alt, -1) === 'i') {
                    $add(substr($alt, 0, -1) . 'y', 0.6); // brands: сони -> sony
                }
            }
        }

        return $out;
    }

    /**
     * Dictionary forms from the bundled phpMorphy (the project's only lemmatizer). StemLemmatizer is not
     * used on purpose: it stores words in a cache shared by all users and applies audio-specific fixes.
     *
     * @return list<string>
     */
    public static function lemmas(string $w): array
    {
        static $cache = [];
        if (isset($cache[$w])) {
            return $cache[$w];
        }
        if (count($cache) > 50000) {
            $cache = [];
        }
        $lang = preg_match('/^[а-я]+$/u', $w) ? 'ru_RU' : (preg_match('/^[a-z]+$/', $w) ? 'en_EN' : '');
        $base = $lang !== '' ? @self::morphy($lang)->getBaseForm(mb_strtoupper($w, 'UTF-8')) : false;
        $out = [];
        foreach (is_array($base) ? $base : [$w] as $l) {
            $l = mb_substr(str_replace('ё', 'е', mb_strtolower((string)$l, 'UTF-8')), 0, 40, 'UTF-8');
            $out[$l] = $l;
        }

        return $cache[$w] = array_values($out);
    }

    private static function morphy(string $lang): phpMorphy
    {
        static $inst = [];
        if (!isset($inst[$lang])) {
            $dir = dirname(__DIR__, 2) . '/audio_pipeline/vendor/phpmorphy';
            require_once $dir . '/src/common.php';
            $inst[$lang] = @new phpMorphy($dir . '/dicts', $lang, ['storage' => PHPMORPHY_STORAGE_FILE]);
        }

        return $inst[$lang];
    }

    /** Rough token estimate; Cyrillic text costs more tokens per character. */
    public static function tokens(string $text): int
    {
        $bytes = strlen($text);
        $chars = mb_strlen($text, 'UTF-8');

        return (int)ceil(($bytes - $chars) / 2.6 + (2 * $chars - $bytes) / 4) + 1;
    }

    /** @return list<string> pieces up to $max characters, cut at paragraph / sentence / word borders */
    public static function split(string $text, int $max = 1500): array
    {
        $text = trim((string)preg_replace("/\r\n?/", "\n", $text));
        $out = [];
        while (mb_strlen($text, 'UTF-8') > $max) {
            $head = mb_substr($text, 0, $max, 'UTF-8');
            $cut = false;
            foreach (["\n\n", "\n", '. ', ' '] as $sep) {
                $p = mb_strrpos($head, $sep, 0, 'UTF-8');
                if ($p !== false && $p > $max / 2) {
                    $cut = $p + mb_strlen($sep, 'UTF-8');
                    break;
                }
            }
            $cut = $cut === false ? $max : $cut;
            $piece = trim(mb_substr($text, 0, $cut, 'UTF-8'));
            if ($piece !== '') {
                $out[] = $piece;
            }
            $text = ltrim(mb_substr($text, $cut, null, 'UTF-8'));
        }
        if ($text !== '') {
            $out[] = $text;
        }

        return $out;
    }
}
