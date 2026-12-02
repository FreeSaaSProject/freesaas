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
        $cte = strtolower($parsed['content_transfer_encoding']);
        $ctype = strtolower($parsed['content_type']);
        $bodyText = self::decodeBody($body, $cte, $ctype);
        $seen = (bool)preg_match('/\\\\Seen/i', $raw);
        return [
            'imap_uid' => $uid,
            'message_id' => $parsed['message_id'],
            'from_addr' => $parsed['from_addr'],
            'from_name' => $parsed['from_name'],
            'to_addrs' => $parsed['to'],
            'cc_addrs' => $parsed['cc'],
            'subject' => $parsed['subject'],
            'body_text' => $bodyText,
            'body_html' => '',
            'received_at' => $parsed['date_ts'] > 0 ? $parsed['date_ts'] : time(),
            'seen' => $seen,
            'meta' => [
                'attachments' => [],
                'content_type' => $parsed['content_type'],
                'content_transfer_encoding' => $parsed['content_transfer_encoding'],
            ],
        ];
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
            'date_ts' => strtotime($map['date'] ?? '') ?: 0,
            'content_type' => (string)($map['content-type'] ?? ''),
            'content_transfer_encoding' => (string)($map['content-transfer-encoding'] ?? ''),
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
