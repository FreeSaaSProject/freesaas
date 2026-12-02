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
        if ($greeting === '' || stripos($greeting, 'OK') === false && $greeting[0] !== '*') {
            // Still accept * OK / * PREAUTH
            if ($greeting === '' || ($greeting[0] !== '*' && stripos($greeting, 'OK') === false)) {
                throw new RuntimeException('IMAP bad greeting: ' . $greeting);
            }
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
        // Cap one poll to avoid huge first sync.
        if (count($uids) > 50) {
            $uids = array_slice($uids, -50);
        }
        return $uids;
    }

    /** @return array<string,mixed>|null */
    private function uidFetch(int $uid): ?array
    {
        $lines = $this->command('UID FETCH ' . $uid . ' (UID FLAGS BODY.PEEK[HEADER.FIELDS (FROM TO CC SUBJECT DATE MESSAGE-ID)] BODY.PEEK[TEXT])');
        $raw = implode("\n", $lines);
        if ($raw === '') {
            return null;
        }
        $headers = '';
        $body = '';
        if (preg_match('/BODY\[HEADER\.FIELDS[^\]]*\]\s*\{(\d+)\}\r?\n/i', $raw, $hm, PREG_OFFSET_CAPTURE)) {
            $len = (int)$hm[1][0];
            $start = $hm[0][1] + strlen($hm[0][0]);
            $headers = substr($raw, $start, $len);
        } elseif (preg_match('/BODY\[HEADER\.FIELDS[^\]]*\]\s*"([^"]*)"/i', $raw, $hm)) {
            $headers = stripcslashes($hm[1]);
        }
        if (preg_match('/BODY\[TEXT\]\s*\{(\d+)\}\r?\n/i', $raw, $bm, PREG_OFFSET_CAPTURE)) {
            $len = (int)$bm[1][0];
            $start = $bm[0][1] + strlen($bm[0][0]);
            $body = substr($raw, $start, $len);
        } elseif (preg_match('/BODY\[TEXT\]\s*"([^"]*)"/i', $raw, $bm)) {
            $body = stripcslashes($bm[1]);
        }
        $parsed = self::parseHeaders($headers);
        $seen = (bool)preg_match('/\\\\Seen/i', $raw);
        return [
            'imap_uid' => $uid,
            'message_id' => $parsed['message_id'],
            'from_addr' => $parsed['from_addr'],
            'from_name' => $parsed['from_name'],
            'to_addrs' => $parsed['to'],
            'cc_addrs' => $parsed['cc'],
            'subject' => $parsed['subject'],
            'body_text' => self::toText($body),
            'body_html' => '',
            'received_at' => $parsed['date_ts'] > 0 ? $parsed['date_ts'] : time(),
            'seen' => $seen,
            'meta' => ['attachments' => []],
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
        $literalLeft = 0;
        while (true) {
            $line = $this->readLine();
            if ($line === '' && feof($this->sock)) {
                throw new RuntimeException('IMAP connection closed during ' . $cmd);
            }
            if ($literalLeft > 0) {
                $chunk = $line . "\n";
                $literalLeft -= strlen($chunk);
                $lines[count($lines) - 1] .= $chunk;
                if ($literalLeft <= 0) {
                    $literalLeft = 0;
                }
                continue;
            }
            $lines[] = $line;
            if (preg_match('/\{(\d+)\}\s*$/', $line, $m)) {
                $literalLeft = (int)$m[1];
                continue;
            }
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

    private static function quote(string $s): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
    }

    /** @return array{from_addr:string,from_name:string,to:string,cc:string,subject:string,message_id:string,date_ts:int} */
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
            $map[strtolower(trim($k))] = trim($v);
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
        if (function_exists('iconv_mime_decode')) {
            $d = @iconv_mime_decode($s, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
            if (is_string($d) && $d !== '') {
                return $d;
            }
        }
        return $s;
    }

    private static function toText(string $body): string
    {
        $body = str_replace("\r\n", "\n", $body);
        // Quoted-printable soft breaks
        $body = preg_replace("/=\n/", '', $body) ?? $body;
        if (preg_match('/=[0-9A-F]{2}/i', $body)) {
            $decoded = quoted_printable_decode($body);
            if (is_string($decoded) && $decoded !== '') {
                $body = $decoded;
            }
        }
        return trim($body);
    }
}
