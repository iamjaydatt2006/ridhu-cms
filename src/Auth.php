<?php

declare(strict_types=1);

namespace App;

/**
 * Session-based authentication for the admin panel.
 *
 * - Passwords verified with password_verify() against bcrypt hashes.
 * - Session ID regenerated on login (prevents fixation).
 * - Per-IP throttling (login_attempts) slows brute-force attempts.
 * - Unknown accounts take as long to reject as wrong passwords (a dummy bcrypt check), so response times do not
 *   reveal which usernames or e-mail addresses exist; callers show one message for both.
 */
final class Auth
{
    private const SESSION_KEY = 'auth_user_id';
    private const MAX_ATTEMPTS = 6;
    private const LOCK_SECONDS = 300;
    /** bcrypt hash of a random value nobody knows: verified against when the account does not exist. */
    private const DUMMY_HASH = '$2y$10$aTJWJc68P374sn9bt/3HYORic6/toShHXD/uaFcsTajdnyKgxXRE6';

    /** @var array<string,mixed>|null */
    private static ?array $cachedUser = null;

    public const OK = 'ok';
    public const INVALID = 'invalid';
    public const THROTTLED = 'throttled';
    /** The database (or the server) could not answer: this says nothing about the password. */
    public const UNAVAILABLE = 'unavailable';

    /**
     * Sign in and say exactly what happened: OK, INVALID (unknown account or wrong password), THROTTLED (too many
     * failures from this address) or UNAVAILABLE (the database failed or timed out).
     *
     * Only a completed comparison against a found account (or the dummy hash of a missing one) counts as a failed
     * attempt. A database error before that point is never recorded as a wrong password, so a busy or restarting
     * server cannot lock an administrator out or make a correct password look wrong.
     */
    public static function login(string $identifier, string $password): string
    {
        $identifier = trim($identifier);
        try {
            if (self::isLockedOut()) {
                return self::THROTTLED;
            }
            $user = Database::selectOne(
                "SELECT * FROM users
                  WHERE (username = :u OR email = :e) AND status = 'active'
                  LIMIT 1",
                [':u' => $identifier, ':e' => $identifier]
            );
        } catch (\Throwable $e) {
            self::infrastructureFailure($e);
            return self::UNAVAILABLE;
        }

        $valid = password_verify($password, $user !== null ? (string) $user['password_hash'] : self::DUMMY_HASH);
        if ($user === null || !$valid) {
            try {
                self::recordFailure($identifier);
            } catch (\Throwable $e) {
                self::infrastructureFailure($e);          // the password was wrong; failing to count it changes nothing for the user
            }
            return self::INVALID;
        }

        try {
            if (password_needs_rehash((string) $user['password_hash'], PASSWORD_BCRYPT)) {
                Database::execute(
                    'UPDATE users SET password_hash = :h WHERE id = :id',
                    [':h' => password_hash($password, PASSWORD_BCRYPT), ':id' => $user['id']]
                );
            }
        } catch (\Throwable $e) {
            self::infrastructureFailure($e);              // the rehash is an upgrade of the stored hash; sign-in does not depend on it
        }
        try {
            self::clearFailures($identifier);
        } catch (\Throwable $e) {
            self::infrastructureFailure($e);
        }
        session_regenerate_id(true);
        $_SESSION[self::SESSION_KEY] = (int) $user['id'];
        try {
            Database::execute('UPDATE users SET last_login = NOW() WHERE id = :id', [':id' => $user['id']]);
        } catch (\Throwable $e) {
            self::infrastructureFailure($e);              // the timestamp is informational
        }
        return self::OK;
    }

    /** Boolean form of login() for callers that do not need the reason. */
    public static function attempt(string $identifier, string $password): bool
    {
        return self::login($identifier, $password) === self::OK;
    }

    /** @return string error reference of the logged event */
    private static function infrastructureFailure(\Throwable $e): string
    {
        return (string) (AppErrors::event('auth', 'error', 'Sign-in could not reach the database: ' . get_class($e) . ': ' . $e->getMessage(),
            ['transient' => Database::isTransient($e) ? 'yes' : 'no'], 503)['ref'] ?? '');
    }

    /** Too many failed sign-ins from this IP address (the sign-in page says so instead of "incorrect password"). */
    public static function throttled(): bool
    {
        try {
            return self::isLockedOut();
        } catch (\Throwable) {
            return false;
        }
    }

    /** Minutes until this IP address may try again (at least 1 while throttled). */
    public static function retryMinutes(): int
    {
        $oldest = (string) Database::scalar(
            'SELECT MIN(created_at) FROM (SELECT created_at FROM login_attempts WHERE ip = :ip AND created_at > :since ORDER BY created_at DESC LIMIT ' . self::MAX_ATTEMPTS . ') t',
            [':ip' => self::clientIp(), ':since' => date('Y-m-d H:i:s', time() - self::LOCK_SECONDS)]
        );
        $left = $oldest !== '' ? self::LOCK_SECONDS - (time() - (int) strtotime($oldest)) : self::LOCK_SECONDS;
        return max(1, (int) ceil($left / 60));
    }

    /**
     * Re-check the signed-in user's password (Change password). Uses the same per-IP throttle as sign-in, so the
     * form can not be used to guess the password of an unattended session.
     */
    public static function verifyCurrentPassword(string $password): bool
    {
        $id = self::id();
        if ($id === null || self::isLockedOut()) {
            return false;
        }
        $hash = (string) Database::scalar("SELECT password_hash FROM users WHERE id = :id AND status = 'active'", [':id' => $id]);
        if (password_verify($password, $hash !== '' ? $hash : self::DUMMY_HASH) && $hash !== '') {
            return true;
        }
        self::recordFailure('password-change:' . $id);
        return false;
    }

    /** After a password change: a new session id, the user stays signed in. */
    public static function refreshSession(): void
    {
        self::$cachedUser = null;
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public static function check(): bool
    {
        return !empty($_SESSION[self::SESSION_KEY]);
    }

    public static function id(): ?int
    {
        return isset($_SESSION[self::SESSION_KEY]) ? (int) $_SESSION[self::SESSION_KEY] : null;
    }

    /** @return array<string,mixed>|null */
    public static function user(): ?array
    {
        if (!self::check()) {
            return null;
        }
        if (self::$cachedUser === null) {
            self::$cachedUser = Database::selectOne(
                'SELECT id, name, email, username, role, avatar, designation
                   FROM users WHERE id = :id AND status = \'active\'',
                [':id' => self::id()]
            ) ?? [];
            // Session points at a missing/suspended user → drop it.
            if (self::$cachedUser === []) {
                self::logout();
                return null;
            }
        }
        return self::$cachedUser ?: null;
    }

    public static function logout(): void
    {
        self::$cachedUser = null;
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    public static function requireLogin(): void
    {
        if (!self::check()) {
            if (ErrorPages::wantsJson() || ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
                ErrorPages::send(401, ['admin' => true, 'message' => 'Your session has ended. Please sign in again.']);
            }
            redirect(base_url('admin/login.php'));   // a page view: send the browser to the sign-in form
        }
    }

    public static function requireRole(string ...$roles): void
    {
        self::requireLogin();
        $user = self::user();
        if ($user === null || !in_array($user['role'], $roles, true)) {
            ErrorPages::send(403, ['admin' => true, 'message' => 'You do not have permission to do this.']);
        }
    }

    /** Whether the signed-in user may use a permission (see App\Permissions). Admins always may. */
    public static function can(string $perm): bool
    {
        $user = self::user();
        return $user !== null && Permissions::allows((string) $user['role'], $perm);
    }

    public static function isAdmin(): bool
    {
        return (string) (self::user()['role'] ?? '') === 'admin';
    }

    /** Reporters and authors write their own news only; it is sent for review. */
    public static function isContributor(): bool
    {
        return in_array((string) (self::user()['role'] ?? ''), ['reporter', 'author'], true);
    }

    public static function requirePermission(string $perm): void
    {
        self::requireLogin();
        if (!self::can($perm)) {
            ErrorPages::send(403, ['admin' => true, 'message' => 'You do not have permission to do this.']);
        }
    }

    // ---- brute-force throttling (persistent store, keyed by IP + identifier) ----

    private static function clientIp(): string
    {
        return client_ip();
    }

    /**
     * Locked when failures from THIS IP exceed the limit within the window.
     *
     * Throttling is keyed strictly on the source IP. Counting failures by
     * identifier across all IPs (the previous behaviour) let anyone lock out a
     * known username — e.g. hammer bad passwords for "admin" to lock the real
     * admin out on demand (an account-lockout DoS). Per-IP throttling stops the
     * realistic single-host brute-force without handing out that lever.
     */
    private static function isLockedOut(): bool
    {
        $since = date('Y-m-d H:i:s', time() - self::LOCK_SECONDS);
        $count = (int) Database::scalar(
            'SELECT COUNT(*) FROM login_attempts WHERE created_at > :since AND ip = :ip',
            [':since' => $since, ':ip' => self::clientIp()]
        );
        return $count >= self::MAX_ATTEMPTS;
    }

    private static function recordFailure(string $identifier): void
    {
        Database::execute(
            'INSERT INTO login_attempts (ip, identifier, created_at) VALUES (:ip, :id, NOW())',
            [':ip' => self::clientIp(), ':id' => $identifier]
        );
        Database::execute('DELETE FROM login_attempts WHERE created_at < (NOW() - INTERVAL 1 DAY)');
    }

    private static function clearFailures(string $identifier): void
    {
        Database::execute(
            // only this account's failures from this address: signing in to one's own account must not wipe the
            // failures recorded against other accounts from the same IP (that would defeat the IP limit)
            'DELETE FROM login_attempts WHERE identifier = :id AND ip = :ip',
            [':ip' => self::clientIp(), ':id' => $identifier]
        );
    }
}
