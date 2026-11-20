# Integrations & Monetization

**Admin → System → Integrations & Monetization** (`admin/integrations.php`, admins only). Everything here is stored in
the database; no ID is written into a template. Public pages get it through one engine,
`src/Integrations/Render.php`, called by `includes/partials/header.php` (`head()`, `bodyOpen()`) and `footer.php`
(`bodyClose()`); ads go through `ad_slot()` / `ad_block()` (`Render::ad()`). Admin pages, sign-in, the installer and
the API never include those templates, so nothing third-party runs there.

| Tab | What it does |
|---|---|
| Overview | status of each integration, last change and who made it, quick on / off, **Test configuration** |
| Google AdSense | Publisher ID (`ca-pub-` + 16 digits), the official loader once in `<head>` (Auto ads) or only on pages with a unit, `google-adsense-account` meta tag, behaviour before consent, account status (your note), **ads.txt** |
| Google Analytics | GA4 Measurement ID (`G-…`), one gtag.js with one `config` per ID (one page view per load), optional Google Ads tag (`AW-…`), consent basic / advanced, Measurement Protocol secret (server only, never logged) |
| Google Tag Manager | Container ID (`GTM-…`), script in `<head>`, `<noscript>` right after `<body>`, initial dataLayer values pushed without replacing the dataLayer, consent basic / advanced |
| Search Console & verification | Google, Bing, Meta, Pinterest, Yandex codes (the code or the whole `<meta>` tag), your own status record, verification files (`google….html`, `BingSiteAuth.xml`, `pinterest-….html`, `yandex_….html`) |
| Advertising | global switch, ad label, categories without ads, automatic in-article ads (first gap after paragraph N, then every M, at most K, minimum words); placement overview. Ads themselves: **Ads** page |
| Header / Body / Footer code | custom code for `<head>`, right after `<body>`, right before `</body>`: pages, stories, categories, devices, consent category, script loading, priority, versioned |
| Verification & meta tags | every meta tag integrations add, with duplicates flagged |
| Cookie consent | banner (Accept all / Reject optional / Customize), Google Consent Mode v2, 180-day choice, “Cookie preferences” in the footer, consent version (raise to ask again) |
| Advanced | emergency switch, not on previews / error pages, Content-Security-Policy hosts |
| Activity logs | who changed what, before and after (secrets removed), restore |

## Data

- Settings table (`int_*` keys; earlier keys kept: `ga_measurement_id`, `google_ads_id`, `ga_api_secret`,
  `google_site_verification`, `bing_site_verification`, `facebook_domain_verification`).
- `integration_snippets`: custom code (code is stored exactly as entered), targeting, `version`, `created_by`, `updated_by`.
- `integration_log`: `area`, `ref_id`, `action` (created, updated, enabled, disabled, deleted, restored), `summary`,
  `before_json`, `after_json`, `user_id`, `ip`. Restore of custom code and ads puts them back **switched off**.
- `advertisements` + `ad_type` (image, adsense, html, script, iframe), `ad_client`, `ad_slot`, `ad_format`, `devices`,
  `priority`, `min_height` (reserved height against layout shift), `session_cap`, `updated_at`.
- `articles.ads_off`: “No ads on this story” in the editor (no ads and no AdSense code at all on that story).

Migration `integrations_v1` (`src/Integrations/Schema.php`), same path for fresh installs and upgrades, nothing is
dropped. A site that already had a Measurement ID keeps Analytics on.

## Rules the engine follows

- Each library once per page: AdSense loader, gtag.js, gtm.js. A copy pasted again in custom code or ad code is removed
  from that output (the rest of the code stays).
- Device targeting by screen width (`matchMedia` / CSS), never by user agent: phones < 768px, tablets 768–1023px,
  desktops ≥ 1024px. Code for some devices or waiting for consent is printed inside an inert `<template data-rt-run>`
  and run by `assets/js/integrations.js` (scripts in order; external scripts without async/defer are waited for).
- With the banner on: Consent Mode defaults (all denied except security) are set before any Google tag; GA4 / GTM load
  after consent (basic) or at once with denied defaults (advanced); the Google Ads tag after advertising consent;
  AdSense non-personalised until consent, or not at all (“wait”). Withdrawing a consent reloads the page.
- In-article ads only between two **top-level** paragraphs: never inside headings, lists, tables, quotes, figures or
  embeds. Only image and AdSense ads repeat.
- Head code with body elements (`<div>`, `<img>`, `<iframe>`, `<noscript><iframe>`) is refused: it would end `<head>`
  early and push the SEO tags into `<body>`. Unbalanced `<script>`, invalid JSON-LD, `<html>/<head>/<body>` and PHP are
  refused. Active code with `<script>` or `<iframe>` needs “I trust this code”.
- Content-Security-Policy: the CMS's base policy everywhere; public pages add AdSense / Tag Manager hosts while they are
  on, the https:// script and frame hosts of active custom code and ad code (Advanced, on by default) and hosts listed in
  Advanced. Admin pages keep the base policy.
- `/ads.txt` is served from the saved text (`ads-txt.php`); a physical `ads.txt` in the web root wins (the admin page
  shows it and can import it). “Add the AdSense line” appends one line and never changes others; saving an ads.txt that
  removes existing lines asks first.

## What it cannot know

Search Console verification, AdSense site approval and Analytics data are decided in Google's products. **Test
configuration** reports what the website sends (fetching the homepage, the newest story and `/ads.txt`), not what Google
accepted. For EEA / UK / Swiss visitors Google requires a Google-certified consent platform for AdSense (for example
AdSense → Privacy & messaging); the built-in banner is not certified. The AMP web-story pages keep their own
`amp-analytics` tag (custom code cannot run in AMP).

## Tests

`php tools/integrations-test.php --yes --base=http://127.0.0.1:8099` (111 checks: IDs, placement, duplicates, consent
gating, targeting, devices, in-article rules, ads.txt, verification files, kill switch, log, secrets, restore, access
control and CSRF over HTTP). It restores every setting and removes what it created.
