<?php

declare(strict_types=1);

namespace App;

/**
 * Role permissions for the admin panel.
 *
 * Admins can always do everything. For the other roles (editor, reporter) the admin
 * ticks what each role may open, on Admin > People > Permissions. The choice is kept
 * as JSON in the `role_permissions` setting. Until it is saved the defaults below apply,
 * and they match how the panel behaved before this screen existed.
 *
 * Settings and People stay admin-only on purpose: a role that could edit them could
 * hand itself (or anyone) admin rights.
 */
final class Permissions
{
    /** Roles whose rights can be changed (admin is always allowed everything). */
    public const ROLES = ['editor', 'reporter', 'author'];

    /** key => [label, hint, default roles] */
    public const CATALOG = [
        'publish'     => ['Publish directly', 'Publish news straight away. Without this, a role can only add news and send it for review', ['editor']],
        'push'        => ['Push notifications', 'Send notifications to readers who allowed them (Admin → Push)', ['editor']],
        'verify'      => ['Verify News',  'Approve news that others sent for review, or request changes', ['editor']],
        'assign'      => ['Assignments',  'Assign stories to reporters, contributors and editors; set priority, deadline and instructions', ['editor']],
        'credits'     => ['Bylines & credits', 'Choose who is credited on a story, their roles and the order of the byline', ['editor']],
        'categories'  => ['Categories',   'Add, edit and delete categories',            ['editor']],
        'tags'        => ['Tags',         'Manage tags',                                ['editor']],
        'web_stories' => ['Web Stories',  'Create and edit web stories',                ['editor']],
        'web_stories_publish' => ['Publish web stories', 'Publish or schedule web stories. Without this, stories are sent for review', ['editor']],
        'live'        => ['Live coverage', 'Open live blogs and write updates (saved as drafts or sent for approval)', ['editor', 'reporter']],
        'live_publish' => ['Publish live updates', 'Publish, schedule, pin and unpublish live updates straight away', ['editor']],
        'comments'    => ['Comments',     'Approve, reply to and delete comments',      ['editor']],
        'messages'    => ['Messages',     'Read contact-form messages',                 ['editor']],
        'media'       => ['Media',        'Upload and delete images and files',         ['editor']],
        'ads'         => ['Ads',          'Manage advertisements',                      ['editor']],
        'live_tv'     => ['Live TV',      'Live TV and YouTube videos',                 ['editor']],
        'pages'       => ['Pages',        'Edit About, Privacy, Terms and other pages', ['editor']],
        'seo'         => ['SEO management', 'Sitemaps, feeds, Google News sitemap, indexing settings and validation (robots.txt stays admin-only)', []],
        'appearance'  => ['Website appearance', 'Branding, menus, homepage sections, footer, typography and theme', []],
    ];

    private const SETTING = 'role_permissions';

    /** @var array<string,list<string>>|null */
    private static ?array $map = null;

    /** @return array<string,list<string>> role => permission keys */
    public static function map(): array
    {
        if (self::$map !== null) {
            return self::$map;
        }
        $map = [];
        foreach (self::ROLES as $r) {
            $map[$r] = [];
            foreach (self::CATALOG as $key => $def) {
                if (in_array($r, $def[2], true)) {
                    $map[$r][] = $key;
                }
            }
        }
        $raw = setting(self::SETTING, '');
        $saved = ($raw !== null && $raw !== '') ? json_decode($raw, true) : null;
        if (is_array($saved)) {
            foreach (self::ROLES as $r) {
                if (isset($saved[$r]) && is_array($saved[$r])) {
                    $map[$r] = array_values(array_filter(
                        array_map('strval', $saved[$r]),
                        static fn (string $k): bool => isset(self::CATALOG[$k])
                    ));
                }
            }
        }
        return self::$map = $map;
    }

    public static function allows(string $role, string $perm): bool
    {
        if ($role === 'admin') {
            return true;
        }
        return in_array($perm, self::map()[$role] ?? [], true);
    }

    /** Roles (admin included) that hold this permission. @return list<string> */
    public static function rolesWith(string $perm): array
    {
        $out = ['admin'];
        foreach (self::ROLES as $r) {
            if (self::allows($r, $perm)) {
                $out[] = $r;
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $posted role => list of permission keys */
    public static function save(array $posted): void
    {
        $clean = [];
        foreach (self::ROLES as $r) {
            $keys = isset($posted[$r]) && is_array($posted[$r]) ? $posted[$r] : [];
            $clean[$r] = array_values(array_filter(
                array_map('strval', $keys),
                static fn (string $k): bool => isset(self::CATALOG[$k])
            ));
        }
        Settings::set(self::SETTING, json_encode($clean, JSON_UNESCAPED_UNICODE));
        self::$map = null;
    }

    public static function reset(): void
    {
        Settings::set(self::SETTING, '');
        self::$map = null;
    }
}
