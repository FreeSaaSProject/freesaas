<?php
declare(strict_types=1);

/**
 * Minimal MaxMind DB reader for country ISO codes. No network I/O.
 */
final class WebAnalyticsMmdb
{
    private string $data;
    private int $nodeCount;
    private int $recordSize;
    private int $nodeByteSize;
    private int $searchTreeSize;
    private int $ipVersion;
    /** @var array<string,mixed> */
    private array $meta;
    private int $dataStart;

    public function __construct(string $path)
    {
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            throw new RuntimeException('geoip_unreadable');
        }
        $this->data = $raw;
        $marker = "\xab\xcd\xefMaxMind.com";
        $pos = strrpos($raw, $marker);
        if ($pos === false) {
            throw new RuntimeException('geoip_not_mmdb');
        }
        $metaStart = $pos + strlen($marker);
        $decoded = $this->decode($metaStart, $metaStart);
        if (!is_array($decoded['value'])) {
            throw new RuntimeException('geoip_bad_meta');
        }
        $this->meta = $decoded['value'];
        $this->nodeCount = (int)($this->meta['node_count'] ?? 0);
        $this->recordSize = (int)($this->meta['record_size'] ?? 0);
        $this->ipVersion = (int)($this->meta['ip_version'] ?? 6);
        if ($this->nodeCount < 1 || !in_array($this->recordSize, [24, 28, 32], true)) {
            throw new RuntimeException('geoip_bad_tree');
        }
        $this->nodeByteSize = intdiv($this->recordSize * 2, 8);
        $this->searchTreeSize = $this->nodeCount * $this->nodeByteSize;
        $this->dataStart = $this->searchTreeSize + 16;
    }

    public function countryIso(string $ip): string
    {
        $packed = @inet_pton($ip);
        if (!is_string($packed)) {
            return 'ZZ';
        }
        if (strlen($packed) === 4 && $this->ipVersion === 6) {
            $packed = str_repeat("\0", 12) . $packed;
        }
        $node = 0;
        $bits = strlen($packed) * 8;
        for ($i = 0; $i < $bits; $i++) {
            if ($node >= $this->nodeCount) {
                break;
            }
            $byte = ord($packed[intdiv($i, 8)]);
            $bit = ($byte >> (7 - ($i % 8))) & 1;
            $node = $this->readNode($node, $bit);
        }
        if ($node <= $this->nodeCount) {
            return 'ZZ';
        }
        $offset = $node - $this->nodeCount + $this->searchTreeSize;
        $decoded = $this->decode($offset, $this->dataStart);
        $val = $decoded['value'];
        if (!is_array($val)) {
            return 'ZZ';
        }
        $iso = '';
        if (isset($val['country']['iso_code'])) {
            $iso = (string)$val['country']['iso_code'];
        } elseif (isset($val['registered_country']['iso_code'])) {
            $iso = (string)$val['registered_country']['iso_code'];
        } elseif (isset($val['country_code'])) {
            $iso = (string)$val['country_code'];
        }
        $iso = strtoupper($iso);
        return preg_match('/^[A-Z]{2}$/', $iso) ? $iso : 'ZZ';
    }

    private function readNode(int $node, int $bit): int
    {
        $off = $node * $this->nodeByteSize;
        $rs = $this->recordSize;
        if ($rs === 24) {
            $b = substr($this->data, $off + $bit * 3, 3);
            $n = unpack('N', "\0" . $b);
            return is_array($n) ? (int)$n[1] : 0;
        }
        if ($rs === 28) {
            $mid = ord($this->data[$off + 3]);
            if ($bit === 0) {
                $b = chr(($mid >> 4) & 0x0f) . substr($this->data, $off, 3);
            } else {
                $b = chr($mid & 0x0f) . substr($this->data, $off + 4, 3);
            }
            $n = unpack('N', $b);
            return is_array($n) ? (int)$n[1] : 0;
        }
        $b = substr($this->data, $off + $bit * 4, 4);
        $n = unpack('N', $b);
        return is_array($n) ? (int)$n[1] : 0;
    }

    /**
     * @return array{value:mixed,next:int}
     */
    private function decode(int $offset, int $base): array
    {
        $ctrl = ord($this->data[$offset]);
        $type = $ctrl >> 5;
        $offset++;
        if ($type === 0) {
            $next = ord($this->data[$offset]);
            $offset++;
            $type = $next + 7;
        }
        $size = $ctrl & 0x1f;
        if ($type !== 1 && $size >= 29) {
            $bytes = $size - 28;
            $ext = 0;
            for ($i = 0; $i < $bytes; $i++) {
                $ext = ($ext << 8) | ord($this->data[$offset + $i]);
            }
            $offset += $bytes;
            $size = match ($size) {
                29 => 29 + $ext,
                30 => 285 + $ext,
                default => 65821 + $ext,
            };
        }
        if ($type === 1) {
            return $this->decodePointer($ctrl, $offset, $base);
        }
        if ($type === 2) {
            return ['value' => substr($this->data, $offset, $size), 'next' => $offset + $size];
        }
        if ($type === 5 || $type === 6 || $type === 9 || $type === 10) {
            $n = 0;
            for ($i = 0; $i < $size; $i++) {
                $n = ($n << 8) | ord($this->data[$offset + $i]);
            }
            return ['value' => $n, 'next' => $offset + $size];
        }
        if ($type === 7) {
            $map = [];
            $cur = $offset;
            for ($i = 0; $i < $size; $i++) {
                $k = $this->decode($cur, $base);
                $cur = $k['next'];
                $v = $this->decode($cur, $base);
                $cur = $v['next'];
                $map[(string)$k['value']] = $v['value'];
            }
            return ['value' => $map, 'next' => $cur];
        }
        if ($type === 11) {
            $arr = [];
            $cur = $offset;
            for ($i = 0; $i < $size; $i++) {
                $v = $this->decode($cur, $base);
                $cur = $v['next'];
                $arr[] = $v['value'];
            }
            return ['value' => $arr, 'next' => $cur];
        }
        if ($type === 14) {
            return ['value' => $size !== 0, 'next' => $offset];
        }
        if ($type === 4 || $type === 8) {
            return ['value' => substr($this->data, $offset, $size), 'next' => $offset + $size];
        }
        if ($type === 15) {
            return ['value' => substr($this->data, $offset, $size), 'next' => $offset + $size];
        }
        return ['value' => null, 'next' => $offset + $size];
    }

    /** @return array{value:mixed,next:int} */
    private function decodePointer(int $ctrl, int $offset, int $base): array
    {
        $size = ($ctrl >> 3) & 0x3;
        $b0 = $ctrl & 0x7;
        if ($size === 0) {
            $ptr = ($b0 << 8) | ord($this->data[$offset]);
            $offset += 1;
        } elseif ($size === 1) {
            $ptr = ($b0 << 16) | (ord($this->data[$offset]) << 8) | ord($this->data[$offset + 1]);
            $ptr += 2048;
            $offset += 2;
        } elseif ($size === 2) {
            $ptr = ($b0 << 24)
                | (ord($this->data[$offset]) << 16)
                | (ord($this->data[$offset + 1]) << 8)
                | ord($this->data[$offset + 2]);
            $ptr += 526336;
            $offset += 3;
        } else {
            $n = unpack('N', substr($this->data, $offset, 4));
            $ptr = is_array($n) ? (int)$n[1] : 0;
            $offset += 4;
        }
        $decoded = $this->decode($base + $ptr, $base);
        return ['value' => $decoded['value'], 'next' => $offset];
    }
}
