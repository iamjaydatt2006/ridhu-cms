<?php

declare(strict_types=1);

/**
 * A minimal SMTP server for tests (App\Mailer). Accepts AUTH LOGIN, stores every message it accepts as a file.
 *
 *   php tools/fake-smtp.php --port=2526 --dir=/tmp/smtp-out [--reject=bad@example.com] [--auth=user:pass]
 *
 * --pidfile: write the process id there. --reject: RCPT TO this address answers 550 (a refused recipient). --auth: only these credentials log in (535 else).
 * One connection at a time; stops on SIGTERM. Never use it as a real mail server.
 */
$opt = getopt('', ['port::', 'dir::', 'reject::', 'auth::', 'pidfile::']);
$port = (int) ($opt['port'] ?? 2526);
$dir = (string) ($opt['dir'] ?? sys_get_temp_dir() . '/fake-smtp');
$reject = strtolower((string) ($opt['reject'] ?? ''));
[$user, $pass] = array_pad(explode(':', (string) ($opt['auth'] ?? ''), 2), 2, '');
@mkdir($dir, 0775, true);
if (function_exists('pcntl_signal')) {
    pcntl_signal(SIGPIPE, SIG_IGN);                     // a client that hangs up must not stop the server
}
$srv = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if (!$srv) {
    fwrite(STDERR, "fake-smtp: $errstr\n");
    exit(1);
}
if (!empty($opt['pidfile'])) {
    file_put_contents((string) $opt['pidfile'], (string) getmypid());       // so the caller can stop this process itself
}
fwrite(STDOUT, "fake-smtp listening on 127.0.0.1:$port, writing to $dir\n");
while ($c = @stream_socket_accept($srv, -1)) {
    stream_set_timeout($c, 20);
    $w = static fn (string $l) => @fwrite($c, $l . "\r\n");
    $w('220 fake-smtp ready');
    $from = '';
    $to = [];
    $authed = $user === '';
    $state = '';
    $u = '';
    while (($line = fgets($c, 8192)) !== false) {
        $l = rtrim($line, "\r\n");
        if ($state === 'auth_user') { $u = base64_decode($l); $state = 'auth_pass'; $w('334 UGFzc3dvcmQ6'); continue; }
        if ($state === 'auth_pass') {
            $state = '';
            if ($user === '' || ($u === $user && base64_decode($l) === $pass)) { $authed = true; $w('235 2.7.0 Authentication successful'); } else { $w('535 5.7.8 Authentication credentials invalid'); }
            continue;
        }
        $cmd = strtoupper(substr($l, 0, 4));
        if ($cmd === 'EHLO' || $cmd === 'HELO') { fwrite($c, "250-fake-smtp\r\n250-AUTH LOGIN\r\n250 8BITMIME\r\n"); }
        elseif ($cmd === 'AUTH') { $state = 'auth_user'; $w('334 VXNlcm5hbWU6'); }
        elseif ($cmd === 'MAIL') { if (!$authed) { $w('530 5.7.0 Authentication required'); continue; } $from = trim(substr($l, 10), '<> '); $to = []; $w('250 OK'); }
        elseif ($cmd === 'RCPT') {
            $addr = strtolower(trim(substr($l, 8), '<> '));
            if ($reject !== '' && $addr === $reject) { $w('550 5.1.1 Mailbox unavailable'); } else { $to[] = $addr; $w('250 OK'); }
        }
        elseif ($cmd === 'DATA') {
            if ($to === []) { $w('503 5.5.1 No recipients'); continue; }
            $w('354 End data with <CR><LF>.<CR><LF>');
            $data = '';
            while (($d = fgets($c, 8192)) !== false) {
                if (rtrim($d, "\r\n") === '.') { break; }
                $data .= str_starts_with($d, '..') ? substr($d, 1) : $d;
            }
            $f = $dir . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.eml';
            file_put_contents($f, "X-Fake-From: $from\r\nX-Fake-To: " . implode(',', $to) . "\r\n" . $data);
            $w('250 OK queued as ' . basename($f));
        }
        elseif ($cmd === 'RSET') { $from = ''; $to = []; $w('250 OK'); }
        elseif ($cmd === 'NOOP') { $w('250 OK'); }
        elseif ($cmd === 'QUIT') { $w('221 Bye'); break; }
        else { $w('502 5.5.2 Command not recognised'); }
    }
    fclose($c);
}
