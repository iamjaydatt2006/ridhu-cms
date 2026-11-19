<?php

declare(strict_types=1);

namespace App;

/**
 * Session-based authentication for the admin panel.
 *
 * - Passwords verified with password_verify() against bcrypt hashes.
 * - Session ID regenerated on login (prevents fixation).
 * - Simple per-session throttling slows brute-force attempts.
 */
final class Auth
{
    private const SESSION_KEY = 'auth_user_id';
    private const MAX_ATTEMPTS = 6;
    private const LOCK_SECONDS = 300;

    /** @var array<string,mixed>|null */
    private static ?array $cachedUser = null;

    public static function attempt(string $identifier, string $password): bool
    {
        $identifier = trim($identifier);
        if (self::isLockedOut()) {
            return false;
        }

        $user = Database::selectOne(
            "SELECT * FROM users
              WHERE (username = :u OR email = :e) AND status = 'active'
              LIMIT 1",
            [':u' => $identifier, ':e' => $identifier]
        );

        if ($user === null || !password_verify($password, (string) $user['password_hash'])) {
            self::recordFailure($identifier);
            return false;
        }

        if (password_needs_rehash((string) $user['password_hash'], PASSWORD_BCRYPT)) {
            Database::execute(
                'UPDATE users SET password_hash = :h WHERE id = :id',
                [':h' => password_hash($password, PASSWORD_BCRYPT), ':id' => $user['id']]
            );
        }

        self::clearFailures($identifier);
        session_regenerate_id(true);
        $_SESSION[self::SESSION_KEY] = (int) $user['id'];
        Database::execute('UPDATE users SET last_login = NOW() WHERE id = :id', [':id' => $user['id']]);

        return true;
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
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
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
            'DELETE FROM login_attempts WHERE ip = :ip OR identifier = :id',
            [':ip' => self::clientIp(), ':id' => $identifier]
        );
    }
}
