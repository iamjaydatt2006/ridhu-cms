<?php

declare(strict_types=1);

/**
 * Form pieces shared by the sign-in page, Change password (My Profile) and the installer. Pure functions with no
 * dependencies (the installer loads this file before the site is configured). Styles: assets/css/auth.css (sign-in,
 * installer) and admin.css (.pw-meter, .pw-rules in the admin); behaviour: assets/js/auth.js.
 */

if (!function_exists('auth_h')) {
    function auth_h(mixed $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

/** aria attributes linking a field to its error line and to other description elements ($extra: ids). */
function auth_aria(string $id, ?string $error, string $extra = ''): string
{
    $by = trim($extra . ' ' . $id . '-error');
    return ' aria-describedby="' . auth_h($by) . '"' . ($error !== null && $error !== '' ? ' aria-invalid="true"' : '');
}

/** The (possibly empty) error line under a field; aria-live so messages added by auth.js are announced. */
function auth_error(string $id, ?string $error): string
{
    return '<p class="field-error" id="' . auth_h($id) . '-error" aria-live="polite">' . auth_h((string) $error) . '</p>';
}

/**
 * Password input with a show / hide button (the button is hidden until auth.js runs) and a Caps Lock hint.
 *
 * @param array{id:string,name:string,autocomplete:string,error?:?string,describedby?:string,required?:bool,attrs?:string} $o
 */
function auth_password_input(array $o): string
{
    $id = $o['id'];
    return '<div class="pw-field">'
        . '<input id="' . auth_h($id) . '" name="' . auth_h($o['name']) . '" type="password" autocomplete="' . auth_h($o['autocomplete']) . '"'
        . ' autocapitalize="none" spellcheck="false"' . (($o['required'] ?? true) ? ' required' : '')
        . auth_aria($id, $o['error'] ?? null, (string) ($o['describedby'] ?? '')) . ' ' . ($o['attrs'] ?? '') . '>'
        . '<button class="pw-toggle" type="button" data-pw-toggle aria-controls="' . auth_h($id) . '" aria-pressed="false" aria-label="Show password" title="Show password" hidden>'
        . '<i class="fa-solid fa-eye eye-on" aria-hidden="true"></i><i class="fa-solid fa-eye-slash eye-off" aria-hidden="true"></i></button>'
        . '</div>'
        . '<p class="caps-hint" data-caps-for="' . auth_h($id) . '" hidden><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>Caps Lock is on</p>';
}

/**
 * Strength meter and rule checklist for a new password (input id $id with data-pw-meter).
 *
 * @param array<string,string> $rules key => text (App\PasswordPolicy::requirements())
 */
function auth_password_rules(string $id, array $rules): string
{
    $html = '<div class="pw-meter" id="' . auth_h($id) . '-meter" data-score="0" aria-hidden="true"><span></span><span></span><span></span><span></span></div>'
        . '<p class="pw-meter-label" id="' . auth_h($id) . '-strength" aria-live="polite"></p>'
        . '<ul class="pw-rules" id="' . auth_h($id) . '-rules">';
    foreach ($rules as $k => $text) {
        $html .= '<li data-rule="' . auth_h($k) . '">' . auth_h($text) . '</li>';
    }
    return $html . '</ul>';
}
