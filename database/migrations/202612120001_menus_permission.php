<?php

declare(strict_types=1);

use App\Database;

/*
 * The "appearance" permission ("Website appearance") is now "menus": Admin → Navigation is all that is left of it.
 * Roles that were allowed to open it keep that right: the saved role permissions (setting `role_permissions`) are
 * rewritten from "appearance" to "menus". Unknown keys are dropped when permissions are read, so without this a role
 * would silently lose access to the menus.
 *
 * Idempotent (a role that already has "menus" is left alone) and it changes nothing else.
 */
return [
    'description' => 'Rename the role permission "appearance" to "menus"',
    'up' => static function (): void {
        $raw = Database::scalar("SELECT setting_value FROM settings WHERE setting_key = 'role_permissions'");
        $roles = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($roles)) {
            return;
        }
        $changed = false;
        foreach ($roles as $role => $keys) {
            if (!is_array($keys) || !in_array('appearance', $keys, true)) {
                continue;
            }
            $keys = array_values(array_filter($keys, static fn ($k): bool => $k !== 'appearance'));
            if (!in_array('menus', $keys, true)) {
                $keys[] = 'menus';
            }
            $roles[$role] = $keys;
            $changed = true;
        }
        if ($changed) {
            Database::execute("UPDATE settings SET setting_value = :v WHERE setting_key = 'role_permissions'", [':v' => json_encode($roles, JSON_UNESCAPED_SLASHES)]);
        }
    },
];
