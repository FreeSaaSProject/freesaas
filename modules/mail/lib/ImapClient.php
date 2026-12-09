<?php
declare(strict_types=1);

/**
 * Minimal IMAP client over PHP stream sockets (no ext-imap, no Composer).
 * LOGIN → SELECT → UID SEARCH / UID FETCH → LOGOUT.
 */
final class ImapClient
{
    public const DEFAULT_TIMEOUT = 30;

    /** @var resource|null */
    private $sock = null;
    private int $tag = 0;
    private int $timeout;

    private function __construct(int $timeout)
    {
        $this->timeout = max(5, min(120, $timeout));
    }

    /**
     * Fetch messages with UID greater than $afterUid (exclusive).
     *
     * @param array{
     *   host:string,port?:int,encryption?:string,user:string,pass:string,folder?:string,timeout?:int
     * } $opts
     * @return array{ok:bool,error:string,messages:list<array<string,mixed>>,max_uid:int}
     */
    public static function fetchNew(array $opts, int $afterUid): array
    {
        $client = new self((int)($opts['timeout'] ?? self::DEFAULT_TIMEOUT));
        $out = ['ok' => false, 'error' => '', 'messages' => [], 'max_uid' => max(0, $afterUid)];
        try {
            $client->connect(
                (string)($opts['host'] ?? ''),
                (int)($opts['port'] ?? 993),
                strtolower((string)($opts['encryption'] ?? 'ssl'))
            );
            $client->login((string)($opts['user'] ?? ''), (string)($opts['pass'] ?? ''));
            $folder = trim((string)($opts['folder'] ?? 'INBOX'));
            if ($folder === '') {
                $folder = 'INBOX';
            }
            $client->select($folder);
            $uids = $client->uidSearchAfter($afterUid);
            $maxUid = $afterUid;
            foreach ($uids as $uid) {
                if ($uid > $maxUid) {
                    $maxUid = $uid;
                }
                $msg = $client->uidFetch($uid);
                if ($msg !== null) {
                    $out['messages'][] = $msg;
                }
            }
            $out['max_uid'] = $maxUid;
            $out['ok'] = true;
            $client->logout();
        } catch (Throwable $e) {
            $out['error'] = $e->getMessage();
        } finally {
            $client->close();
        }
        return $out;
    }

    private function connect(string $host, int $port, string $encryption): void
    {
        $host = trim($host);
        if ($host === '') {
            throw new InvalidArgumentException('IMAP host is empty');
        }
        $port = max(1, min(65535, $port));
        $remote = $host . ':' . $port;
        if ($encryption === 'ssl') {
            $remote = 'ssl://' . $remote;
        }
        $ctx = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
            ],
        ]);
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client(
            $remote,
            $errno,
            $errstr,
            $this->timeout,
            STREAM_CLIENT_CONNECT,
            $ctx
        );
        if ($sock === false) {
            throw new RuntimeException('IMAP connect failed: ' . ($errstr !== '' ? $errstr : (string)$errno));
        }
        stream_set_timeout($sock, $this->timeout);
        $this->sock = $sock;
        $greeting = $this->readLine();
        if ($greeting === '') {
            throw new RuntimeException('IMAP empty greeting');
        }
        if ($encryption === 'tls') {
            $this->command('STARTTLS');
            $ok = stream_socket_enable_crypto($this->sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if ($ok !== true) {
                throw new RuntimeException('IMAP STARTTLS failed');
            }
        }
    }

    private function login(string $user, string $pass): void
    {
        if ($user === '' || $pass === '') {
            throw new InvalidArgumentException('IMAP user/password required');
        }
        $this->command('LOGIN ' . self::quote($user) . ' ' . self::quote($pass));
    }

    private function select(string $folder): void
    {
        $this->command('SELECT ' . self::quote($folder));
    }

    /** @return list<int> */
    private function uidSearchAfter(int $afterUid): array
    {
        $criterion = $afterUid > 0 ? ('UID ' . ($afterUid + 1) . ':*') : 'ALL';
        $lines = $this->command('UID SEARCH ' . $criterion);
        $uids = [];
        foreach ($lines as $line) {
            if (stripos($line, '* SEARCH') !== 0) {
                continue;
            }
            $parts = preg_split('/\s+/', trim(substr($line, strlen('* SEARCH')))) ?: [];
            foreach ($parts as $p) {
                if ($p !== '' && ctype_digit($p)) {
                    $uid = (int)$p;
                    if ($uid > $afterUid) {
                        $uids[] = $uid;
                    }
                }
            }
        }
        sort($uids, SORT_NUMERIC);
        if (count($uids) > 50) {
            $uids = array_slice($uids, -50);
        }
        return $uids;
    }

    /** @return array<string,mixed>|null */
    private function uidFetch(int $uid): ?array
    {
        // Full header + text; HEADER.FIELDS alone is easy to mis-parse across servers.
        $raw = implode("\n", $this->command(
            'UID FETCH ' . $uid . ' (UID FLAGS BODY.PEEK[HEADER] BODY.PEEK[TEXT])'
        ));
        if ($raw === '') {
            return null;
        }
        $headers = self::extractBodySection($raw, 'HEADER');
        $body = self::extractBodySection($raw, 'TEXT');
        $parsed = self::parseHeaders($headers);
        $bodies = self::extractBodies($body, $parsed['content_type'], $parsed['content_transfer_encoding']);
        $attachments = self::extractAttachments($body, $parsed['content_type'], $parsed['content_transfer_encoding']);
        $seen = (bool)preg_match('/\\\\Seen/i', $raw);
        return [
            'imap_uid' => $uid,
            'message_id' => $parsed['message_id'],
            'from_addr' => $parsed['from_addr'],
            'from_name' => $parsed['from_name'],
            'to_addrs' => $parsed['to'],
            'cc_addrs' => $parsed['cc'],
            'subject' => $parsed['subject'],
            'body_text' => $bodies['text'],
            'body_html' => $bodies['html'],
            'received_at' => $parsed['date_ts'] > 0 ? $parsed['date_ts'] : time(),
            'seen' => $seen,
            'attachments' => $attachments,
            'meta' => [
                'attachments' => array_map(static function (array $a): array {
                    return [
                        'filename' => (string)($a['filename'] ?? ''),
                        'content_type' => (string)($a['content_type'] ?? ''),
                        'size' => strlen((string)($a['content'] ?? '')),
                    ];
                }, $attachments),
                'content_type' => $parsed['content_type'],
                'content_transfer_encoding' => $parsed['content_transfer_encoding'],
                'multipart' => $bodies['multipart'],
                'in_reply_to' => (string)($parsed['in_reply_to'] ?? ''),
                'references' => (string)($parsed['references'] ?? ''),
            ],
        ];
    }

    /**
     * Collect non-text MIME parts as attachments (filename + decoded content).
     *
     * @return list<array{filename:string,content_type:string,content:string}>
     */
    public static function extractAttachments(string $body, string $contentType, string $cte = ''): array
    {
        $body = str_replace("\r\n", "\n", $body);
        $ctype = strtolower(trim($contentType));
        if ($ctype === '' && preg_match('/^--([^\s]+)/', ltrim($body), $m)) {
            $ctype = 'multipart/mixed; boundary="' . $m[1] . '"';
            $contentType = $ctype;
        }
        if (!str_starts_with($ctype, 'multipart/')
            || !preg_match('/boundary\s*=\s*"?([^";\s]+)"?/i', $contentType !== '' ? $contentType : $ctype, $bm)
        ) {
            return [];
        }
        $out = [];
        foreach (self::splitMultipart($body, $bm[1]) as $part) {
            $ph = self::parseHeaders($part['headers']);
            $pct = strtolower($ph['content_type']);
            if (str_starts_with($pct, 'multipart/')) {
                foreach (self::extractAttachments($part['body'], $ph['content_type'], $ph['content_transfer_encoding']) as $nested) {
                    $out[] = $nested;
                }
                continue;
            }
            if (str_starts_with($pct, 'text/plain') || str_starts_with($pct, 'text/html')) {
                // Keep inline text in body; only treat as attachment when Content-Disposition=attachment.
                $disp = strtolower((string)($ph['content_disposition'] ?? ''));
                if (!str_starts_with($disp, 'attachment')) {
                    continue;
                }
            }
            $filename = self::filenameFromPartHeaders($ph);
            if ($filename === '' && (str_starts_with($pct, 'text/plain') || str_starts_with($pct, 'text/html'))) {
                continue;
            }
            if ($filename === '') {
                $ext = 'bin';
                if (str_contains($pct, 'csv')) {
                    $ext = 'csv';
                } elseif (str_contains($pct, 'text') || str_contains($pct, 'plain')) {
                    $ext = 'txt';
                }
                $filename = 'attachment.' . $ext;
            }
            $decoded = self::decodeBody($part['body'], strtolower($ph['content_transfer_encoding']), $ph['content_type']);
            if ($decoded === '') {
                continue;
            }
            // Cap single attachment at 5 MB (same as statement import).
            if (strlen($decoded) > 5 * 1024 * 1024) {
                continue;
            }
            $out[] = [
                'filename' => $filename,
                'content_type' => $ph['content_type'] !== '' ? $ph['content_type'] : 'application/octet-stream',
                'content' => $decoded,
            ];
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $ph
     */
    private static function filenameFromPartHeaders(array $ph): string
    {
        $disp = (string)($ph['content_disposition'] ?? '');
        if (preg_match('/filename\*=(?:UTF-8\'\')?([^;]+)/i', $disp, $m)) {
            $raw = trim($m[1], " \t\"'");
            $decoded = rawurldecode($raw);
            return mb_substr(basename($decoded), 0, 191);
        }
        if (preg_match('/filename\s*=\s*"((?:\\\\.|[^"\\\\])*)"/i', $disp, $m)) {
            return mb_substr(basename(stripcslashes($m[1])), 0, 191);
        }
        if (preg_match('/filename\s*=\s*([^;]+)/i', $disp, $m)) {
            return mb_substr(basename(trim($m[1], " \t\"'")), 0, 191);
        }
        $ctype = (string)($ph['content_type'] ?? '');
        if (preg_match('/name\s*=\s*"((?:\\\\.|[^"\\\\])*)"/i', $ctype, $m)) {
            return mb_substr(basename(stripcslashes($m[1])), 0, 191);
        }
        return '';
    }

    /**
     * Decode a stored BODY_TEXT that may still be a raw multipart MIME blob
     * (legacy IMAP poll before multipart walking). Returns improved text/html when possible.
     *
     * @return array{text:string,html:string,changed:bool}
     */
    public static function repairStoredBodies(string $text, string $html = '', string $contentType = ''): array
    {
        $text = str_replace("\r\n", "\n", $text);
        $html = str_replace("\r\n", "\n", $html);
        $looksMime = $text !== '' && (
            str_starts_with(ltrim($text), '--')
            || stripos($text, 'Content-Transfer-Encoding:') !== false
            || stripos($text, 'Content-Type:') !== false
        );
        if (!$looksMime) {
            return ['text' => trim($text), 'html' => trim($html), 'changed' => false];
        }
        $ctype = $contentType;
        if ($ctype === '' && preg_match('/^--([^\s]+)/', ltrim($text), $m)) {
            $ctype = 'multipart/mixed; boundary="' . $m[1] . '"';
        }
        $bodies = self::extractBodies($text, $ctype, '');
        $newText = $bodies['text'] !== '' ? $bodies['text'] : trim($text);
        $newHtml = $bodies['html'] !== '' ? $bodies['html'] : trim($html);
        $changed = $newText !== trim($text) || $newHtml !== trim($html);
        return ['text' => $newText, 'html' => $newHtml, 'changed' => $changed];
    }

    /**
     * Walk a MIME body (single part or multipart) into plain + HTML.
     *
     * @return array{text:string,html:string,multipart:bool}
     */
    public static function extractBodies(string $body, string $contentType, string $cte = ''): array
    {
        $body = str_replace("\r\n", "\n", $body);
        $ctype = strtolower(trim($contentType));
        if ($ctype === '' && preg_match('/^--([^\s]+)/', ltrim($body), $m)) {
            $ctype = 'multipart/mixed; boundary="' . $m[1] . '"';
        }
        if (str_starts_with($ctype, 'multipart/') && preg_match('/boundary\s*=\s*"?([^";\s]+)"?/i', $contentType !== '' ? $contentType : $ctype, $bm)) {
            $parts = self::splitMultipart($body, $bm[1]);
            $text = '';
            $html = '';
            foreach ($parts as $part) {
                $ph = self::parseHeaders($part['headers']);
                $pct = strtolower($ph['content_type']);
                $decoded = self::decodeBody($part['body'], strtolower($ph['content_transfer_encoding']), $ph['content_type']);
                if (str_starts_with($pct, 'multipart/')) {
                    $nested = self::extractBodies($part['body'], $ph['content_type'], $ph['content_transfer_encoding']);
                    if ($text === '' && $nested['text'] !== '') {
                        $text = $nested['text'];
                    }
                    if ($html === '' && $nested['html'] !== '') {
                        $html = $nested['html'];
                    }
                    continue;
                }
                if (str_starts_with($pct, 'text/plain') && $text === '') {
                    $text = $decoded;
                } elseif (str_starts_with($pct, 'text/html') && $html === '') {
                    $html = $decoded;
                } elseif ($pct === '' && $text === '' && $decoded !== '' && !str_starts_with(ltrim($decoded), '<')) {
                    $text = $decoded;
                }
            }
            if ($text === '' && $html !== '') {
                $text = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
            return ['text' => trim($text), 'html' => trim($html), 'multipart' => true];
        }
        $decoded = self::decodeBody($body, strtolower($cte), $contentType !== '' ? $contentType : $ctype);
        $isHtml = str_starts_with($ctype, 'text/html') || (str_starts_with(ltrim($decoded), '<') && stripos($decoded, '<html') !== false);
        if ($isHtml) {
            $plain = trim(html_entity_decode(strip_tags($decoded), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return ['text' => $plain, 'html' => trim($decoded), 'multipart' => false];
        }
        return ['text' => trim($decoded), 'html' => '', 'multipart' => false];
    }

    /**
     * @return list<array{headers:string,body:string}>
     */
    private static function splitMultipart(string $body, string $boundary): array
    {
        $boundary = trim($boundary, " \t\"'");
        if ($boundary === '') {
            return [];
        }
        $body = str_replace("\r\n", "\n", $body);
        $chunks = explode('--' . $boundary, $body);
        $out = [];
        foreach ($chunks as $chunk) {
            $chunk = ltrim($chunk, "\n");
            if ($chunk === '' || str_starts_with($chunk, '--')) {
                continue;
            }
            $sep = strpos($chunk, "\n\n");
            if ($sep === false) {
                continue;
            }
            $out[] = [
                'headers' => substr($chunk, 0, $sep),
                'body' => ltrim(substr($chunk, $sep + 2), "\n"),
            ];
        }
        return $out;
    }

    private function logout(): void
    {
        try {
            $this->command('LOGOUT');
        } catch (Throwable $e) {
            // ignore
        }
    }

    private function close(): void
    {
        if (is_resource($this->sock)) {
            fclose($this->sock);
        }
        $this->sock = null;
    }

    /** @return list<string> */
    private function command(string $cmd): array
    {
        if (!is_resource($this->sock)) {
            throw new RuntimeException('IMAP socket closed');
        }
        $this->tag++;
        $tag = 'A' . $this->tag;
        fwrite($this->sock, $tag . ' ' . $cmd . "\r\n");
        $lines = [];
        while (true) {
            $line = $this->readLine();
            if ($line === '' && feof($this->sock)) {
                throw new RuntimeException('IMAP connection closed during ' . $cmd);
            }
            if (preg_match('/\{(\d+)\}\s*$/', $line, $m)) {
                $literal = $this->readBytes((int)$m[1]);
                $lines[] = $line . "\n" . $literal;
                continue;
            }
            $lines[] = $line;
            if (str_starts_with($line, $tag . ' ')) {
                if (stripos($line, $tag . ' OK') !== 0) {
                    throw new RuntimeException('IMAP ' . $cmd . ' failed: ' . $line);
                }
                break;
            }
        }
        return $lines;
    }

    private function readLine(): string
    {
        if (!is_resource($this->sock)) {
            return '';
        }
        $line = fgets($this->sock, 65536);
        if ($line === false) {
            return '';
        }
        return rtrim($line, "\r\n");
    }

    private function readBytes(int $n): string
    {
        if (!is_resource($this->sock) || $n < 1) {
            return '';
        }
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = fread($this->sock, $n - strlen($buf));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    private static function quote(string $s): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
    }

    /** Pull BODY[HEADER] / BODY[TEXT] literal (or quoted) from a FETCH response blob. */
    private static function extractBodySection(string $raw, string $section): string
    {
        $section = strtoupper($section);
        if (preg_match('/BODY\[' . $section . '\]\s*\{(\d+)\}\n/i', $raw, $m, PREG_OFFSET_CAPTURE)) {
            $len = (int)$m[1][0];
            $start = $m[0][1] + strlen($m[0][0]);
            return substr($raw, $start, $len);
        }
        if (preg_match('/BODY\[' . $section . '\]\s*"((?:\\\\.|[^"\\\\])*)"/i', $raw, $m)) {
            return stripcslashes($m[1]);
        }
        // Some servers answer BODY[HEADER.FIELDS (...)] when asked for HEADER — accept any HEADER* section.
        if ($section === 'HEADER'
            && preg_match('/BODY\[HEADER[^\]]*\]\s*\{(\d+)\}\n/i', $raw, $m, PREG_OFFSET_CAPTURE)
        ) {
            $len = (int)$m[1][0];
            $start = $m[0][1] + strlen($m[0][0]);
            return substr($raw, $start, $len);
        }
        return '';
    }

    /**
     * @return array{
     *   from_addr:string,from_name:string,to:string,cc:string,subject:string,message_id:string,
     *   date_ts:int,content_type:string,content_transfer_encoding:string
     * }
     */
    private static function parseHeaders(string $headers): array
    {
        $headers = str_replace("\r\n", "\n", $headers);
        $headers = (string)preg_replace("/\n[ \t]+/", ' ', $headers);
        $map = [];
        foreach (explode("\n", $headers) as $line) {
            if (!str_contains($line, ':')) {
                continue;
            }
            [$k, $v] = explode(':', $line, 2);
            $key = strtolower(trim($k));
            // First wins for Content-* duplicates; last for From/Subject is fine either way.
            if (!isset($map[$key])) {
                $map[$key] = trim($v);
            }
        }
        $from = self::parseAddress($map['from'] ?? '');
        return [
            'from_addr' => $from['email'],
            'from_name' => $from['name'],
            'to' => mb_substr($map['to'] ?? '', 0, 500),
            'cc' => mb_substr($map['cc'] ?? '', 0, 500),
            'subject' => self::decodeMimeHeader($map['subject'] ?? ''),
            'message_id' => trim($map['message-id'] ?? '', " \t<>"),
            'in_reply_to' => trim($map['in-reply-to'] ?? '', " \t"),
            'references' => trim($map['references'] ?? '', " \t"),
            'date_ts' => strtotime($map['date'] ?? '') ?: 0,
            'content_type' => (string)($map['content-type'] ?? ''),
            'content_transfer_encoding' => (string)($map['content-transfer-encoding'] ?? ''),
            'content_disposition' => (string)($map['content-disposition'] ?? ''),
        ];
    }

    /** @return array{email:string,name:string} */
    private static function parseAddress(string $raw): array
    {
        $raw = self::decodeMimeHeader($raw);
        if (preg_match('/<?([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})>?/i', $raw, $m)) {
            $email = strtolower($m[1]);
            $name = trim(str_replace($m[0], '', $raw), " \t\"'<>");
            return ['email' => $email, 'name' => $name];
        }
        return ['email' => '', 'name' => $raw];
    }

    private static function decodeMimeHeader(string $s): string
    {
        if ($s !== '' && function_exists('iconv_mime_decode')) {
            $d = @iconv_mime_decode($s, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
            if (is_string($d) && $d !== '') {
                return $d;
            }
        }
        return $s;
    }

    private static function decodeBody(string $body, string $cte, string $ctype): string
    {
        $body = str_replace("\r\n", "\n", $body);
        if ($cte === 'base64' || ($cte === '' && preg_match('#^[\r\nA-Za-z0-9+/=]+$#', trim($body)) && strlen(trim($body)) > 40)) {
            $decoded = base64_decode(preg_replace('/\s+/', '', $body) ?? $body, true);
            if (is_string($decoded) && $decoded !== '') {
                $body = $decoded;
            }
        } elseif ($cte === 'quoted-printable' || preg_match('/=[0-9A-F]{2}/i', $body)) {
            $body = preg_replace("/=\n/", '', $body) ?? $body;
            $decoded = quoted_printable_decode($body);
            if (is_string($decoded) && $decoded !== '') {
                $body = $decoded;
            }
        }
        // charset from Content-Type
        if (preg_match('/charset\s*=\s*"?([^\s";]+)"?/i', $ctype, $m)) {
            $cs = strtoupper($m[1]);
            if ($cs !== 'UTF-8' && $cs !== 'UTF8' && function_exists('mb_convert_encoding')) {
                $conv = @mb_convert_encoding($body, 'UTF-8', $cs);
                if (is_string($conv) && $conv !== '') {
                    $body = $conv;
                }
            }
        }
        return trim($body);
    }
}
