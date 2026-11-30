<?php

declare(strict_types=1);

namespace App;

/**
 * Password recovery by email for staff accounts (admin/forgot-password.php → admin/reset-password.php).
 *
 *  - The page answers the same whether or not an account exists, and the email is sent after the answer, so neither
 *    the text nor the response time tells which usernames or addresses exist.
 *  - A link holds a random 256-bit token; only its SHA-256 is stored (table password_resets). It works once, for one
 *    hour. Setting a new password closes every other open link of the account and clears its failed sign-ins.
 *  - At most 5 requests an hour from one IP address and 3 links an hour per account; requests above that are
 *    ignored silently (no email).
 *  - Mail goes through App\Mailer (SMTP when set up in Admin → Hosting & Server → Email, else PHP mail()).
 */
final class PasswordReset
{
    public const TTL = 3600;
    private const PER_IP = 5;
    private const PER_ACCOUNT = 3;

    /** Test hook: fn(string $to, string $subject, string $text): bool replaces the mailer. */
    public static $mailer = null;

    /**
     * Record a request. Returns the email to send (or null): the caller sends it with deliver() after the response.
     * @return array{to:string,subject:string,text:string}|null
     */
    public static function request(string $identifier, string $ip): ?array
    {
        $identifier = mb_substr(trim($identifier), 0, 160);
        if ($identifier === '' || !self::ipAllowed($ip)) {
            return null;
        }
        $u = Database::selectOne("SELECT id, name, username, email FROM users WHERE (username = :u OR email = :e) AND status = 'active'
            AND role IN ('admin','editor','reporter','author') LIMIT 1", [':u' => $identifier, ':e' => $identifier]);
        if ($u === null || !filter_var((string) $u['email'], FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $recent = (int) Database::scalar('SELECT COUNT(*) FROM password_resets WHERE user_id = :u AND created_at > :t',
            [':u' => (int) $u['id'], ':t' => date('Y-m-d H:i:s', time() - 3600)]);
        if ($recent >= self::PER_ACCOUNT) {
            return null;
        }
        $token = bin2hex(random_bytes(32));
        Database::execute('INSERT INTO password_resets (user_id, token_hash, ip, created_at, expires_at) VALUES (:u, :h, :ip, :c, :x)', [
            ':u' => (int) $u['id'], ':h' => hash('sha256', $token), ':ip' => mb_substr($ip, 0, 45),
            ':c' => date('Y-m-d H:i:s'), ':x' => date('Y-m-d H:i:s', time() + self::TTL)]);
        Database::execute('DELETE FROM password_resets WHERE expires_at < :t', [':t' => date('Y-m-d H:i:s', time() - 7 * 86400)]);
        $site = site_name();
        $link = base_url('admin/reset-password.php') . '?token=' . $token;
        return ['to' => (string) $u['email'], 'subject' => 'Reset your password for ' . $site,
            'text' => 'Hello ' . $u['name'] . ",\n\n"
                . 'Someone (hopefully you) asked to reset the password of your ' . $site . ' account "' . $u['username'] . "\".\n\n"
                . "Open this link within one hour to choose a new password:\n" . $link . "\n\n"
                . "The link works once. If you did not ask for this, ignore this email: your password stays as it is.\n\n"
                . 'Requested from IP address ' . $ip . ' on ' . date('j M Y, H:i T') . ".\n"];
    }

    /** Send a message returned by request() or complete() (call after the response has been sent). */
    public static function deliver(?array $mail): bool
    {
        if ($mail === null) {
            return false;
        }
        if (is_callable(self::$mailer)) {
            return (bool) (self::$mailer)($mail['to'], $mail['subject'], $mail['text']);
        }
        $r = Mailer::send($mail['to'], $mail['subject'], $mail['text'], ['auto' => true]);
        if (!$r['ok']) {
            error_log('[password-reset] email could not be sent: ' . (string) $r['error']);
        }
        return $r['ok'];
    }

    /** The open, unexpired link's account, or null. @return array{reset_id:int,id:int,name:string,username:string,email:string}|null */
    public static function find(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $r = Database::selectOne("SELECT r.id AS reset_id, u.id, u.name, u.username, u.email FROM password_resets r JOIN users u ON u.id = r.user_id
            WHERE r.token_hash = :h AND r.used_at IS NULL AND r.expires_at > :now AND u.status = 'active' LIMIT 1",
            [':h' => hash('sha256', $token), ':now' => date('Y-m-d H:i:s')]);
        return $r === null ? null : ['reset_id' => (int) $r['reset_id'], 'id' => (int) $r['id'], 'name' => (string) $r['name'], 'username' => (string) $r['username'], 'email' => (string) $r['email']];
    }

    /**
     * Set the new password through a valid link.
     * @return array{ok:bool,error:string,mail:?array{to:string,subject:string,text:string}}
     */
    public static function complete(string $token, string $password, string $confirm, string $ip): array
    {
        $u = self::find($token);
        if ($u === null) {
            return ['ok' => false, 'error' => 'This link has expired or was already used. Ask for a new one.', 'mail' => null];
        }
        $problems = PasswordPolicy::problems($password, ['username' => $u['username'], 'email' => $u['email']]);
        if ($password === '' || $problems !== []) {
            return ['ok' => false, 'error' => $password === '' ? 'Choose a new password.' : implode(' ', $problems), 'mail' => null];
        }
        if (!hash_equals($password, $confirm)) {
            return ['ok' => false, 'error' => 'The two passwords do not match.', 'mail' => null];
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            // the link is claimed first: two submissions of the same link cannot both succeed
            $claimed = Database::execute('UPDATE password_resets SET used_at = :now WHERE id = :id AND used_at IS NULL',
                [':now' => date('Y-m-d H:i:s'), ':id' => $u['reset_id']]);
            if ($claimed !== 1) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'This link was already used. Ask for a new one.', 'mail' => null];
            }
            Database::execute('UPDATE users SET password_hash = :h WHERE id = :id', [':h' => password_hash($password, PASSWORD_BCRYPT), ':id' => $u['id']]);
            Database::execute('UPDATE password_resets SET used_at = :now WHERE user_id = :u AND used_at IS NULL', [':now' => date('Y-m-d H:i:s'), ':u' => $u['id']]);
            Database::execute('DELETE FROM login_attempts WHERE identifier IN (:a, :b)', [':a' => $u['username'], ':b' => $u['email']]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[password-reset] ' . $e->getMessage());
            return ['ok' => false, 'error' => 'The password could not be saved. Please try again.', 'mail' => null];
        }
        $site = site_name();
        return ['ok' => true, 'error' => '', 'mail' => ['to' => $u['email'], 'subject' => 'Your ' . $site . ' password was changed',
            'text' => 'Hello ' . $u['name'] . ",\n\nThe password of your " . $site . ' account "' . $u['username'] . '" was changed on ' . date('j M Y, H:i T')
                . ' from IP address ' . $ip . ".\n\nIf this was not you, contact the site administrator at once.\n"]];
    }

    /** At most PER_IP requests an hour from one address (counted for every request, also unknown accounts). */
    private static function ipAllowed(string $ip): bool
    {
        $dir = APP_ROOT . '/storage/cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $f = $dir . '/pwreset_' . hash('sha256', 'pwreset|' . $ip) . '.cache';
        $h = @fopen($f, 'c+');
        if ($h === false) {
            return true;                                    // no cache folder: the per-account limit still applies
        }
        try {
            flock($h, LOCK_EX);
            $list = json_decode((string) stream_get_contents($h), true);
            $now = time();
            $list = array_values(array_filter(is_array($list) ? $list : [], static fn ($t) => is_int($t) && $t > $now - 3600));
            $ok = count($list) < self::PER_IP;
            if ($ok) {
                $list[] = $now;
            }
            ftruncate($h, 0);
            rewind($h);
            fwrite($h, (string) json_encode($list));
            return $ok;
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /** Send the response now and keep working (the email after it). */
    public static function finishResponse(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } else {
            @ob_flush();
            flush();
        }
    }
}
