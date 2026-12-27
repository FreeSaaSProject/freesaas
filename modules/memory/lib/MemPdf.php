<?php
declare(strict_types=1);

/**
 * Reads PDF files with Ghostscript: text by pages with the columns kept, pages as pictures for scans.
 * The file goes to the program through stdin, so its name is never a part of a command; `-dSAFER` closes the rest of the disk to it.
 */
final class MemPdf
{
    public const MAX_BYTES = 30 * 1048576;
    public const MAX_PAGES = 300;
    private const TEXT_BYTES = 1500000;
    /** Letters and digits a page needs to count as text; a scan has none or a stamp of its scanner. */
    private const TEXT_MIN = 60;
    private const GS = ['/usr/bin/gs', '/usr/local/bin/gs', '/opt/homebrew/bin/gs', '/bin/gs'];

    private static function gs(): string
    {
        if (!function_exists('proc_open')) {
            return '';
        }
        foreach (self::GS as $p) {
            if (@is_executable($p)) {
                return $p;
            }
        }

        return '';
    }

    public static function ready(): bool
    {
        return self::gs() !== '' || self::imagickReads();
    }

    /** Imagick calls Ghostscript itself and may be forbidden to touch PDF: only a real attempt with an empty page tells. */
    private static function imagickReads(): bool
    {
        static $can = null;
        if ($can !== null) {
            return $can;
        }
        $can = false;
        if (!class_exists('Imagick', false)) {
            return $can;
        }
        $path = (string)tempnam(sys_get_temp_dir(), 'fspdf');
        try {
            file_put_contents($path, "%PDF-1.4\n1 0 obj\n<</Type/Catalog/Pages 2 0 R>>\nendobj\n2 0 obj\n<</Type/Pages/Kids[3 0 R]/Count 1>>\nendobj\n"
                . "3 0 obj\n<</Type/Page/Parent 2 0 R/MediaBox[0 0 72 72]>>\nendobj\ntrailer<</Root 1 0 R/Size 4>>\n%%EOF");
            $im = new Imagick();
            $im->pingImage('pdf:' . $path);
            $can = $im->getNumberImages() === 1;
        } catch (Throwable $e) {
            $can = false;
        } finally {
            @unlink($path);
        }

        return $can;
    }

    /**
     * Text of every page, '' = the page has to be looked at as a picture.
     *
     * @return array<int,string> by page number from 1
     * @throws InvalidArgumentException the file cannot be read, the message is for the user
     */
    public static function text(string $path): array
    {
        if (!self::ready()) {
            throw new InvalidArgumentException(t('memory.files.err.pdf_off'));
        }
        if ((int)filesize($path) > self::MAX_BYTES) {
            throw new InvalidArgumentException(t('memory.files.err.big', ['mb' => (string)(int)(self::MAX_BYTES / 1048576)]));
        }
        if (self::gs() === '') {
            return self::countOnly($path);
        }
        $dir = self::tempDir();
        try {
            $err = self::run(['-sDEVICE=txtwrite', '-dLastPage=' . (self::MAX_PAGES + 1), '-sOutputFile=' . $dir . '/%d.txt'], $path, 60);
            $files = glob($dir . '/*.txt') ?: [];
            if ($files === []) {
                throw new InvalidArgumentException(t(stripos($err, 'password') !== false ? 'memory.files.err.password' : 'memory.files.err.broken'));
            }
            if (count($files) > self::MAX_PAGES) {
                throw new InvalidArgumentException(t('memory.files.err.pages', ['n' => (string)self::MAX_PAGES]));
            }
            $out = [];
            $bytes = 0;
            for ($n = 1; $n <= count($files); $n++) {
                $out[$n] = $bytes < self::TEXT_BYTES ? self::clean((string)@file_get_contents($dir . '/' . $n . '.txt', false, null, 0, 200000)) : '';
                $bytes += strlen($out[$n]);
            }

            return $out;
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }

    /** One page as a JPEG file; the caller moves it away. '' = the page could not be drawn. */
    public static function page(string $path, int $page): string
    {
        $out = (string)tempnam(sys_get_temp_dir(), 'fspdf');
        $ok = false;
        try {
            if (self::gs() !== '') {
                self::run(['-sDEVICE=jpeg', '-dJPEGQ=85', '-r150', '-dTextAlphaBits=4', '-dGraphicsAlphaBits=4', '-dFirstPage=' . $page, '-dLastPage=' . $page, '-sOutputFile=' . $out], $path, 30);
            } else {
                $im = new Imagick();
                $im->setResolution(150, 150);
                $im->readImage('pdf:' . $path . '[' . ($page - 1) . ']');
                $im->setImageBackgroundColor('white');
                $im = $im->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
                $im->setImageFormat('jpeg');
                file_put_contents($out, $im->getImageBlob());
            }
            $ok = (int)@filesize($out) > 0 && is_array(@getimagesize($out));
        } catch (Throwable $e) {
            $ok = false;
        }
        if (!$ok) {
            @unlink($out);
        }

        return $ok ? $out : '';
    }

    /** Without Ghostscript every page is a picture. @return array<int,string> */
    private static function countOnly(string $path): array
    {
        try {
            $im = new Imagick();
            $im->pingImage('pdf:' . $path);
            $n = $im->getNumberImages();
        } catch (Throwable $e) {
            throw new InvalidArgumentException(t(stripos($e->getMessage(), 'password') !== false ? 'memory.files.err.password' : 'memory.files.err.broken'));
        }
        if ($n < 1 || $n > self::MAX_PAGES) {
            throw new InvalidArgumentException($n < 1 ? t('memory.files.err.broken') : t('memory.files.err.pages', ['n' => (string)self::MAX_PAGES]));
        }

        return array_fill(1, $n, '');
    }

    /** Text without empty lines and trailing spaces, columns kept; '' when it is not readable text. */
    private static function clean(string $s): string
    {
        $s = (string)preg_replace(['/[^\P{C}\n]+/u', '/ +$/mu', '/\n{3,}/', '/ {6,}/'], ['', '', "\n\n", '     '], mb_convert_encoding($s, 'UTF-8', 'UTF-8'));
        $s = trim($s, "\n");
        // Fonts without a table of letters come out as signs of private use or a row of question marks.
        $letters = (int)preg_match_all('/[\p{L}\p{N}]/u', $s);
        $signs = (int)preg_match_all('/\S/u', $s);
        $bad = (int)preg_match_all('/[\x{FFFD}\x{E000}-\x{F8FF}]/u', $s);

        return $letters >= self::TEXT_MIN && $letters > $signs * 0.5 && $bad < $signs * 0.05 ? $s : '';
    }

    private static function tempDir(): string
    {
        $dir = rtrim(sys_get_temp_dir(), '/') . '/fspdf_' . bin2hex(random_bytes(8));
        if (!@mkdir($dir, 0700)) {
            throw new RuntimeException(t('memory.files.err.temp'));
        }

        return $dir;
    }

    /** Runs Ghostscript on the file with a time limit. @param list<string> $args @return string its messages */
    private static function run(array $args, string $path, int $seconds): string
    {
        $cmd = array_merge([self::gs(), '-q', '-dSAFER', '-dNOPAUSE', '-dBATCH', '-dNOPROMPT'], $args, ['-']);
        $log = tmpfile();
        $p = proc_open($cmd, [0 => ['file', $path, 'r'], 1 => $log, 2 => $log], $pipes);
        if (!is_resource($p)) {
            throw new RuntimeException(t('memory.files.err.pdf_off'));
        }
        $until = microtime(true) + $seconds;
        while (proc_get_status($p)['running']) {
            if (microtime(true) > $until) {
                proc_terminate($p, 9);
                proc_close($p);
                throw new InvalidArgumentException(t('memory.files.err.slow'));
            }
            usleep(20000);
        }
        proc_close($p);
        fseek($log, 0);

        return (string)fread($log, 4000);
    }
}
