<?php

declare(strict_types=1);

/**
 * ONE PLACE for everything about this portal's identity.
 *
 * Edit this file to change the portal's name, domain, contact details, editor / PRGI
 * information, colours, logo and favicon. Every page, the admin panel, the API, the
 * manifest, e-mail text, structured data (SEO) read from here.
 *
 *   - Admin → Settings can still override a value for this site without touching code;
 *     leave a field blank there and the value below is used.
 *   - Image paths are relative to /assets/ . Replace the files in assets/img/ (same
 *     names) to change the logo / favicons, or upload new ones in Admin → Settings.
 *   - Social links stay empty until you add them — an empty value hides that icon.
 *
 * Static files that cannot run PHP (.htaccess canonical host, robots.txt sitemap URLs)
 * must be edited by hand if the domain ever changes.
 */
return [
    // ---- Identity --------------------------------------------------------
    'site_name'     => 'Blue Tick News',
    'site_name_hi'  => 'ब्लू टिक न्यूज़',
    'domain'        => 'blueticknews.com',             // no scheme, no www
    'site_tagline'  => 'Independent Journalism | Trusted Information | Stronger Public Voice',
    'site_lang'     => 'en',
    'footer_about'  => '{{site_name}} is an independent digital news platform committed to delivering accurate, impartial, credible, and responsible journalism — covering national and international news, investigative journalism, current affairs, and public interest issues.',
    'default_meta_desc' => 'BlueTick News — an independent digital news platform delivering accurate, impartial, credible, and responsible journalism from across India and around the world.',

    // ---- Publisher / legal ----------------------------------------------
    'editor_name'   => '',                 // chief editor's name goes here; empty = hidden on the site
    'prgi_reg_no'   => '',                 // Blue Tick News's own number goes here; empty = hidden on the site

    // ---- Contact ---------------------------------------------------------
    'contact_email'         => 'blueticknewslive@gmail.com',   // editorial / news tips
    'contact_ads_email'     => 'blueticknewslive@gmail.com',   // advertising
    'contact_general_email' => 'blueticknewslive@gmail.com',   // general enquiries
    'contact_phone'         => '+91 9837484584',   // empty = hidden everywhere (footer, contact page, schema, API)
    'contact_address'       => '1/72, 7th Floor, Oshiwara, Andheri West, Mumbai – 400053, Maharashtra, India',   // empty = hidden everywhere
    'contact_timings'       => '',   // empty = hidden on the contact page
    'editorial_email'       => 'blueticknewslive@gmail.com',   // questions about site content

    // ---- Colours (from the logo) ----------------------------------------
    'brand_color'   => '#1a3e8c',   // logo navy blue — links, buttons, tags
    'button_color'  => '#1a3e8c',
    'icon_color'    => '#1a73e8',   // logo checkmark blue — icons, accents
    'menu_bar_color' => '#1a3e8c',  // logo navy blue — main navigation strip
    'footer_color'   => '#111316',  // near-black — footer background
    'heading_color'  => '#111316',  // near-black — news titles & section headings (light theme)

    // ---- Logo & icons (paths under /assets/) ------------------------------
    'logo'          => 'img/logo.png',           // header, menu, login (light background)
    'logo_png'      => 'img/logo.png',           // structured data / e-mail
    'logo_light'    => 'img/logo-light.png',     // footer / dark background
    'favicon'       => 'img/favicon-192.png',    // browser tab + PWA icon
    'apple_touch'   => 'img/apple-touch-icon.png',
    'og_image'      => 'img/og-cover.jpg',       // default share image (1200x630)

    // ---- Social (leave empty to hide) -----------------------------------
    'social_facebook'  => 'https://www.facebook.com/share/p/19e6JbQdDg/',
    'social_x'         => '',   // not provided — empty hides the icon rather than showing an unrelated account
    'social_instagram' => '',   // not provided — empty hides the icon rather than showing an unrelated account
    'social_youtube'   => 'https://www.youtube.com/@blueticknews',
    'social_whatsapp'  => 'https://wa.me/919837484584',
];
