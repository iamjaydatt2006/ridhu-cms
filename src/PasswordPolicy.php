<?php

declare(strict_types=1);

namespace App;

/**
 * One password rule set for every place a password is chosen: the installer (administrator account), Change password
 * (My Profile) and accounts created or edited in Users. Self-contained (no database, no other classes), so the
 * installer can load it before the site is configured. assets/js/auth.js mirrors these rules for the live checklist
 * and strength meter; the server check here is the one that decides.
 *
 * Rules: at least MIN_LENGTH characters; at most 72 bytes (bcrypt ignores the rest); at least three of lower case,
 * upper case, digits and symbols, unless it is a long passphrase (PASSPHRASE_LENGTH+ characters); not a common
 * password, not one repeated character, and it must not contain the username or the e-mail name.
 */
final class PasswordPolicy
{
    public const MIN_LENGTH = 10;
    public const PASSPHRASE_LENGTH = 16;
    public const MAX_BYTES = 72;

    /** Seen in every breach list; compared case-insensitively, also with digits/symbols stripped from the end. */
    private const COMMON = [
        'password', 'passw0rd', 'password1', 'qwerty', 'qwertyuiop', 'asdfghjkl', 'zxcvbnm', 'letmein', 'welcome',
        'iloveyou', 'admin', 'administrator', 'changeme', 'secret', 'monkey', 'dragon', 'football', 'baseball',
        'sunshine', 'princess', 'master', 'login', 'abc123', 'trustno1', 'superman', 'starwars', 'whatever',
        'ridhu', 'ridhucms', 'india', 'cricket',
        '1234567890', '0123456789', '1111111111', '123123123', '987654321', '12345678910', '1q2w3e4r5t', '1qaz2wsx',
    ];

    /** Requirement texts, in the order shown to the user (keys match assets/js/auth.js). */
    public static function requirements(): array
    {
        return [
            'length'  => 'At least ' . self::MIN_LENGTH . ' characters',
            'mix'     => 'Three of: lower case, upper case, number, symbol (or ' . self::PASSPHRASE_LENGTH . '+ characters)',
            'common'  => 'Not a common password or a repeated character',
            'personal' => 'Does not contain your username or e-mail name',
        ];
    }

    /**
     * Problems with a password, empty when it is acceptable.
     *
     * @param array{username?:string,email?:string} $context
     * @return list<string>
     */
    public static function problems(string $password, array $context = []): array
    {
        $errors = [];
        $len = self::length($password);
        if ($len < self::MIN_LENGTH) {
            $errors[] = 'Use at least ' . self::MIN_LENGTH . ' characters.';
        }
        if (strlen($password) > self::MAX_BYTES) {
            $errors[] = 'Use at most ' . self::MAX_BYTES . ' bytes (about ' . self::MAX_BYTES . ' plain letters); longer passwords are cut off when stored.';
        }
        if ($len < self::PASSPHRASE_LENGTH && self::classes($password) < 3) {
            $errors[] = 'Mix at least three of: lower case, upper case, numbers and symbols, or use a passphrase of ' . self::PASSPHRASE_LENGTH . ' or more characters.';
        }
        if (self::isCommon($password)) {
            $errors[] = 'This password is too common or too simple. Choose something less predictable.';
        }
        $lower = mb_strtolower($password, 'UTF-8');
        foreach (self::personal($context) as $word) {
            if (str_contains($lower, $word)) {
                $errors[] = 'The password must not contain your username or e-mail name.';
                break;
            }
        }
        return $errors;
    }

    public static function acceptable(string $password, array $context = []): bool
    {
        return self::problems($password, $context) === [];
    }

    private static function length(string $s): int
    {
        return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
    }

    private static function classes(string $s): int
    {
        return (int) (bool) preg_match('/\p{Ll}/u', $s) + (int) (bool) preg_match('/\p{Lu}/u', $s)
            + (int) (bool) preg_match('/\d/', $s) + (int) (bool) preg_match('/[^\p{L}\d]/u', $s);
    }

    private static function isCommon(string $s): bool
    {
        $l = mb_strtolower($s, 'UTF-8');
        if (preg_match('/^(.)\1*$/su', $l)) {
            return true;                                            // "aaaaaaaaaa", "1111111111"
        }
        $core = preg_replace('/[\d\W_]+$/u', '', $l) ?? $l;         // "Password2026!" → "password"
        return in_array($l, self::COMMON, true) || in_array($core, self::COMMON, true);
    }

    /** @return list<string> lower-case names (3+ characters) that must not appear in the password */
    private static function personal(array $context): array
    {
        $out = [];
        $user = mb_strtolower(trim((string) ($context['username'] ?? '')), 'UTF-8');
        $mail = mb_strtolower(trim((string) ($context['email'] ?? '')), 'UTF-8');
        $local = str_contains($mail, '@') ? substr($mail, 0, (int) strpos($mail, '@')) : '';
        foreach ([$user, $local] as $w) {
            if (self::length($w) >= 3) {
                $out[] = $w;
            }
        }
        return array_values(array_unique($out));
    }
}
