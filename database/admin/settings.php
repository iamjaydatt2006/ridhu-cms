<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Settings;

Auth::requireRole('admin');

/**
 * Validate and store an uploaded brand image (logo / favicon / share image).
 * Accepts PNG/JPG/WebP/GIF (type from the file header, confirmed by finfo, at most 4096 px a side) and ICO
 * (magic bytes). SVG is refused. Saves into assets/uploads under a random name.
 *
 * @return array{ok:bool,url:?string,error?:string}  url is null when no file was
 *         submitted — callers then leave the existing setting untouched.
 */
function store_brand_image(string $field, int $maxKb = 1024): array
{
    if (!isset($_FILES[$field]) || (int) ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'url' => null];
    }
    $f = $_FILES[$field];
    if ((int) $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        return ['ok' => false, 'url' => null, 'error' => 'upload failed.'];
    }
    if ((int) $f['size'] > $maxKb * 1024) {
        return ['ok' => false, 'url' => null, 'error' => "image too large (max {$maxKb} KB)."];
    }

    // The type comes from the bytes (header read only, nothing is decoded); SVG is not accepted because it can carry script.
    $map   = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp', IMAGETYPE_ICO => 'ico'];
    $info  = @getimagesize($f['tmp_name']);
    $ext   = null;
    if ($info !== false && isset($map[$info[2]])) {
        $ext = $map[$info[2]];
    } elseif (str_starts_with((string) @file_get_contents($f['tmp_name'], false, null, 0, 4), "\x00\x00\x01\x00")) {
        $ext = 'ico';
    }
    if ($ext === null) {
        return ['ok' => false, 'url' => null, 'error' => 'unsupported type (use PNG, JPG, WebP, GIF or ICO — SVG is not allowed for security).'];
    }
    // the content sniffer must agree (a file with an image header but other content is refused)
    $mime = function_exists('finfo_open') ? (string) finfo_file(finfo_open(FILEINFO_MIME_TYPE), $f['tmp_name']) : '';
    $want = ['jpg' => ['image/jpeg'], 'png' => ['image/png'], 'gif' => ['image/gif'], 'webp' => ['image/webp'], 'ico' => ['image/vnd.microsoft.icon', 'image/x-icon']][$ext];
    if ($mime !== '' && $mime !== 'application/octet-stream' && !in_array($mime, $want, true)) {
        return ['ok' => false, 'url' => null, 'error' => 'the file content does not match its image type.'];
    }
    if ($info !== false && ((int) $info[0] < 1 || (int) $info[1] < 1 || (int) $info[0] > 4096 || (int) $info[1] > 4096)) {
        return ['ok' => false, 'url' => null, 'error' => 'image dimensions must be between 1 and 4096 pixels.'];
    }

    $dir = APP_ROOT . '/assets/uploads';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['ok' => false, 'url' => null, 'error' => 'uploads folder is not writable.'];
    }
    $name = 'brand_' . bin2hex(random_bytes(8)) . '.' . $ext;
    $dest = $dir . '/' . $name;

    if (!@move_uploaded_file($f['tmp_name'], $dest)) {
        return ['ok' => false, 'url' => null, 'error' => 'could not save the image.'];
    }

    return ['ok' => true, 'url' => '/assets/uploads/' . $name];
}

/**
 * group => [ key => [label, type, hint?, attributes?] ]
 * Types: text, textarea, email, tel, url, number, number0, checkbox, color, image, siteicon, country, logo, select:v=Label|…
 * Attributes: maxlength, placeholder, autocomplete, inputmode, full (spans both columns).
 */
$fields = [
    'General Website Settings' => [
        'site_name'         => ['Site name', 'text', 'Shown in the header, page titles and emails.', ['maxlength' => 120]],
        'site_tagline'      => ['Tagline', 'text', '', ['maxlength' => 160]],
        'site_lang'         => ['Site language code', 'text', 'ISO 639 code, e.g. en or hi.', ['maxlength' => 3]],
        'footer_about'      => ['Footer "about" text', 'textarea'],
    ],
    'Organization Information' => [
        'seo_publisher_name'   => ['Organization name', 'text', 'The publisher name in search results and structured data. Blank = the site name.', ['maxlength' => 120, 'autocomplete' => 'organization', 'placeholder' => App\Seo::siteName()]],
        'site_legal_name'      => ['Legal name (optional)', 'text', 'The registered company, trust or society name, if it differs from the organization name.', ['maxlength' => 160]],
        'site_url'             => ['Website URL', 'url', 'Canonical address without a trailing slash, e.g. https://www.example.com. Blank = the address in config.', ['maxlength' => 200, 'placeholder' => (string) config('app.base_url', '')]],
        'seo_org_type'         => ['Organization type', 'select:=Site default (' . App\SeoConfig::orgType() . ')|Organization=Organization (business, blog, institution)|NewsMediaOrganization=News publisher (NewsMediaOrganization)', 'The schema.org type of the publisher.'],
        'site_org_description' => ['Organization description', 'textarea', 'One or two sentences about the organization (structured data, up to 500 characters). Blank = the footer "about" text.', ['maxlength' => 500, 'full' => true]],
        'seo_publisher_logo'   => ['Organization logo', 'logo', 'The logo in structured data: at least 112 px wide, ideally 600×60. Blank = the header logo (Branding).', ['full' => true]],
    ],
    'Contact Information' => [
        'contact_general_email' => ['Contact email', 'email', 'General enquiries. Published as the organization email.', ['maxlength' => 160]],
        'contact_phone'         => ['Contact telephone', 'tel', 'Include the country code, e.g. +91 98765 43210. Separate several numbers with a comma; the first is published in structured data.', ['maxlength' => 120]],
        'contact_email'         => ['Editorial contact email', 'email', 'News tips and the editorial contact point in structured data; shown in the footer.', ['maxlength' => 160]],
        'editorial_email'       => ['Content queries email', 'email', 'Questions about published content (contact page).', ['maxlength' => 160]],
        'contact_ads_email'     => ['Advertising email', 'email', '', ['maxlength' => 160]],
        'contact_support'       => ['Customer support contact (optional)', 'text', 'An email address, a phone number or an https:// support page.', ['maxlength' => 200]],
        'contact_timings'       => ['Office timings (contact page)', 'text', '', ['maxlength' => 160]],
        'editor_name'           => ['Editor name', 'text', 'Shown in the footer and on the contact page.', ['maxlength' => 120]],
        'prgi_reg_no'           => ['PRGI registration number', 'text', '', ['maxlength' => 60]],
    ],
    'Organization Address' => [
        'contact_street'      => ['Street address', 'text', 'Building, street and area, e.g. Chh. N-6, CIDCO.', ['maxlength' => 200, 'autocomplete' => 'street-address', 'full' => true]],
        'contact_locality'    => ['City / Locality', 'text', 'e.g. Chhatrapati Sambhajinagar', ['maxlength' => 100, 'autocomplete' => 'address-level2']],
        'contact_region'      => ['State / Region', 'text', 'e.g. Maharashtra', ['maxlength' => 100, 'autocomplete' => 'address-level1']],
        'contact_postal_code' => ['Postal code / ZIP code', 'text', 'Checked against the country\'s format (India: 6-digit PIN code).', ['maxlength' => 12, 'autocomplete' => 'postal-code']],
        'contact_country'     => ['Country', 'country', 'Stored as an ISO 3166-1 code (e.g. IN).', ['autocomplete' => 'country']],
        'contact_address'     => ['Address as shown to readers (optional)', 'text', 'One line for the footer and the contact page. Blank = built from the fields above.', ['maxlength' => 300, 'full' => true]],
        'contact_map_url'     => ['Google Maps link (optional)', 'url', 'https://maps.app.goo.gl/… or https://www.google.com/maps/…; blank = no map link.', ['maxlength' => 500, 'full' => true]],
    ],
    'Social Media Profiles' => [
        'social_facebook'  => ['Facebook URL', 'url'],
        'social_x'         => ['X (Twitter) URL', 'url'],
        'social_instagram' => ['Instagram URL', 'url'],
        'social_youtube'   => ['YouTube URL', 'url'],
        'social_whatsapp'  => ['WhatsApp URL', 'url'],
        'social_telegram'  => ['Telegram URL', 'url'],
        'social_linkedin'  => ['LinkedIn URL', 'url'],
    ],
    'SEO & Structured Data' => [
        'default_meta_desc' => ['Default meta description', 'textarea', 'Used on pages without their own description.'],
    ],
    'Branding' => [   // header, menu, footer, fonts and layout: Admin → Appearance
        // five independent colours (App\Theme): each one only changes its own elements
        'brand_color'      => [App\Theme::KEYS['brand_color'][1], 'color'],
        'button_color'     => [App\Theme::KEYS['button_color'][1], 'color'],
        'icon_color'       => [App\Theme::KEYS['icon_color'][1], 'color'],
        'footer_color'     => [App\Theme::KEYS['footer_color'][1], 'color'],
        'heading_color'    => [App\Theme::KEYS['heading_color'][1], 'color'],
        'brand_logo'       => ['Logo — header, menu & login (PNG / SVG / WebP, transparent background)', 'image'],
        'brand_logo_light' => ['Logo for dark backgrounds — footer (white version)', 'image'],
        'brand_favicon'    => ['Website icon — square, 512×512 (all favicons and app icons are made from it)', 'siteicon'],
        'app_playstore_url' => ['Android app — Google Play link (adds a Play Store button on /app)', 'text'],
        'og_default_image' => ['Default share image — OpenGraph (PNG / JPG, ~1200×630)', 'image'],
    ],
    'Branding & Credits' => [   // the footer credit (shown when Appearance → Footer → credit is on) and the CMS name in the admin
        'credit_text'      => ['Developed By Text', 'text', 'Plain text, up to 80 characters. Blank = “' . App\Cms::CREDIT_DEFAULTS['credit_text'] . '”.', ['maxlength' => 80, 'placeholder' => App\Cms::CREDIT_DEFAULTS['credit_text']]],
        'credit_name'      => ['Developer Name', 'text', 'Plain text, up to 80 characters. Blank = “' . App\Cms::CREDIT_DEFAULTS['credit_name'] . '”.', ['maxlength' => 80, 'placeholder' => App\Cms::CREDIT_DEFAULTS['credit_name']]],
        'credit_cms_name' => ['CMS Name', 'text', 'Shown after the credit, on the admin sign-in page and in the admin. Blank = “' . (string) (config('cms.name', '') ?: App\Cms::CREDIT_DEFAULTS['credit_cms_name']) . '”.', ['maxlength' => 80, 'placeholder' => (string) (config('cms.name', '') ?: App\Cms::CREDIT_DEFAULTS['credit_cms_name'])]],
    ],
    'Content' => [
        'posts_per_page'      => ['Posts per page (listings)', 'number'],
        'archive_articles_per_page'   => ['All Articles (/article/): articles per page (4–60, default 12)', 'number'],
        'archive_categories_per_page' => ['Categories directory (/category/): categories per page (4–60, default 12)', 'number'],
        'archive_tags_per_page'       => ['Tags directory (/tag/): tags per page (4–60, default 24)', 'number'],
        'archive_category_order'      => ['Categories directory order: active, name, count or position', 'text'],
    ],
    'Comments' => [
        'comments_enabled'    => ['Comments on (turn off to hide the section and stop new comments)', 'checkbox'],
        'comments_guests'     => ['Let visitors comment without signing in', 'checkbox'],
        'comments_moderation' => ['Hold new comments for approval', 'checkbox'],
        'comments_replies'    => ['Allow replies to comments', 'checkbox'],
        'comments_max_depth'  => ['Deepest reply level (1–8)', 'number'],
        'comments_likes'      => ['Allow likes on comments', 'checkbox'],
        'comments_reports'    => ['Allow readers to report comments', 'checkbox'],
        'comments_report_threshold' => ['Hide a comment for review after this many open reports (0 = never)', 'number0'],
        'comments_sort'       => ['Default order', 'select:newest=Newest first|oldest=Oldest first|liked=Most liked'],
        'comments_per_page'   => ['Comments per page (1–50)', 'number'],
        'comments_replies_per_thread' => ['Replies shown per thread before "View more replies" (1–50)', 'number'],
        'comments_min_len'    => ['Shortest comment (characters)', 'number'],
        'comments_max_len'    => ['Longest comment (characters)', 'number'],
        'comments_max_links'  => ['Most links allowed in one comment (more = held for review; 0 = none)', 'number0'],
        'comments_rate_limit' => ['Most comments one person can post in 10 minutes', 'number'],
        'comments_allow_edit' => ['Let readers edit their own comments', 'checkbox'],
        'comments_edit_window' => ['Minutes a reader can edit after posting (0 = no limit)', 'number0'],
        'comments_allow_delete' => ['Let readers delete their own comments', 'checkbox'],
        'comments_blocked_words' => ['Blocked words or phrases, one per line. A comment containing one is marked as spam', 'textarea'],
    ],
    'Live TV' => [
        'youtube_api_key'    => ['YouTube Data API v3 key — required to pull the channel\'s videos', 'text'],
        'youtube_channel_id' => ['YouTube Channel — paste the channel URL, @handle or ID (UC…). Shows the channel\'s live stream + all videos on the Live TV page', 'text'],
        'youtube_max_videos' => ['How many channel videos to show on the Live TV page (1–50, default 24)', 'number'],
        'youtube_live_id'    => ['YouTube live/video ID (fallback when no Channel is set, and for the sidebar player)', 'text'],
    ],
    'Editions' => [
        'edition_en_url'     => ['English edition URL (blank = this site)', 'text'],
    ],
    'Tracking & Analytics' => [
        'indexnow_enabled' => ['IndexNow — tell Bing / Yandex the moment a new article is published (on / off)', 'checkbox'],
        'indexnow_key'     => ['IndexNow key — 8–128 letters, digits or dashes (blank = made automatically). It is served at /<key>.txt. Last ping: ' . (\App\Settings::raw('indexnow_last') ?: 'none yet'), 'text'],
    ],
];

// Preview of a brand image: the logo fields show nothing when no logo is set (the site then uses a text wordmark).
$imagePreview = static function (string $key) use (&$imageDefaults): string {
    return match ($key) {
        'brand_logo' => site_logo(), 'brand_logo_light' => site_logo(true),
        default => brand_asset($key, $imageDefaults[$key] ?? 'img/favicon-192.png'),
    };
};
// Bundled image each brand-image field falls back to (shown as its preview until one is uploaded).
$imageDefaults = [
    'brand_logo'       => 'img/logo.webp',
    'brand_logo_light' => 'img/logo-light.webp',
    'brand_favicon'    => 'img/favicon-192.png',
    'og_default_image' => 'img/og-cover.jpg',
];

// Website icon (App\SiteIcon): check, generate, regenerate or remove — answers JSON; the rest of the form is untouched.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_siteicon'])) {
    csrf_check();
    header('Content-Type: application/json; charset=utf-8');
    $act = (string) $_POST['_siteicon'];
    $opts = App\SiteIcon::options(['fit' => $_POST['fit'] ?? null, 'bg' => $_POST['bg'] ?? null, 'pad' => $_POST['pad'] ?? null]);
    $upload = static function (): array {
        $f = $_FILES['icon'] ?? null;
        if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
            $code = (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE);
            return [null, $code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE ? 'The file is larger than the server accepts.' : 'Choose an image file.'];
        }
        return [(string) $f['tmp_name'], (string) ($f['name'] ?? '')];
    };
    try {
        if ($act === 'check' || $act === 'generate') {
            [$tmp, $name] = $upload();
            if ($tmp === null) {
                echo json_encode(['ok' => false, 'errors' => [$name]]);
                exit;
            }
            $r = $act === 'check' ? App\SiteIcon::inspect($tmp) : App\SiteIcon::generate($tmp, $opts, $name);
        } elseif ($act === 'regenerate') {
            $r = App\SiteIcon::regenerate($opts);
        } elseif ($act === 'remove') {
            App\SiteIcon::remove();
            $r = ['ok' => true, 'errors' => [], 'warnings' => []];
        } else {
            $r = ['ok' => false, 'errors' => ['Unknown action.']];
        }
    } catch (Throwable $e) {
        error_log('[site-icon] ' . $e->getMessage());
        $r = ['ok' => false, 'errors' => ['The icons could not be generated; the current icons are unchanged.']];
    }
    echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Instant upload / remove of ONE brand image (the Branding tab's file pickers post here
// by fetch as soon as a file is chosen) — answers JSON, the rest of the form is untouched.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_instant'])) {
    csrf_check();
    header('Content-Type: application/json; charset=utf-8');
    $key = (string) $_POST['_instant'];
    $isImage = false;
    foreach ($fields as $keys) {
        $isImage = $isImage || (($keys[$key][1] ?? '') === 'image');
    }
    if (!$isImage) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Unknown image field.']);
        exit;
    }
    if (!empty($_POST['_remove'])) {
        Settings::set($key, '');
    } else {
        $res = store_brand_image($key);
        if (!$res['ok'] || $res['url'] === null) {
            echo json_encode(['ok' => false, 'error' => $res['error'] ?? 'No file received.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        Settings::set($key, $res['url']);
    }
    foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $f) {
        @unlink($f);
    }
    $now = (string) Settings::raw($key);
    echo json_encode(['ok' => true, 'url' => $imagePreview($key), 'custom' => $now !== '']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $pairs = [];
    $uploadMsgs = [];
    $errors = [];                                   // setting key => message, shown beside the field
    $old = [];                                      // the rejected input, shown again so it can be corrected
    $labels = [];
    foreach ($fields as $group => $keys) {
        foreach ($keys as $key => [$label, $type]) {
            $labels[$key] = $label;
            if ($type === 'checkbox') {
                $pairs[$key] = isset($_POST[$key]) ? '1' : '0';
            } elseif ($type === 'number') {
                $pairs[$key] = (string) max(1, (int) ($_POST[$key] ?? 1));
            } elseif ($type === 'number0') {
                $pairs[$key] = (string) max(0, (int) ($_POST[$key] ?? 0));
            } elseif (str_starts_with($type, 'select:')) {
                $allowed = array_map(static fn (string $o): string => explode('=', $o)[0], explode('|', substr($type, 7)));
                $v = (string) ($_POST[$key] ?? '');
                $pairs[$key] = in_array($v, $allowed, true) ? $v : $allowed[0];
            } elseif ($type === 'color') {
                // the HEX field is the value ('' = default); "same as primary" is stored explicitly as "primary"
                $v = trim((string) ($_POST[$key] ?? ''));
                if (in_array($key, App\Theme::CAN_FOLLOW, true) && !empty($_POST[$key . '_primary'])) {
                    $pairs[$key] = 'primary';
                } elseif ($v === '') {
                    $pairs[$key] = '';
                } elseif (($hex = App\Theme::hex(str_starts_with($v, '#') ? $v : '#' . $v)) !== '') {
                    $pairs[$key] = $hex;
                } else {
                    $errors[$key] = 'Enter a HEX colour such as #1a3e8c. The saved colour was kept.';
                    $old[$key] = $v;
                }
            } elseif ($type === 'siteicon') {
                continue;                               // managed by its own buttons (App\SiteIcon), never by Save
            } elseif ($type === 'image') {
                if (!empty($_POST['remove_' . $key])) {
                    $pairs[$key] = ''; // explicit remove -> revert to bundled default
                } else {
                    $res = store_brand_image($key);
                    if (!$res['ok']) {
                        $uploadMsgs[] = $label . ' — ' . ($res['error'] ?? 'upload failed.');
                    } elseif ($res['url'] !== null) {
                        $pairs[$key] = $res['url']; // new upload; otherwise leave existing value untouched
                    }
                }
            } else {
                $v = trim((string) ($_POST[$key] ?? ''));
                $max = (int) ($fields[$group][$key][3]['maxlength'] ?? 0);
                if ($type !== 'textarea') {
                    $v = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $v));   // one-line values: no line breaks or control characters
                }
                if ($max > 0 && mb_strlen($v) > $max) {
                    $errors[$key] = 'At most ' . $max . ' characters (this has ' . mb_strlen($v) . ').';
                    $old[$key] = $v;
                    continue;
                }
                $pairs[$key] = $v;
            }
        }
    }
    $fail = static function (string $key, string $msg) use (&$pairs, &$errors, &$old): void {
        $errors[$key] = $msg;
        $old[$key] = (string) ($pairs[$key] ?? $_POST[$key] ?? '');
        unset($pairs[$key]);                        // the saved value stays as it was
    };
    // Email addresses
    foreach (['contact_general_email', 'contact_email', 'editorial_email', 'contact_ads_email'] as $mk) {
        if (($pairs[$mk] ?? '') !== '' && filter_var($pairs[$mk], FILTER_VALIDATE_EMAIL) === false) {
            $fail($mk, 'Enter one email address, e.g. desk@example.com.');
        }
    }
    // Phone numbers: digits, spaces and + ( ) - . ; several separated by commas, each with at least 6 digits
    if (($pairs['contact_phone'] ?? '') !== '') {
        $bad = !preg_match('/^[0-9+()\-.\s,;\/]+$/', $pairs['contact_phone']);
        foreach (preg_split('/[,;\/]+/', $pairs['contact_phone']) ?: [] as $pn) {
            $bad = $bad || (trim($pn) !== '' && strlen((string) preg_replace('/\D+/', '', $pn)) < 6);
        }
        if ($bad) {
            $fail('contact_phone', 'Use digits, spaces and + ( ) - only, e.g. +91 98765 43210; separate several numbers with a comma.');
        }
    }
    if (($pairs['contact_support'] ?? '') !== '') {
        $s = $pairs['contact_support'];
        $ok = filter_var($s, FILTER_VALIDATE_EMAIL) !== false
            || (preg_match('#^https://[^\s"\'<>]+$#i', $s) && filter_var($s, FILTER_VALIDATE_URL) !== false)
            || (preg_match('/^[0-9+()\-.\s]+$/', $s) && strlen((string) preg_replace('/\D+/', '', $s)) >= 6);
        if (!$ok) {
            $fail('contact_support', 'Enter an email address, a phone number or a full https:// address.');
        }
    }
    // Organization logo: an uploaded image or an https:// address (same rule as SEO → Canonical)
    if (($pairs['seo_publisher_logo'] ?? '') !== '' && !preg_match('#^(/assets/[A-Za-z0-9._/-]+|https?://[^\s"<>]+)$#', $pairs['seo_publisher_logo'])) {
        $fail('seo_publisher_logo', 'Choose an image from the media library, upload one, or enter an https:// address.');
    }
    if (isset($pairs['site_lang']) && $pairs['site_lang'] !== '') {
        $pairs['site_lang'] = strtolower($pairs['site_lang']);
        if (!preg_match('/^[a-z]{2,3}$/', $pairs['site_lang'])) {
            $fail('site_lang', 'Use an ISO 639 language code such as en or hi.');
        }
    }
    // Organization address: Unicode text, country-specific postal codes, ISO 3166-1 country
    $addrIn = array_intersect_key($pairs, array_flip(App\Organization::ADDRESS_KEYS));
    [$addrClean, $addrErr] = App\Organization::validate($addrIn);
    $pairs = array_merge($pairs, $addrClean);
    foreach ($addrErr as $ak => $am) {
        $fail($ak, $am);
    }
    // Analytics ID: tidy it up and refuse anything that is not a Google tag ID.
    if (isset($pairs['ga_measurement_id'])) {
        $pairs['ga_measurement_id'] = strtoupper(preg_replace('/\s+/', '', $pairs['ga_measurement_id']));
        if ($pairs['ga_measurement_id'] !== '' && !preg_match('/^(G|GT|UA|AW)-[A-Z0-9-]{4,}$/', $pairs['ga_measurement_id'])) {
            $uploadMsgs[] = 'Google Analytics ID must look like G-XXXXXXXXXX — not saved.';
            unset($pairs['ga_measurement_id']);
        }
    }
    if (isset($pairs['indexnow_key'])) {
        $pairs['indexnow_key'] = preg_replace('/[^A-Za-z0-9\-]/', '', $pairs['indexnow_key']);
        if ($pairs['indexnow_key'] !== '' && !preg_match('/^[A-Za-z0-9\-]{8,128}$/', $pairs['indexnow_key'])) {
            $uploadMsgs[] = 'IndexNow key must be 8–128 letters, digits or dashes — not saved.';
            unset($pairs['indexnow_key']);
        }
    }
    if (isset($pairs['ga_api_secret'])) {
        $pairs['ga_api_secret'] = preg_replace('/[^A-Za-z0-9_\-]/', '', $pairs['ga_api_secret']);
    }
    // Social and map links are published as-is: only real https:// addresses are accepted.
    foreach (['social_facebook', 'social_x', 'social_instagram', 'social_youtube', 'social_whatsapp', 'social_telegram', 'social_linkedin', 'contact_map_url'] as $uk) {
        if (!isset($pairs[$uk]) || $pairs[$uk] === '') {
            continue;
        }
        $ok = preg_match('#^https://[^\s"\'<>]+$#i', $pairs[$uk]) && filter_var($pairs[$uk], FILTER_VALIDATE_URL) !== false;
        if ($ok && $uk === 'contact_map_url') {
            $ok = (bool) preg_match('#^https://(www\.)?(google\.[a-z.]+/maps|maps\.google\.[a-z.]+|maps\.app\.goo\.gl|goo\.gl/maps)#i', $pairs[$uk]);
        }
        if (!$ok) {
            $fail($uk, 'Enter a full https:// address' . ($uk === 'contact_map_url' ? ' on Google Maps (maps.app.goo.gl or google.com/maps)' : ', e.g. https://www.facebook.com/yourpage') . '.');
        }
    }
    // Reject a malformed Website URL so it can't break asset/link URLs site-wide (same rule as SEO → Canonical).
    if (isset($pairs['site_url']) && $pairs['site_url'] !== '') {
        $pairs['site_url'] = rtrim($pairs['site_url'], '/');
        if (!preg_match('#^https?://[a-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#i', $pairs['site_url']) || filter_var($pairs['site_url'], FILTER_VALIDATE_URL) === false) {
            $fail('site_url', 'Enter the address like https://www.example.com (no spaces or query string).');
        }
    }
    // Branding & Credits: plain text only (printed escaped anyway); markup is refused rather than silently changed
    foreach (['credit_text', 'credit_name', 'credit_cms_name'] as $ck) {
        if (($pairs[$ck] ?? '') !== '' && (strip_tags($pairs[$ck]) !== $pairs[$ck] || preg_match('/[<>]/', $pairs[$ck]))) {
            $fail($ck, 'Plain text only: no HTML tags or < > characters.');
        }
    }
    if (!empty($_POST['reset_colors'])) {          // "Reset all colours": every Branding colour back to its default
        foreach (array_keys(App\Theme::KEYS) as $ck) { $pairs[$ck] = ''; }
    }
    try {
        Settings::setMany($pairs);                 // upserts by primary key: one row per setting, never duplicated
    } catch (Throwable $e) {
        error_log('[settings] save failed: ' . $e->getMessage());
        $_SESSION['_settings_notice'] = ['danger', 'Settings could not be saved (database error). Nothing was changed; please try again.', []];
        $_SESSION['_settings_old'] = array_map('strval', array_intersect_key($_POST, $labels));
        redirect(base_url('admin/settings.php'));
    }
    App\Settings::flush();
    App\ErrorPages::writeStatic();   // the static 5xx pages carry the site name and logo
    foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $cf) {   // cached pages carry colours, logos and names
        if (!str_starts_with(basename($cf), 'api_rl_')) { @unlink($cf); }
    }
    // Every page builds its Organization structured data from these settings on each request; nothing else to rebuild.
    $notes = $uploadMsgs;
    foreach ($errors as $ek => $em) {
        $notes[] = ($labels[$ek] ?? $ek) . ': ' . $em;
    }
    $_SESSION['_settings_notice'] = $notes === []
        ? ['success', 'Settings saved. The website and its structured data use the new values now.', []]
        : ['warning', 'Settings saved, except the ' . (count($notes) === 1 ? 'field' : count($notes) . ' fields') . ' below. Those keep their previous value until corrected:', $notes];
    $_SESSION['_settings_errors'] = $errors;
    $_SESSION['_settings_old'] = $old;
    redirect(base_url('admin/settings.php') . ($errors !== [] ? '#set-' . array_key_first($errors) : ''));
}

[$noticeType, $noticeText, $noticeList] = $_SESSION['_settings_notice'] ?? [null, '', []];
$fieldErrors = (array) ($_SESSION['_settings_errors'] ?? []);
$oldInput = (array) ($_SESSION['_settings_old'] ?? []);
unset($_SESSION['_settings_notice'], $_SESSION['_settings_errors'], $_SESSION['_settings_old']);

$themeNow = App\Theme::resolve();
$adminTitle  = 'Site Settings';
$adminActive = 'settings';
require __DIR__ . '/includes/head.php';

?>
<div class="page-head">
  <div><h1>Site Settings</h1><p>Configuration &mdash; all values come from the database</p></div>
</div>

<?php if ($noticeType !== null): ?>
<div class="alert alert-<?= e($noticeType) ?>" role="<?= $noticeType === 'success' ? 'status' : 'alert' ?>"><?= e($noticeText) ?>
  <?php if ($noticeList !== []): ?><ul class="set-notes"><?php foreach ($noticeList as $n): ?><li><?= e($n) ?></li><?php endforeach; ?></ul><?php endif; ?>
</div>
<?php endif; ?>

<?php
$groupIntro = [
    'Organization Information' => 'Who publishes this website. These values build the Organization entity that every page shares in its structured data.',
    'Contact Information'      => 'Shown in the footer and on the contact page, and published as the organization\'s contact points.',
    'Organization Address'     => 'The postal address of the organization, published as its <code>PostalAddress</code>. Fields left empty are left out of the structured data.',
    'Branding & Credits'       => 'The credit line in the footer\'s bottom bar, for example “Developed by Jaydatt Khodave · Ridhu CMS”. Show or hide it in <a href="appearance.php">Appearance</a> → Footer. Empty fields use the defaults.',
    'SEO & Structured Data'    => 'Hostname, HTTPS, sitemaps and indexing are on the <a href="seo.php?tab=canonical">SEO</a> pages.',
];   // trusted HTML (written here, never from input)
?>
<form method="post" enctype="multipart/form-data" autocomplete="off" novalidate class="set-form" data-postal="<?= e((string) json_encode(App\Organization::postalHints(), JSON_UNESCAPED_UNICODE)) ?>">
  <?= csrf_field() ?>
  <nav class="set-toc" aria-label="Settings sections"><?php foreach (array_keys($fields) as $g): ?><a href="#<?= e(slugify($g)) ?>-settings"><?= e($g) ?></a><?php endforeach; ?></nav>
  <?php $pairedGroups = ['Organization Address']; foreach ($fields as $group => $keys): ?>
  <div class="panel" style="margin-bottom:20px" id="<?= e(slugify($group)) ?>-settings">
    <div class="panel-head"><h2 class="panel-title"><?= e($group) ?></h2><?php if ($group === 'Tracking & Analytics'): ?> <a href="integrations.php" style="margin-left:auto;font-size:var(--fs-sm);font-weight:600;color:var(--brand)">Analytics, AdSense, Tag Manager and verification: Integrations &amp; Monetization</a><?php endif; ?></div>
    <?php if (isset($groupIntro[$group])): ?><p class="hint set-intro"><?= $groupIntro[$group] ?></p><?php endif; ?>
    <?php /* groups whose fields belong together in pairs (city and state, PIN code and country) keep two columns */ ?>
    <div class="panel-body set-grid<?= in_array($group, $pairedGroups, true) ? ' set-grid--pairs' : '' ?>">
      <?php foreach ($keys as $key => [$label, $type]): $val = (string) (\App\Settings::raw($key) ?? ''); $bDef = brand($key);
        $hint = (string) ($fields[$group][$key][2] ?? ''); $at = (array) ($fields[$group][$key][3] ?? []);
        $fErr = (string) ($fieldErrors[$key] ?? ''); if ($fErr !== '' && array_key_exists($key, $oldInput)) { $val = (string) $oldInput[$key]; }
        $desc = trim(($fErr !== '' ? 'err-' . $key : '') . ' ' . ($hint !== '' ? 'hint-' . $key : ''));
        $aria = ($fErr !== '' ? ' aria-invalid="true"' : '') . ($desc !== '' ? ' aria-describedby="' . e($desc) . '"' : '');
        $notes = ($hint !== '' ? '<span class="hint" id="hint-' . e($key) . '">' . e($hint) . '</span>' : '') . '<span class="f-err" id="err-' . e($key) . '"' . ($fErr === '' ? ' hidden' : '') . '>' . e($fErr) . '</span>';
        // Comment options that were never saved show the value that is actually in effect, so saving this page cannot switch them off by accident.
        if ($val === '' && str_starts_with($key, 'comments_')) {
            $cmDefaults = ['comments_max_depth' => '3', 'comments_report_threshold' => '5', 'comments_per_page' => '10', 'comments_replies_per_thread' => '5', 'comments_min_len' => '2', 'comments_max_len' => '2000', 'comments_max_links' => '1', 'comments_rate_limit' => '5', 'comments_edit_window' => '30'];
            if ($type === 'checkbox' && \App\Settings::raw($key) === null) { $val = '1'; }
            elseif (isset($cmDefaults[$key])) { $val = $cmDefaults[$key]; }
        } ?>
        <?php if ($type === 'checkbox'): ?>
        <label class="set-full" style="display:flex;gap:8px;align-items:center;font-size:var(--fs-md);font-weight:600"><input type="checkbox" name="<?= e($key) ?>"<?= $val === '1' ? ' checked' : '' ?>> <?= e($label) ?></label>
        <?php elseif ($type === 'siteicon'): ?>
        <?php require __DIR__ . '/includes/site-icon-field.php'; ?>
        <?php elseif ($type === 'image'): ?>
        <div class="f-label set-full"><label for="set-<?= e($key) ?>"><?= e($label) ?></label>
          <span class="bimg" data-key="<?= e($key) ?>" style="display:flex;gap:16px;align-items:center;flex-wrap:wrap;margin-top:2px">
            <img class="bimg-prev" <?php $pv = $imagePreview($key); ?>src="<?= e($pv) ?>"<?= $pv === '' ? ' hidden' : '' ?> alt="<?= e($label) ?>" title="<?= e($label) ?>" style="max-height:46px;max-width:150px;background:<?= $key === 'brand_logo_light' ? 'var(--ink)' : '#f6f8fb' ?>;border:1px solid var(--bd,#e6e8ec);border-radius:0;padding:4px;object-fit:contain"><span class="bimg-none hint"<?= $pv !== '' ? ' hidden' : '' ?>>No logo yet: the site name is shown as text.</span>
            <input type="file" id="set-<?= e($key) ?>" name="<?= e($key) ?>" accept="image/png,image/jpeg,image/webp,image/gif,.ico" style="font:inherit;font-size:var(--fs-sm);font-weight:500">
            <button type="button" class="bimg-remove btn btn-ghost" style="<?= $val === '' ? 'display:none' : '' ?>"><i class="fa-solid fa-xmark" aria-hidden="true"></i>Remove (use default)</button>
            <span class="bimg-msg" role="status" style="font-size:var(--fs-xs);font-weight:600"><?= $val === '' ? '<span style="color:var(--muted);font-weight:500">default image</span>' : '' ?></span>
          </span>
        </div>
        <?php elseif ($type === 'color'):
            $cStored = App\Theme::stored($key); $cDef = App\Theme::defaultOf($key); $cRes = $themeNow[$key]['value'];
            $cFollow = $cStored === 'primary'; $cCan = in_array($key, App\Theme::CAN_FOLLOW, true); ?>
        <div class="clr-row" data-clr="<?= e($key) ?>" data-default="<?= e($cDef) ?>">
          <label class="f-label-above" for="set-<?= e($key) ?>"><?= e($label) ?> <span class="hint"><?= e(App\Theme::KEYS[$key][2]) ?></span></label>
          <div class="clr-ctl">
            <input type="color" class="clr-pick" value="<?= e($cRes) ?>" aria-label="<?= e($label) ?>: colour picker"<?= $cFollow ? ' disabled' : '' ?>>
            <input type="text" class="clr-hex" id="set-<?= e($key) ?>" name="<?= e($key) ?>" value="<?= e($cFollow ? '' : $cStored) ?>" placeholder="<?= e($cDef === 'primary' ? 'same as primary' : $cDef) ?>" maxlength="7" pattern="#?[0-9a-fA-F]{3}([0-9a-fA-F]{3})?" spellcheck="false" autocomplete="off" aria-describedby="note-<?= e($key) ?>"<?= $cFollow ? ' disabled' : '' ?>>
            <?php if ($cCan): ?><label class="check clr-follow"><input type="checkbox" name="<?= e($key) ?>_primary" value="1"<?= $cFollow ? ' checked' : '' ?>> Same as primary brand colour</label><?php endif; ?>
            <button type="button" class="btn ghost sm clr-reset"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Reset to default</button>
          </div>
          <p class="hint clr-note" id="note-<?= e($key) ?>" aria-live="polite"></p>
        </div>
        <?php elseif (str_starts_with($type, 'select:')): ?>
        <?php $opts = explode('|', substr($type, 7)); $first = explode('=', $opts[0], 2)[0]; ?>
        <label class="f-label<?= !empty($at['full']) ? ' set-full' : '' ?>" id="set-<?= e($key) ?>-wrap"><?= e($label) ?><select id="set-<?= e($key) ?>" name="<?= e($key) ?>"<?= $aria ?>>
          <?php foreach ($opts as $opt): [$ov, $ol] = explode('=', $opt, 2); ?>
          <option value="<?= e($ov) ?>"<?= ($val !== '' ? $val : $first) === $ov ? ' selected' : '' ?>><?= e($ol) ?></option>
          <?php endforeach; ?>
        </select><?= $notes ?></label>
        <?php elseif ($type === 'country'): $cur = strtoupper($val); $cList = App\Organization::countries(); ?>
        <label class="f-label"><?= e($label) ?><select id="set-<?= e($key) ?>" name="<?= e($key) ?>" autocomplete="<?= e((string) ($at['autocomplete'] ?? 'off')) ?>"<?= $aria ?>>
          <option value="">Not set</option>
          <?php if ($cur !== '' && !isset($cList[$cur])): ?><option value="<?= e($cur) ?>" selected><?= e($cur) ?> (unknown code)</option><?php endif; ?>
          <?php foreach ($cList as $cc => $cn): ?><option value="<?= e($cc) ?>"<?= $cur === $cc ? ' selected' : '' ?>><?= e($cn) ?> (<?= e($cc) ?>)</option><?php endforeach; ?>
        </select><?= $notes ?></label>
        <?php elseif ($type === 'logo'): ?>
        <div class="f-label set-full"><label for="set-<?= e($key) ?>"><?= e($label) ?></label>
          <div class="set-logo">
            <div id="set-<?= e($key) ?>-prev" class="media-prev media-thumb ap-img-prev"></div>
            <div class="btn-group" style="flex-wrap:nowrap;flex:1 1 260px;min-width:0"><input id="set-<?= e($key) ?>" name="<?= e($key) ?>" value="<?= e($val) ?>" maxlength="500" placeholder="Header logo" data-preview="#set-<?= e($key) ?>-prev" style="flex:1;min-width:0"<?= $aria ?>>
              <button type="button" class="btn ghost media-pick-btn" data-target="#set-<?= e($key) ?>" aria-label="Choose the organization logo from the media library"><i class="fa-solid fa-images" aria-hidden="true"></i></button>
              <button type="button" class="btn ghost media-upload-btn" data-target="#set-<?= e($key) ?>" aria-label="Upload an organization logo"><i class="fa-solid fa-upload" aria-hidden="true"></i></button></div>
          </div><?= $notes ?></div>
        <?php elseif ($type === 'textarea'): ?>
        <label class="f-label set-full"><?= e($label) ?><textarea id="set-<?= e($key) ?>" name="<?= e($key) ?>" rows="3" placeholder="<?= e($bDef) ?>" style="resize:vertical"<?= isset($at['maxlength']) ? ' maxlength="' . (int) $at['maxlength'] . '"' : '' ?><?= $aria ?>><?= e($val) ?></textarea><?= $notes ?></label>
        <?php else:
            $itype = match ($type) { 'number', 'number0' => 'number', 'password' => 'password', 'email' => 'email', 'tel' => 'tel', 'url' => 'url', default => 'text' };
            $ph = (string) ($at['placeholder'] ?? ($bDef !== '' ? $bDef . '  (default from config/brand.php)' : '')); ?>
        <label class="f-label<?= !empty($at['full']) ? ' set-full' : '' ?>"><?= e($label) ?><input type="<?= $itype ?>" id="set-<?= e($key) ?>" name="<?= e($key) ?>" value="<?= e($val) ?>" placeholder="<?= e($ph) ?>"<?= isset($at['maxlength']) ? ' maxlength="' . (int) $at['maxlength'] . '"' : '' ?><?= isset($at['autocomplete']) ? ' autocomplete="' . e($at['autocomplete']) . '"' : ($type === 'password' ? ' autocomplete="off"' : '') ?><?= $type === 'tel' ? ' inputmode="tel"' : '' ?><?= $aria ?>><?= $notes ?></label>
        <?php endif; ?>
      <?php endforeach; ?>
    </div>
    <?php if ($group === 'SEO & Structured Data'): $orgNode = App\Seo::organization(); $home = App\Seo::origin() . '/'; ?>
    <div class="panel-body set-ld">
      <h3 class="sub-h">Organization structured data</h3>
      <p class="hint">What every page publishes now, built from the saved settings above (one entity, <code><?= e((string) $orgNode['@id']) ?></code>). Save to update it.</p>
      <pre class="set-ld-code" tabindex="0" aria-label="Organization JSON-LD"><code><?= e((string) json_encode($orgNode, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?></code></pre>
      <p class="set-ld-links"><a class="btn ghost sm" href="https://search.google.com/test/rich-results?url=<?= e(rawurlencode($home)) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>Rich Results Test<span class="sr-only"> (opens in a new tab)</span></a>
        <a class="btn ghost sm" href="https://validator.schema.org/#url=<?= e(rawurlencode($home)) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>Schema.org Validator<span class="sr-only"> (opens in a new tab)</span></a></p>
    </div>
    <?php endif; ?>
    <?php if ($group === 'Branding'): $apFoot = App\Theme::hex(App\Settings::raw('ap_footer_bg') ?? ''); ?>
    <div class="panel-body clr-preview-wrap">
      <h3 class="sub-h">Preview</h3>
      <p class="hint">Updates as you change a colour. Nothing is applied to the website until you save.</p>
      <div class="clr-preview" id="clrPreview" aria-label="Colour preview">
        <div class="cp-body">
          <span class="cp-kicker">Politics</span>
          <p class="cp-title">Heading and news title colour</p>
          <p class="cp-text">Body text with <a href="#clrPreview" tabindex="-1">a link in the primary brand colour</a> and a <span class="cp-tag">#tag</span>.</p>
          <div class="cp-row">
            <span class="cp-btn">Subscribe</span><span class="cp-btn is-hover">Hover</span><span class="cp-btn-outline">Load more</span>
            <span class="cp-icons" role="img" aria-label="Icon colour sample"><i class="fa-solid fa-envelope" aria-hidden="true"></i><i class="fa-solid fa-phone" aria-hidden="true"></i><i class="fa-solid fa-share-nodes" aria-hidden="true"></i><i class="fa-solid fa-location-dot" aria-hidden="true"></i></span>
          </div>
        </div>
        <div class="cp-footer">Footer text on the footer colour <span class="cp-footer-strong">Footer link</span></div>
      </div>
      <?php if ($apFoot !== ''): ?><p class="hint">Appearance → Footer sets the footer background (<?= e($apFoot) ?>); it takes precedence over the Footer colour here.</p><?php endif; ?>
      <div class="form-actions"><button class="btn ghost sm" type="submit" name="reset_colors" value="1" data-confirm="Reset all five Branding colours to their defaults? Other settings are saved as they are in the form."><i class="fa-solid fa-rotate-left" aria-hidden="true"></i>Reset all colours to default</button></div>
    </div>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
  <button class="btn" type="submit" style="padding:12px 32px"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save Settings</button>
</form>

<script>
/* Inline validation: each field's problem is shown beside it (the server checks everything again on save). */
(function () {
  var form = document.querySelector('form.set-form');
  if (!form) return;
  var postal = {};
  try { postal = JSON.parse(form.getAttribute('data-postal') || '{}'); } catch (e) { postal = {}; }
  var country = document.getElementById('set-contact_country'), pin = document.getElementById('set-contact_postal_code');
  var names = { email: 'Enter one email address, e.g. desk@example.com.', url: 'Enter a full https:// address.' };
  function postalMsg() {
    if (!pin) return '';
    var v = pin.value.trim().toUpperCase(), cc = country ? country.value : '';
    if (v === '') return '';
    var rule = postal[cc];
    if (cc === 'IN') v = v.replace(/ /g, '');
    var ok = rule ? new RegExp('^' + rule[0] + '$').test(v) : /^[A-Z0-9][A-Z0-9 -]{0,10}[A-Z0-9]$/.test(v);
    return ok ? '' : 'Not a valid postal code: ' + (rule ? rule[1] : 'use 2-12 letters, digits, spaces or dashes') + '.';
  }
  function check(el) {
    var err = document.getElementById('err-' + el.name);
    if (!err) return true;
    if (el === pin) el.setCustomValidity(postalMsg());
    var msg = '';
    if (!el.validity.valid) {
      msg = el.validity.customError ? el.validationMessage : (names[el.type] && (el.validity.typeMismatch || el.validity.patternMismatch) ? names[el.type] : el.validationMessage);
    } else if (el.type === 'url' && el.value.trim() !== '' && !/^https:\/\//i.test(el.value.trim()) && el.name !== 'site_url') {
      msg = names.url;
    }
    err.textContent = msg; err.hidden = msg === '';
    if (msg) { el.setAttribute('aria-invalid', 'true'); } else { el.removeAttribute('aria-invalid'); }
    return msg === '';
  }
  var els = form.querySelectorAll('.set-grid input[id^="set-"]:not([type=file]):not([type=color]), .set-grid select[id^="set-"], .set-grid textarea[id^="set-"]');
  els.forEach(function (el) {
    el.addEventListener('change', function () { check(el); });
    el.addEventListener('blur', function () { if (el.value !== '' || el.hasAttribute('aria-invalid')) check(el); });
  });
  if (country && pin) country.addEventListener('change', function () { if (pin.value.trim() !== '') check(pin); });
  form.addEventListener('submit', function (ev) {
    var first = null;
    els.forEach(function (el) { if (!el.disabled && !check(el) && !first) first = el; });
    if (first) { ev.preventDefault(); first.focus(); }
  });
})();

/* Branding colours: picker and HEX field stay in step, "same as primary" and "Reset to default" per colour, live preview. */
(function () {
  var rows = {};
  document.querySelectorAll('.clr-row').forEach(function (r) { rows[r.getAttribute('data-clr')] = r; });
  if (!rows.brand_color) return;
  var norm = function (v) {
    v = (v || '').trim().toLowerCase(); if (v && v[0] !== '#') v = '#' + v;
    var m = /^#([0-9a-f])([0-9a-f])([0-9a-f])$/.exec(v); if (m) v = '#' + m[1] + m[1] + m[2] + m[2] + m[3] + m[3];
    return /^#[0-9a-f]{6}$/.test(v) ? v : '';
  };
  var lum = function (h) { return [1, 3, 5].map(function (i) { var c = parseInt(h.substr(i, 2), 16) / 255; return c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4); }).reduce(function (a, c, i) { return a + c * [0.2126, 0.7152, 0.0722][i]; }, 0); };
  var contrast = function (a, b) { var x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
  var mix = function (a, b, t) { var o = '#'; for (var i = 1; i < 7; i += 2) { var x = parseInt(a.substr(i, 2), 16), y = parseInt(b.substr(i, 2), 16); o += ('0' + Math.round(x + (y - x) * t).toString(16)).slice(-2); } return o; };
  /** effective colour of a key and where it comes from */
  function value(key) {
    var r = rows[key], hex = r.querySelector('.clr-hex'), f = r.querySelector('.clr-follow input');
    if (f && f.checked) return { v: value('brand_color').v, src: 'same as the primary brand colour' };
    var v = norm(hex.value);
    if (hex.value.trim() !== '' && v === '') return { v: null, src: 'not a valid HEX colour (#rrggbb)' };
    if (v) return { v: v, src: 'saved colour' };
    var d = r.getAttribute('data-default');
    if (d === 'primary') return { v: value('brand_color').v, src: 'default: same as the primary brand colour' };
    return { v: d, src: 'default colour' };
  }
  function paint() {
    var c = {};
    Object.keys(rows).forEach(function (k) {
      var r = rows[k], x = value(k), note = r.querySelector('.clr-note'), hex = r.querySelector('.clr-hex');
      hex.setAttribute('aria-invalid', x.v === null ? 'true' : 'false');
      note.textContent = x.v === null ? x.src : 'Using ' + x.v + ' (' + x.src + ')';
      if (x.v) { r.querySelector('.clr-pick').value = x.v; }
      c[k] = x.v || r.getAttribute('data-default');
    });
    var pv = document.getElementById('clrPreview'); if (!pv) return;
    var b = c.button_color, btnText = contrast('#ffffff', b) >= 4.5 || contrast('#ffffff', b) >= contrast('#111111', b) ? '#ffffff' : '#111111';
    var ink = b; for (var i = 0; i < 12 && contrast(ink, '#ffffff') < 4.5; i++) ink = mix(ink, '#000000', 0.12);
    var footDark = contrast('#ffffff', c.footer_color) >= contrast('#111111', c.footer_color);
    pv.style.setProperty('--p-primary', c.brand_color);
    pv.style.setProperty('--p-button', b);
    pv.style.setProperty('--p-button-text', btnText);
    pv.style.setProperty('--p-button-hover', lum(b) < 0.03 ? mix(b, '#ffffff', 0.18) : mix(b, '#000000', 0.14));
    pv.style.setProperty('--p-button-ink', ink);
    pv.style.setProperty('--p-icon', c.icon_color);
    pv.style.setProperty('--p-heading', c.heading_color);
    pv.style.setProperty('--p-footer', c.footer_color);
    pv.style.setProperty('--p-footer-text', footDark ? '#d4d4d4' : '#555555');
    pv.style.setProperty('--p-footer-strong', footDark ? '#ffffff' : '#111111');
  }
  Object.keys(rows).forEach(function (k) {
    var r = rows[k], pick = r.querySelector('.clr-pick'), hex = r.querySelector('.clr-hex'), f = r.querySelector('.clr-follow input');
    pick.addEventListener('input', function () { hex.value = pick.value; paint(); });
    hex.addEventListener('input', paint);
    hex.addEventListener('change', function () { var v = norm(hex.value); if (v) { hex.value = v; } paint(); });
    if (f) f.addEventListener('change', function () { hex.disabled = pick.disabled = f.checked; paint(); });
    r.querySelector('.clr-reset').addEventListener('click', function () {
      hex.value = ''; if (f) { f.checked = false; hex.disabled = pick.disabled = false; }
      paint(); hex.focus();
    });
  });
  paint();
})();

/* Brand images upload the moment a file is picked (and "Remove" applies at once) — no Save needed. */
(function () {
  var form = document.querySelector('form[enctype="multipart/form-data"]');
  var token = form && form.querySelector('input[name="_csrf"]');
  if (!form || !token) return;
  function send(box, file) {
    var key = box.getAttribute('data-key'), msg = box.querySelector('.bimg-msg');
    var fd = new FormData();
    fd.append('_csrf', token.value);
    fd.append('_instant', key);
    if (file) fd.append(key, file); else fd.append('_remove', '1');
    msg.innerHTML = '<span class="busy">' + (file ? 'अपलोड हो रहा है…' : 'हटाया जा रहा है…') + '</span>';
    fetch(location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { msg.innerHTML = '<span class="err">' + (d.error || 'upload failed') + '</span>'; return; }
        var prev = box.querySelector('.bimg-prev'), none = box.querySelector('.bimg-none');
        if (d.url) { prev.src = d.url + (d.url.indexOf('?') < 0 ? '?' : '&') + 't=' + Date.now(); }
        prev.hidden = !d.url; if (none) { none.hidden = !!d.url; }   /* no logo: the site shows its name as text */
        box.querySelector('.bimg-remove').style.display = d.custom ? '' : 'none';
        msg.innerHTML = '<span class="ok">' + (file ? 'सेव हो गया — साइट पर लग गया' : 'हटा दिया — डिफ़ॉल्ट इमेज लगी') + '</span>';
      })
      .catch(function () { msg.innerHTML = '<span class="err">नेटवर्क त्रुटि — दोबारा कोशिश करें</span>'; });
  }
  document.querySelectorAll('.bimg').forEach(function (box) {
    var input = box.querySelector('input[type="file"]');
    input.addEventListener('change', function () {
      if (input.files && input.files[0]) { send(box, input.files[0]); input.value = ''; }   // cleared so Save does not upload it twice
    });
    box.querySelector('.bimg-remove').addEventListener('click', function () { send(box, null); });
  });
})();
</script>
<?php require __DIR__ . '/includes/foot.php';
