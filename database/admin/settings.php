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

/** group => [ key => [label, type] ] */
$fields = [
    'Site' => [
        'site_name'         => ['Site name', 'text'],
        'site_url'          => ['Site URL — canonical, no trailing slash (blank = use config)', 'text'],
        'site_lang'         => ['Site language code — e.g. en, hi', 'text'],
        'site_tagline'      => ['Tagline', 'text'],
        'footer_about'      => ['Footer "about" text', 'textarea'],
        'default_meta_desc' => ['Default meta description (SEO)', 'textarea'],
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
    'Social Links' => [
        'social_facebook'  => ['Facebook URL', 'text'],
        'social_x'         => ['X (Twitter) URL', 'text'],
        'social_instagram' => ['Instagram URL', 'text'],
        'social_youtube'   => ['YouTube URL', 'text'],
        'social_whatsapp'  => ['WhatsApp URL', 'text'],
        'social_telegram'  => ['Telegram URL', 'text'],
        'social_linkedin'  => ['LinkedIn URL', 'text'],
    ],
    'Contact' => [
        'contact_email'         => ['Editorial / news-tips email', 'text'],
        'contact_ads_email'     => ['Advertising email', 'text'],
        'contact_general_email' => ['General enquiries email', 'text'],
        'contact_phone'         => ['Phone number(s) — separate several with a comma', 'text'],
        'contact_address'       => ['Office address', 'text'],
        'contact_map_url'       => ['Google Maps link for the office (https://maps.app.goo.gl/… or https://www.google.com/maps/…; blank = no map link)', 'text'],
        'contact_timings'       => ['Office timings (contact page)', 'text'],
        'editorial_email'       => ['Editorial email (content queries, contact page)', 'text'],
        'editor_name'           => ['Editor name (shown in footer & contact page)', 'text'],
        'prgi_reg_no'           => ['PRGI registration number', 'text'],
    ],
    'Content' => [
        'posts_per_page'      => ['Posts per page (listings)', 'number'],
        'archive_articles_per_page'   => ['All Articles (/article/): articles per page (4–60, default 12)', 'number'],
        'archive_categories_per_page' => ['Categories directory (/category/): categories per page (4–60, default 12)', 'number'],
        'archive_tags_per_page'       => ['Tags directory (/tag/): tags per page (4–60, default 24)', 'number'],
        'archive_category_order'      => ['Categories directory order: active, name, count or position', 'text'],
        'trending_tags'       => ['Trending hashtags (comma-separated, no #)', 'textarea'],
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
        'ga_measurement_id' => ['Google Analytics 4 — Measurement ID, e.g. G-XXXXXXXXXX (Admin → Data streams → your website). Blank = Analytics off', 'text'],
        'ga_api_secret'     => ['Google Analytics — API secret key (optional; Data streams → Measurement Protocol API secrets). Kept private, never put on the website', 'password'],
        'google_site_verification'     => ['Google Search Console — verification code (the content value of the google-site-verification tag; blank = off)', 'text'],
        'bing_site_verification'       => ['Bing Webmaster Tools — verification code (msvalidate.01; blank = off)', 'text'],
        'facebook_domain_verification' => ['Facebook / Meta — domain verification code (blank = off)', 'text'],
        'google_ads_id' => ['Google Ads / gtag ID — e.g. AW-XXXXXXXXX or G-XXXXXXX (blank = disabled)', 'text'],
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
    foreach ($fields as $keys) {
        foreach ($keys as $key => [$label, $type]) {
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
                    $uploadMsgs[] = $label . ' must be a HEX colour such as #1a3e8c — left unchanged.';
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
                $pairs[$key] = trim((string) ($_POST[$key] ?? ''));
            }
        }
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
            $uploadMsgs[] = ($uk === 'contact_map_url' ? 'Google Maps link' : ucfirst(substr($uk, 7)) . ' URL') . ' must be a full https:// address' . ($uk === 'contact_map_url' ? ' on Google Maps' : '') . ' — not saved.';
            unset($pairs[$uk]);
        }
    }
    // Reject a malformed Site URL so it can't break asset/link URLs site-wide.
    if (isset($pairs['site_url']) && $pairs['site_url'] !== '' && !preg_match('#^https?://#i', $pairs['site_url'])) {
        $uploadMsgs[] = 'Site URL must start with http:// or https:// — left unchanged.';
        unset($pairs['site_url']);
    }
    if (!empty($_POST['reset_colors'])) {          // "Reset all colours": every Branding colour back to its default
        foreach (array_keys(App\Theme::KEYS) as $ck) { $pairs[$ck] = ''; }
    }
    Settings::setMany($pairs);
    App\Settings::flush();
    App\ErrorPages::writeStatic();   // the static 5xx pages carry the site name and logo
    foreach (glob(APP_ROOT . '/storage/cache/*.cache') ?: [] as $cf) {   // cached pages carry colours, logos and names
        if (!str_starts_with(basename($cf), 'api_rl_')) { @unlink($cf); }
    }
    $_SESSION['_admin_flash'] = $uploadMsgs === []
        ? 'Settings saved.'
        : 'Settings saved, except: ' . implode('  ', $uploadMsgs);
    redirect(base_url('admin/settings.php'));
}

$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$themeNow = App\Theme::resolve();
$adminTitle  = 'Site Settings';
$adminActive = 'settings';
require __DIR__ . '/includes/head.php';

?>
<div class="page-head">
  <div><h1>Site Settings</h1><p>Configuration &mdash; all values come from the database</p></div>
</div>

<?php if ($flash !== null): ?>
<div class="alert alert-success"><?= e((string) $flash) ?></div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" autocomplete="off" style="max-width:920px">
  <?= csrf_field() ?>
  <?php foreach ($fields as $group => $keys): ?>
  <div class="panel" style="margin-bottom:20px" id="<?= e(slugify($group)) ?>-settings">
    <div class="panel-head"><h2 class="panel-title"><?= e($group) ?></h2><?php if ($group === 'Tracking & Analytics'): ?> <a href="help-google-analytics.php" style="margin-left:auto;font-size:var(--fs-sm);font-weight:600;color:var(--brand)">ID / key कैसे बनाएँ? (step-by-step help)</a><?php endif; ?></div>
    <div class="panel-body set-grid">
      <?php foreach ($keys as $key => [$label, $type]): $val = (string) (\App\Settings::raw($key) ?? ''); $bDef = brand($key);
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
        <label class="f-label"><?= e($label) ?><select name="<?= e($key) ?>">
          <?php foreach (explode('|', substr($type, 7)) as $opt): [$ov, $ol] = explode('=', $opt, 2); ?>
          <option value="<?= e($ov) ?>"<?= ($val !== '' ? $val : 'newest') === $ov ? ' selected' : '' ?>><?= e($ol) ?></option>
          <?php endforeach; ?>
        </select></label>
        <?php elseif ($type === 'textarea'): ?>
        <label class="f-label set-full"><?= e($label) ?><textarea name="<?= e($key) ?>" rows="3" placeholder="<?= e($bDef) ?>" style="resize:vertical"><?= e($val) ?></textarea></label>
        <?php else: ?>
        <label class="f-label"><?= e($label) ?><input type="<?= in_array($type, ['number', 'number0'], true) ? 'number' : ($type === 'password' ? 'password' : 'text') ?>"<?= $type === 'password' ? ' autocomplete="off"' : '' ?> name="<?= e($key) ?>" value="<?= e($val) ?>" placeholder="<?= e($bDef !== '' ? $bDef . '  (default from config/brand.php)' : '') ?>"></label>
        <?php endif; ?>
      <?php endforeach; ?>
    </div>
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
