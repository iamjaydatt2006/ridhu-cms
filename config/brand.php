<?php

declare(strict_types=1);

/**
 * Default identity of the website this CMS runs (neutral: no real brand ships with the CMS).
 *
 * Every value can be set in Admin → Settings without touching code; a value saved there always wins.
 * This file only supplies the starting point for a new site. Empty values are hidden on the site
 * (contact details, social links) or derived (the domain comes from app.base_url in config/config.php).
 * Image paths are relative to /assets/. With no logo the site name is shown as a text wordmark.
 *
 * The product name of the CMS itself (admin, login, installer) is config('cms.name'), not part of this file.
 */
return [
    // ---- Identity --------------------------------------------------------
    'site_name'     => 'My Website',
    'site_name_hi'  => '',
    'domain'        => '',               // no scheme, no www; empty = taken from app.base_url
    'site_tagline'  => '',
    'site_lang'     => 'en',
    'site_short_name' => '',            // app name on phones (12 characters or fewer); empty = shortened site name
    'org_type'      => 'Organization',   // publisher in structured data: Organization, or NewsMediaOrganization for a news publisher
    'footer_about'  => '',
    'default_meta_desc' => '',

    // ---- Publisher / legal ----------------------------------------------
    'editor_name'   => '',
    'prgi_reg_no'   => '',

    // ---- Contact (empty = hidden on the site, in structured data and in the API) ----
    'contact_email'         => '',
    'contact_ads_email'     => '',
    'contact_general_email' => '',
    'contact_phone'         => '',
    'contact_address'       => '',
    'contact_timings'       => '',
    'editorial_email'       => '',

    // ---- Colours ---------------------------------------------------------
    'brand_color'    => '#1f4b99',   // links, buttons, tags
    'button_color'   => '#1f4b99',
    'icon_color'     => '#1f4b99',
    'menu_bar_color' => '#1f4b99',   // main navigation strip
    'footer_color'   => '#111316',   // footer background
    'heading_color'  => '#111316',   // headlines and section headings

    // ---- Logo & icons (paths under /assets/) ------------------------------
    'logo'          => '',                        // empty = text wordmark of the site name
    'logo_png'      => '',
    'logo_light'    => '',
    'favicon'       => 'img/favicon-192.png',     // neutral icon until one is uploaded
    'favicon_32'    => 'img/favicon-32.png',
    'favicon_512'   => 'img/favicon-512.png',
    'apple_touch'   => 'img/apple-touch-icon.png',
    'og_image'      => 'img/og-cover.jpg',        // neutral share image until one is uploaded

    // ---- Social (empty = icon hidden) -------------------------------------
    'social_facebook'  => '',
    'social_x'         => '',
    'social_instagram' => '',
    'social_youtube'   => '',
    'social_whatsapp'  => '',
];
