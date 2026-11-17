<?php

declare(strict_types=1);

namespace App;

/**
 * Team members for the public "Our Team" page, managed from Admin → Team.
 *
 * Kept separate from {@see Users} so non-login staff can be listed (with their
 * social links) without an account, and so the team page order is editable.
 */
final class TeamMembers
{
    /** Columns the public page and admin form both read/write. */
    private const SOCIALS = [
        'social_twitter', 'social_facebook', 'social_instagram',
        'social_linkedin', 'social_youtube', 'social_website',
    ];

    /**
     * Columns used by both the public page and the admin list: team values take
     * priority, falling back to the linked author so name/photo/designation stay
     * in sync when edited from the Reporter side. The team photo is independent of
     * the author's profile avatar (used on the author detail page).
     */
    private const DISPLAY_COLS =
        "tm.id, tm.slug,
         COALESCE(NULLIF(tm.name, ''),        u.name)        AS name,
         COALESCE(NULLIF(tm.designation, ''), u.designation) AS designation,
         COALESCE(NULLIF(tm.photo, ''),       u.avatar)      AS photo,
         tm.email, tm.social_twitter, tm.social_facebook, tm.social_instagram,
         tm.social_linkedin, tm.social_youtube, tm.social_website,
         tm.user_username, tm.sort_order, tm.status,
         u.name AS author_name, u.role AS author_role";

    /** Active members for the public page, in display order. */
    public static function active(): array
    {
        return Database::select(
            "SELECT " . self::DISPLAY_COLS . "
               FROM team_members tm
               LEFT JOIN users u ON u.username = tm.user_username AND u.status = 'active'
              WHERE tm.status = 'active'
              ORDER BY tm.sort_order ASC, tm.id ASC"
        );
    }

    /** Every member for the admin list. */
    public static function all(): array
    {
        return Database::select(
            "SELECT " . self::DISPLAY_COLS . "
               FROM team_members tm
               LEFT JOIN users u ON u.username = tm.user_username
              ORDER BY tm.sort_order ASC, tm.id ASC"
        );
    }

    /** The team card linked to a given author username, or null. */
    public static function findByUsername(string $username): ?array
    {
        return Database::selectOne(
            'SELECT * FROM team_members WHERE user_username = :u',
            ['u' => $username]
        );
    }

    public static function find(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM team_members WHERE id = :id', ['id' => $id]);
    }

    /** @return int new member id */
    public static function create(array $d): int
    {
        Database::execute(
            "INSERT INTO team_members
                (name, slug, designation, bio, photo, email,
                 social_twitter, social_facebook, social_instagram, social_linkedin, social_youtube, social_website,
                 user_username, sort_order, status, created_at)
             VALUES
                (:name, :slug, :designation, :bio, :photo, :email,
                 :social_twitter, :social_facebook, :social_instagram, :social_linkedin, :social_youtube, :social_website,
                 :user_username, :sort_order, :status, NOW())",
            self::params($d)
        );
        return Database::lastInsertId();
    }

    public static function update(int $id, array $d): void
    {
        $params = self::params($d);
        $params['id'] = $id;
        Database::execute(
            "UPDATE team_members SET
                name = :name, slug = :slug, designation = :designation, bio = :bio,
                photo = :photo, email = :email,
                social_twitter = :social_twitter, social_facebook = :social_facebook,
                social_instagram = :social_instagram, social_linkedin = :social_linkedin,
                social_youtube = :social_youtube, social_website = :social_website,
                user_username = :user_username, sort_order = :sort_order, status = :status
             WHERE id = :id",
            $params
        );
    }

    public static function delete(int $id): void
    {
        Database::execute('DELETE FROM team_members WHERE id = :id', ['id' => $id]);
    }

    /** True if $slug is already used by a different member. */
    public static function slugTaken(string $slug, int $exceptId = 0): bool
    {
        return (int) Database::scalar(
            'SELECT COUNT(*) FROM team_members WHERE slug = :s AND id <> :ex',
            ['s' => $slug, 'ex' => $exceptId]
        ) > 0;
    }

    /** Build a slug from $base that is unique across the table. */
    public static function uniqueSlug(string $base, int $exceptId = 0): string
    {
        $slug = slugify($base);
        $try  = $slug;
        $n    = 2;
        while (self::slugTaken($try, $exceptId)) {
            $try = $slug . '-' . $n++;
        }
        return $try;
    }

    /** Normalise a form array into bound params (fills missing keys with ''). */
    private static function params(array $d): array
    {
        $out = [
            'name'          => trim((string) ($d['name'] ?? '')),
            'slug'          => trim((string) ($d['slug'] ?? '')),
            'designation'   => trim((string) ($d['designation'] ?? '')),
            'bio'           => trim((string) ($d['bio'] ?? '')),
            'photo'         => trim((string) ($d['photo'] ?? '')),
            'email'         => trim((string) ($d['email'] ?? '')),
            'user_username' => trim((string) ($d['user_username'] ?? '')),
            'sort_order'    => (int) ($d['sort_order'] ?? 0),
            'status'        => ($d['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active',
        ];
        foreach (self::SOCIALS as $col) {
            $out[$col] = trim((string) ($d[$col] ?? ''));
        }
        return $out;
    }
}
