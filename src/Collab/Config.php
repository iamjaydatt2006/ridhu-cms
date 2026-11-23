<?php

declare(strict_types=1);

namespace App\Collab;

use App\Settings;

/**
 * Newsroom collaboration settings (Admin → System → Newsroom Collaboration, administrators only).
 */
final class Config
{
    /** credit role => [label, public by default] */
    public const ROLES = [
        'lead'         => ['Lead author', true],
        'co_author'    => ['Co-author', true],
        'contributor'  => ['Contributing writer', true],
        'reporter'     => ['Reporter', true],
        'photographer' => ['Photographer', false],
        'fact_checker' => ['Fact checker', false],
        'editor'       => ['Editor', false],
    ];

    public const PRIORITIES = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent'];

    public const ASSIGNMENT_STATUSES = [
        'assigned'          => 'Assigned',
        'in_progress'       => 'In progress',
        'submitted'         => 'Submitted for review',
        'changes_requested' => 'Changes requested',
        'approved'          => 'Approved',
        'published'         => 'Published',
    ];

    /** notification event => [label, email by default] */
    public const EVENTS = [
        'assigned'   => ['A story is assigned to me', true],
        'mention'    => ['Someone mentions me', true],
        'submitted'  => ['A story I edit is submitted for review', true],
        'changes'    => ['Changes are requested on my story', true],
        'approved'   => ['My story is approved', false],
        'published'  => ['My story is published', false],
        'updated'    => ['A collaborator updates a story I work on', false],
        'comment'    => ['New comments on a story I work on', false],
        'deadline'   => ['A deadline is approaching', true],
        'backup'     => ['Backup results and storage warnings (administrators)', true],
    ];

    /** @return list<string> credit roles shown on the site and in structured data */
    public static function publicRoles(): array
    {
        $raw = (string) (Settings::raw('collab_public_roles') ?? '');
        $saved = $raw !== '' ? json_decode($raw, true) : null;
        if (is_array($saved)) {
            $out = array_values(array_filter(array_map('strval', $saved), static fn (string $r): bool => isset(self::ROLES[$r])));
            if ($out !== []) {
                return $out;
            }
        }
        return array_keys(array_filter(self::ROLES, static fn (array $r): bool => $r[1]));
    }

    public static function isPublicRole(string $role): bool
    {
        return in_array($role, self::publicRoles(), true);
    }

    public static function roleLabel(string $role): string
    {
        return self::ROLES[$role][0] ?? ucfirst(str_replace('_', ' ', $role));
    }

    /** 1 = one editor approves; 2 = a second approval by someone with the publish right is required. */
    public static function approvalSteps(): int
    {
        return (string) (Settings::raw('collab_approval_steps') ?? '1') === '2' ? 2 : 1;
    }

    /** Hours before a deadline when the reporter and editor are reminded. */
    public static function deadlineHours(): int
    {
        $h = (int) (Settings::raw('collab_deadline_hours') ?? '2');
        return $h >= 1 && $h <= 72 ? $h : 2;
    }

    /** Email notifications switched on for the site (each person still chooses per event). */
    public static function emailOn(): bool
    {
        return (string) (Settings::raw('collab_email') ?? '1') === '1';
    }

    /** Minutes between two autosave checkpoints of one working copy (1-60, default 5). */
    public static function checkpointMinutes(): int
    {
        $m = (int) (Settings::raw('collab_checkpoint_minutes') ?? '5');
        return $m >= 1 && $m <= 60 ? $m : 5;
    }

    /** Autosave checkpoints kept per person and story (5-200, default 30); the newest is never removed. */
    public static function checkpointKeep(): int
    {
        $n = (int) (Settings::raw('collab_checkpoint_keep') ?? '30');
        return $n >= 5 && $n <= 200 ? $n : 30;
    }

    /** @param array<string,mixed> $in */
    public static function save(array $in): void
    {
        $roles = array_values(array_filter(array_map('strval', (array) ($in['public_roles'] ?? [])), static fn (string $r): bool => isset(self::ROLES[$r])));
        if (!in_array('lead', $roles, true)) {
            array_unshift($roles, 'lead');   // the lead author is always credited publicly
        }
        Settings::set('collab_public_roles', json_encode($roles));
        Settings::set('collab_approval_steps', (string) ($in['approval_steps'] ?? '1') === '2' ? '2' : '1');
        $h = (int) ($in['deadline_hours'] ?? 2);
        Settings::set('collab_deadline_hours', (string) ($h >= 1 && $h <= 72 ? $h : 2));
        Settings::set('collab_email', !empty($in['email']) ? '1' : '0');
        $m = (int) ($in['checkpoint_minutes'] ?? 5);
        Settings::set('collab_checkpoint_minutes', (string) ($m >= 1 && $m <= 60 ? $m : 5));
        $k = (int) ($in['checkpoint_keep'] ?? 30);
        Settings::set('collab_checkpoint_keep', (string) ($k >= 5 && $k <= 200 ? $k : 30));
    }
}
