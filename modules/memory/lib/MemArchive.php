<?php
declare(strict_types=1);

/** Read-only view of an export: ZIP, folder or one JSON file. Nothing is unpacked by the names inside it. */
final class MemArchive
{
    private const MAX_UNPACKED = 32212254720; // 30 GB
    private const MAX_FILES = 200000;
    private const MAX_JSON = 67108864;

    private string $path;
    private ?ZipArchive $zip = null;
    /** @var array<string,int> name => unpacked size */
    private array $files = [];
    private int $rejected = 0;

    public function __construct(string $path)
    {
        $this->path = $path;
        if (is_dir($path)) {
            foreach (glob(rtrim($path, '/') . '/*') ?: [] as $f) {
                if (is_file($f)) {
                    $this->files[basename($f)] = (int)filesize($f);
                }
            }

            return;
        }
        if (!is_file($path)) {
            throw new InvalidArgumentException(t('memory.import.err.zip'));
        }
        if (preg_match('/\.json$/i', $path)) {
            $this->files['conversations.json'] = (int)filesize($path);

            return;
        }
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new InvalidArgumentException(t('memory.import.err.zip'));
        }
        $this->zip = $zip;
        if ($zip->numFiles > self::MAX_FILES) {
            throw new InvalidArgumentException(t('memory.import.err.too_big'));
        }
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $s = $zip->statIndex($i);
            $n = (string)($s['name'] ?? '');
            if ($n === '' || substr($n, -1) === '/') {
                continue;
            }
            if (preg_match('~(^/|\\\\|\x00|^[A-Za-z]:|(^|/)\.\.(/|$))~', $n)) {
                $this->rejected++;
                continue;
            }
            $this->files[$n] = (int)$s['size'];
            $total += (int)$s['size'];
        }
        if ($total > self::MAX_UNPACKED) {
            throw new InvalidArgumentException(t('memory.import.err.too_big'));
        }
    }

    /** Entries refused for their path. */
    public function rejected(): int
    {
        return $this->rejected;
    }

    public function size(string $name): int
    {
        return $this->files[$name] ?? 0;
    }

    /** @return list<string> names of conversation files in numeric order */
    public function conversations(): array
    {
        $out = $this->match('~(^|/)conversations[^/]*\.json$~i');
        natsort($out);

        return array_values($out);
    }

    /** Sites and pages made in ChatGPT. @return list<string> */
    public function works(): array
    {
        return $this->match('~(^|/)(sites|pages)/~');
    }

    /** @return list<string> */
    private function match(string $re): array
    {
        return array_values(array_filter(array_map('strval', array_keys($this->files)), static fn(string $n): bool => preg_match($re, $n) === 1));
    }

    /** @return array<string,string> attachment id => entry name */
    public function attachments(): array
    {
        $out = [];
        foreach ($this->match('~\.dat$~') as $n) {
            $out[basename($n, '.dat')] = $n;
        }

        return $out;
    }

    /** Small service file by its base name, [] when absent. @return array<mixed> */
    public function json(string $base): array
    {
        foreach ($this->files as $n => $size) {
            if (basename((string)$n) === $base && $size <= self::MAX_JSON) {
                $h = $this->stream((string)$n);
                $d = json_decode((string)stream_get_contents($h), true);
                fclose($h);

                return is_array($d) ? $d : [];
            }
        }

        return [];
    }

    /** Copies an entry to a temporary file, the caller removes it. */
    public function extract(string $name): string
    {
        $in = $this->stream($name);
        $tmp = (string)tempnam(sys_get_temp_dir(), 'mem');
        $out = fopen($tmp, 'wb');
        $n = $out !== false ? stream_copy_to_stream($in, $out) : false;
        fclose($in);
        if ($out !== false) {
            fclose($out);
        }
        if ($n !== $this->files[$name]) {
            @unlink($tmp);
            throw new InvalidArgumentException(t('memory.import.err.zip'));
        }

        return $tmp;
    }

    /** @return resource */
    private function stream(string $name)
    {
        $h = false;
        if (isset($this->files[$name])) {
            $h = $this->zip !== null
                ? $this->zip->getStream($name)
                : fopen(is_dir($this->path) ? rtrim($this->path, '/') . '/' . $name : $this->path, 'rb');
        }
        if ($h === false) {
            throw new InvalidArgumentException(t('memory.import.err.zip'));
        }

        return $h;
    }

    /** Identity of the content, for a repeated import of the same export. */
    public function hash(): string
    {
        return is_dir($this->path)
            ? hash('sha256', implode('|', array_map(fn(string $n): string => (string)hash_file('sha256', rtrim($this->path, '/') . '/' . $n), $this->conversations())))
            : (string)hash_file('sha256', $this->path);
    }

    /** Yields the JSON text of every object in a top-level array without loading the file. @return Generator<string> */
    public function elements(string $name): Generator
    {
        $h = $this->stream($name);
        $depth = 0;
        $inStr = false;
        $esc = false;
        $buf = '';
        try {
            while (!feof($h)) {
                $data = (string)fread($h, 1 << 18);
                $len = strlen($data);
                $i = 0;
                $start = $depth > 0 ? 0 : -1;
                while ($i < $len) {
                    if ($esc) {
                        $esc = false;
                        $i++;
                        continue;
                    }
                    if ($inStr) {
                        $i += strcspn($data, "\"\\", $i);
                        if ($i >= $len) {
                            break;
                        }
                        if ($data[$i] === '\\') {
                            $esc = true;
                        } else {
                            $inStr = false;
                        }
                        $i++;
                        continue;
                    }
                    $i += strcspn($data, '"{}', $i);
                    if ($i >= $len) {
                        break;
                    }
                    $ch = $data[$i];
                    if ($ch === '"') {
                        $inStr = true;
                    } elseif ($ch === '{') {
                        if ($depth++ === 0) {
                            $start = $i;
                        }
                    } elseif (--$depth === 0) {
                        yield $buf . substr($data, $start, $i - $start + 1);
                        $buf = '';
                        $start = -1;
                    }
                    $i++;
                }
                if ($depth > 0 && $start >= 0) {
                    $buf .= substr($data, $start);
                    if (strlen($buf) > self::MAX_JSON) {
                        throw new InvalidArgumentException(t('memory.import.err.too_big'));
                    }
                }
            }
        } finally {
            fclose($h);
        }
        if ($depth !== 0) {
            throw new InvalidArgumentException(t('memory.import.err.zip'));
        }
    }
}
