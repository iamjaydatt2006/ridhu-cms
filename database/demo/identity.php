<?php

declare(strict_types=1);

/**
 * DEMO IDENTITY: the "Blue Tick News" sample website that ships with Ridhu CMS.
 *
 * Not CMS configuration. App\Settings applies these values as defaults only when the install profile is not
 * "clean" (demo installs, and installations made before install profiles existed), so such sites keep looking
 * exactly as before. A clean install never reads this file. Values saved in Admin → Settings always win.
 * Image paths are under /assets/ (assets/demo/ holds the demo artwork).
 */
return [
    // ---- Identity --------------------------------------------------------
    'site_name'     => 'Blue Tick News',
    'site_name_hi'  => 'ब्लू टिक न्यूज़',
    'domain'        => 'blueticknews.com',             // no scheme, no www
    'site_tagline'  => 'Independent Journalism | Trusted Information | Stronger Public Voice',
    'site_lang'     => 'en',
    'site_short_name' => 'BlueTick',
    'org_type'      => 'NewsMediaOrganization',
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
    'logo'          => 'demo/logo.png',           // header, menu, login (light background)
    'logo_png'      => 'demo/logo.png',           // structured data / e-mail
    'logo_light'    => 'demo/logo-light.png',     // footer / dark background
    'favicon'       => 'demo/favicon-192.png',
    'favicon_32'    => 'demo/favicon-32.png',
    'favicon_512'   => 'demo/favicon-512.png',    // browser tab + PWA icon
    'apple_touch'   => 'demo/apple-touch-icon.png',
    'og_image'      => 'demo/og-cover.jpg',       // default share image (1200x630)

    // ---- Social (leave empty to hide) -----------------------------------
    'social_facebook'  => 'https://www.facebook.com/share/p/19e6JbQdDg/',
    'social_x'         => '',   // not provided — empty hides the icon rather than showing an unrelated account
    'social_instagram' => '',   // not provided — empty hides the icon rather than showing an unrelated account
    'social_youtube'   => 'https://www.youtube.com/@blueticknews',
    'social_whatsapp'  => 'https://wa.me/919837484584',
];
