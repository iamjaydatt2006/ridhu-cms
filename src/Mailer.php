<?php

declare(strict_types=1);

namespace App;

/**
 * Outgoing email for the admin (replies to contact messages). No dependencies.
 *
 * Transport, from config/config.php (never from the database, so the password is not in backups or the admin):
 *
 *   'mail' => [
 *       'transport'  => 'smtp',            // smtp | mail (PHP mail(), the default when no SMTP host is set)
 *       'host'       => 'smtp.hostinger.com',
 *       'port'       => 465,               // 465 = ssl, 587 = tls (STARTTLS), 25 = none
 *       'encryption' => 'ssl',             // ssl | tls | none
 *       'username'   => 'desk@example.com',
 *       'password'   => '…',
 *       'from_email' => 'desk@example.com', // defaults to the username, else no-reply@<site host>
 *       'from_name'  => 'The Ridhu Times',  // defaults to the site name
 *       'timeout'    => 15,
 *   ],
 *
 * send() reports what really happened: with SMTP, ok only when the server accepted the message (250 after DATA);
 * with mail(), ok means PHP handed it to the server's mail program (delivery itself cannot be confirmed).
 */
final class Mailer
{
    /** Test hook: fn(array $msg): array{ok:bool,error?:string} replaces the transport. */
    public static $transport = null;

    /** @return array{transport:string,host:string,port:int,encryption:string,username:string,password:string,from_email:string,from_name:string,timeout:int} */
    public static function config(): array
    {
        $c = (array) config('mail', []);
        $host = trim((string) ($c['host'] ?? ''));
        $transport = strtolower((string) ($c['transport'] ?? ($host !== '' ? 'smtp' : 'mail')));
        $enc = strtolower((string) ($c['encryption'] ?? ''));
        $port = (int) ($c['port'] ?? 0);
        if (!in_array($enc, ['ssl', 'tls', 'none'], true)) {
            $enc = $port === 465 ? 'ssl' : ($port === 25 ? 'none' : 'tls');
        }
        $port = $port > 0 ? $port : ($enc === 'ssl' ? 465 : ($enc === 'tls' ? 587 : 25));
        $user = trim((string) ($c['username'] ?? ''));
        $siteHost = (string) (parse_url(base_url('/'), PHP_URL_HOST) ?: 'localhost');
        $from = trim((string) ($c['from_email'] ?? ''));
        if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $from = filter_var($user, FILTER_VALIDATE_EMAIL) ? $user : 'no-reply@' . preg_replace('/^www\./', '', $siteHost);
        }
        return [
            'transport' => $transport === 'smtp' && $host !== '' ? 'smtp' : 'mail',
            'host' => $host, 'port' => $port, 'encryption' => $enc, 'username' => $user, 'password' => (string) ($c['password'] ?? ''),
            'from_email' => $from, 'from_name' => self::clean((string) ($c['from_name'] ?? '') ?: site_name()),
            'timeout' => max(3, min(60, (int) ($c['timeout'] ?? 15))),
        ];
    }

    /** What the admin may show about the transport (never the password). */
    public static function describe(): string
    {
        $c = self::config();
        return $c['transport'] === 'smtp'
            ? 'SMTP ' . $c['host'] . ':' . $c['port'] . ' (' . $c['encryption'] . '), from ' . $c['from_email']
            : 'PHP mail() on this server, from ' . $c['from_email'] . ' (no SMTP server set in config/config.php)';
    }

    /**
     * Send a plain-text email.
     * @param array{reply_to?:string,in_reply_to?:string} $opt
     * @return array{ok:bool,transport:string,error:?string,message_id:string}
     */
    public static function send(string $to, string $subject, string $text, array $opt = []): array
    {
        $c = self::config();
        $msgId = '<' . bin2hex(random_bytes(12)) . '@' . (explode('@', $c['from_email'])[1] ?? 'localhost') . '>';
        $fail = static fn (string $e): array => ['ok' => false, 'transport' => $c['transport'], 'error' => $e, 'message_id' => $msgId];
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to)) {
            return $fail('The recipient address is not a valid email address.');
        }
        $subject = self::clean($subject);
        if ($subject === '' || trim($text) === '') {
            return $fail('The subject and the message must not be empty.');
        }
        $replyTo = (string) ($opt['reply_to'] ?? '');
        $headers = [
            'Date: ' . date('r'),
            'From: ' . self::name($c['from_name']) . ' <' . $c['from_email'] . '>',
            'To: <' . $to . '>',
            'Subject: ' . self::encode($subject),
            'Message-ID: ' . $msgId,
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];
        if (filter_var($replyTo, FILTER_VALIDATE_EMAIL) && !preg_match('/[\r\n]/', $replyTo)) {
            $headers[] = 'Reply-To: <' . $replyTo . '>';
        }
        $inReply = (string) ($opt['in_reply_to'] ?? '');
        if (preg_match('/^<[^<>\s]{3,200}>$/', $inReply)) {
            $headers[] = 'In-Reply-To: ' . $inReply;
            $headers[] = 'References: ' . $inReply;
        }
        $body = chunk_split(base64_encode(str_replace(["\r\n", "\r"], "\n", $text)), 76, "\r\n");

        if (is_callable(self::$transport)) {
            $r = (array) (self::$transport)(['to' => $to, 'subject' => $subject, 'text' => $text, 'headers' => $headers, 'config' => $c]);
            return ['ok' => !empty($r['ok']), 'transport' => 'test', 'error' => $r['error'] ?? (!empty($r['ok']) ? null : 'rejected'), 'message_id' => $msgId];
        }
        if ($c['transport'] === 'smtp') {
            $err = self::smtp($c, $to, implode("\r\n", $headers) . "\r\n\r\n" . $body);
            return $err === null ? ['ok' => true, 'transport' => 'smtp', 'error' => null, 'message_id' => $msgId] : $fail($err);
        }
        if (!function_exists('mail')) {
            return $fail('PHP mail() is disabled on this server and no SMTP server is set in config/config.php.');
        }
        // mail() takes To and Subject separately
        $extra = array_values(array_filter($headers, static fn (string $h): bool => !str_starts_with($h, 'To:') && !str_starts_with($h, 'Subject:')));
        $ok = @mail($to, self::encode($subject), $body, implode("\r\n", $extra), '-f' . $c['from_email']);
        if (!$ok) {
            $ok = @mail($to, self::encode($subject), $body, implode("\r\n", $extra));     // some hosts refuse -f
        }
        return $ok ? ['ok' => true, 'transport' => 'mail', 'error' => null, 'message_id' => $msgId]
            : $fail('The server\'s mail program refused the message (PHP mail() returned false). Set an SMTP server in config/config.php.');
    }

    /** One SMTP conversation. @return string|null error, null when the server accepted the message */
    private static function smtp(array $c, string $to, string $data): ?string
    {
        $remote = ($c['encryption'] === 'ssl' ? 'ssl://' : 'tcp://') . $c['host'] . ':' . $c['port'];
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $c['host']]]);
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client($remote, $errno, $errstr, $c['timeout'], STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            return 'Could not connect to the SMTP server ' . $c['host'] . ':' . $c['port'] . ($errstr !== '' ? ' (' . $errstr . ')' : '') . '.';
        }
        stream_set_timeout($fp, $c['timeout']);
        $read = static function () use ($fp): array {
            $lines = '';
            while (($l = fgets($fp, 1024)) !== false) {
                $lines .= $l;
                if (strlen($l) < 4 || $l[3] === ' ') {
                    break;
                }
            }
            return [(int) substr($lines, 0, 3), trim($lines)];
        };
        $cmd = static function (string $line, array $want) use ($fp, $read): ?string {
            fwrite($fp, $line . "\r\n");
            [$code, $text] = $read();
            return in_array($code, $want, true) ? null : ($code === 0 ? 'no answer (timeout)' : $text);
        };
        $quit = false;
        $step = static fn (string $what, ?string $err): ?string => $err === null ? null : 'The SMTP server refused ' . $what . ': ' . mb_substr($err, 0, 300);
        try {
            [$code, $text] = $read();
            if ($code !== 220) {
                return $step('the connection', $text !== '' ? $text : 'no greeting');
            }
            $me = (string) (parse_url(base_url('/'), PHP_URL_HOST) ?: 'localhost');
            if (($e = $step('EHLO', $cmd('EHLO ' . $me, [250]))) !== null) {
                return $e;
            }
            if ($c['encryption'] === 'tls') {
                if (($e = $step('STARTTLS', $cmd('STARTTLS', [220]))) !== null) {
                    return $e;
                }
                if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0))) {
                    return 'The TLS connection to the SMTP server could not be established (certificate or protocol problem).';
                }
                if (($e = $step('EHLO', $cmd('EHLO ' . $me, [250]))) !== null) {
                    return $e;
                }
            }
            if ($c['username'] !== '') {
                if (($e = $cmd('AUTH LOGIN', [334])) !== null) {
                    return $step('the login', $e);
                }
                if (($e = $cmd(base64_encode($c['username']), [334])) !== null) {
                    return $step('the user name', $e);
                }
                if (($e = $cmd(base64_encode($c['password']), [235])) !== null) {
                    return 'The SMTP server did not accept the user name and password (' . mb_substr($e, 0, 200) . ').';
                }
            }
            if (($e = $step('the sender ' . $c['from_email'], $cmd('MAIL FROM:<' . $c['from_email'] . '>', [250]))) !== null) {
                return $e;
            }
            if (($e = $step('the recipient ' . $to, $cmd('RCPT TO:<' . $to . '>', [250, 251]))) !== null) {
                return $e;
            }
            if (($e = $step('DATA', $cmd('DATA', [354]))) !== null) {
                return $e;
            }
            $data = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $data));       // dot-stuffing
            fwrite($fp, str_replace("\n", "\r\n", (string) $data) . "\r\n.\r\n");
            [$code, $text] = $read();
            if ($code !== 250) {
                return $step('the message', $code === 0 ? 'no answer (timeout)' : $text);
            }
            $quit = true;
            $cmd('QUIT', [221]);
            return null;
        } finally {
            if (!$quit) {
                @fwrite($fp, "QUIT\r\n");                       // end the session politely after a refusal
            }
            fclose($fp);
        }
    }

    /** A header value: one line, no control characters. */
    private static function clean(string $v): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v));
    }

    /** A display name: quoted when plain ASCII, else encoded. */
    private static function name(string $v): string
    {
        return preg_match('/^[\x20-\x7E]*$/', $v) ? '"' . addcslashes($v, '"\\') . '"' : self::encode($v);
    }

    private static function encode(string $v): string
    {
        return preg_match('/^[\x20-\x7E]*$/', $v) ? $v : '=?UTF-8?B?' . base64_encode($v) . '?=';
    }
}
