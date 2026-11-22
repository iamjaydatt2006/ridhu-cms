<?php
declare(strict_types=1);

defined('APP_ROOT') || exit;   // a page fragment: only included by admin pages (after includes/guard.php)

/**
 * Shared pieces of the Push notification pages: the section tabs, status pills, the notification fields (used by
 * the composer and the template editor) and the browser previews. Behaviour: admin/push.js.
 */

use App\Auth;
use App\Push\Config;
use App\Push\Notifications;
use App\Push\Payload;

/** Tabs under the page heading. $current: overview | compose | history | subscribers | templates | branding | settings */
function push_nav(string $current): void
{
    $pending = (int) App\Database::scalar("SELECT COUNT(*) FROM push_notifications WHERE status = 'pending_approval'");
    $tabs = [
        'overview'    => ['push.php', 'Overview', true],
        'compose'     => ['push-compose.php', 'Compose', true],
        'history'     => ['push-history.php', 'History' . ($pending ? ' (' . $pending . ' to approve)' : ''), true],
        'subscribers' => ['push-subscribers.php', 'Subscribers', true],
        'templates'   => ['push-templates.php', 'Templates', true],
        'branding'    => ['push-branding.php', 'Icons & branding', Auth::isAdmin()],
        'settings'    => ['push-settings.php', 'Settings', Auth::isAdmin()],
    ];
    echo '<nav class="ep-tabs push-tabs" aria-label="Push notification sections">';
    foreach ($tabs as $k => [$href, $label, $show]) {
        if (!$show) {
            continue;
        }
        echo '<a class="btn sm' . ($k === $current ? '' : ' ghost') . '" href="' . e($href) . '"' . ($k === $current ? ' aria-current="page"' : '') . '>' . e($label) . '</a>';
    }
    echo '</nav>';
    if (!Config::enabled()) {
        echo '<div class="alert alert-warning" role="status">Push notifications are switched off in Settings: nothing is sent and the website does not offer subscriptions.</div>';
    }
}

function push_status_pill(string $status): string
{
    $cls = ['draft' => 'p-draft', 'pending_approval' => 'p-pend', 'scheduled' => 'p-sched', 'queued' => 'p-ok', 'sending' => 'p-ok',
            'sent' => 'p-pub', 'partial' => 'p-pend', 'failed' => 'p-rej', 'cancelled' => 'p-draft'][$status] ?? 'p-draft';
    return '<span class="pill ' . $cls . '">' . e(Notifications::STATUSES[$status] ?? ucfirst($status)) . '</span>';
}

function push_pct(int $part, int $whole): string
{
    return $whole > 0 ? number_format(100 * $part / $whole, $part * 100 / $whole < 10 ? 1 : 0) . '%' : '–';
}

/** Local date-time in the site time zone for <input type=datetime-local>. */
function push_local(?string $dt): string
{
    return $dt ? date('Y-m-d\TH:i', (int) strtotime($dt)) : '';
}

/** Field error line. */
function push_err(array $errors, string $key): string
{
    return isset($errors[$key]) ? '<p class="field-error" id="err-' . e($key) . '">' . e($errors[$key]) . '</p>' : '';
}

/**
 * The notification fields: texts, images, destination, buttons and options. Names are the Payload::clean() keys.
 * $placeholders shows the placeholder help (templates, article notifications).
 */
function push_fields(array $s, array $errors, bool $placeholders): void
{
    $o = $s['options'];
    $a = $s['actions'];
    $img = static function (string $name, string $label, string $help, string $value, array $errors): void { ?>
      <div class="field push-img-field">
        <label for="pf-<?= e($name) ?>"><?= e($label) ?></label>
        <div class="push-img-row">
          <span class="push-thumb" id="pf-<?= e($name) ?>-thumb" aria-hidden="true"></span>
          <input id="pf-<?= e($name) ?>" name="<?= e($name) ?>" value="<?= e($value) ?>" maxlength="500" placeholder="Default" data-push-field="<?= e($name) ?>" data-thumb="#pf-<?= e($name) ?>-thumb" aria-describedby="pf-<?= e($name) ?>-help"<?= isset($errors[$name]) ? ' aria-invalid="true"' : '' ?>>
          <button type="button" class="btn sm ghost media-pick-btn" data-target="#pf-<?= e($name) ?>"><i class="fa-solid fa-images" aria-hidden="true"></i>Library</button>
          <button type="button" class="btn sm ghost media-upload-btn" data-target="#pf-<?= e($name) ?>"><i class="fa-solid fa-upload" aria-hidden="true"></i>Upload</button>
        </div>
        <p class="hint" id="pf-<?= e($name) ?>-help"><?= e($help) ?></p>
        <?= push_err($errors, $name) ?>
      </div>
    <?php };
    ?>
    <div class="field">
      <div class="f-head"><label for="pf-title">Title <span class="req" aria-hidden="true">*</span></label><span class="char-count" data-count-for="pf-title" data-rec="<?= Payload::TITLE_REC ?>" data-max="<?= Payload::TITLE_MAX ?>" aria-live="polite"></span></div>
      <input id="pf-title" name="title" value="<?= e($s['title']) ?>" maxlength="<?= Payload::TITLE_MAX ?>" required data-push-field="title"<?= isset($errors['title']) ? ' aria-invalid="true"' : '' ?> aria-describedby="pf-title-help">
      <p class="hint" id="pf-title-help">About <?= Payload::TITLE_REC ?> characters fit on most screens.<?= $placeholders ? ' Placeholders such as {article_title} are filled in when it is sent.' : '' ?></p>
      <?= push_err($errors, 'title') ?>
    </div>
    <div class="field">
      <div class="f-head"><label for="pf-body">Message</label><span class="char-count" data-count-for="pf-body" data-rec="<?= Payload::BODY_REC ?>" data-max="<?= Payload::BODY_MAX ?>" aria-live="polite"></span></div>
      <textarea id="pf-body" name="body" rows="3" maxlength="<?= Payload::BODY_MAX ?>" data-push-field="body"<?= isset($errors['body']) ? ' aria-invalid="true"' : '' ?>><?= e($s['body']) ?></textarea>
      <?= push_err($errors, 'body') ?>
    </div>
    <div class="field">
      <label for="pf-url">Destination URL</label>
      <input id="pf-url" name="url" value="<?= e($s['url']) ?>" maxlength="500" placeholder="<?= e(Config::defaultUrl()) ?>" data-push-field="url" aria-describedby="pf-url-help"<?= isset($errors['url']) ? ' aria-invalid="true"' : '' ?>>
      <p class="hint" id="pf-url-help">Opens when the notification is clicked. Empty: <?= e(Config::defaultUrl()) ?>.<?= $placeholders ? ' {article_url} for the article.' : '' ?></p>
      <?= push_err($errors, 'url') ?>
    </div>
    <?php if ($placeholders): ?>
    <p class="hint push-ph">Placeholders: <?php foreach (Payload::PLACEHOLDERS as $ph): ?><button type="button" class="chip-btn" data-insert="<?= e($ph) ?>"><code><?= e($ph) ?></code></button> <?php endforeach; ?></p>
    <?php endif; ?>

    <details class="push-more" open>
      <summary>Icon, badge and image</summary>
      <?php
      $img('icon', 'Icon', 'Square, shown next to the text. Empty: the default icon from Icons & branding.' . ($placeholders ? ' {article_image} uses the featured image.' : ''), $s['icon'], $errors);
      $img('image', 'Large image', 'Shown by Chrome and Edge (Windows, ChromeOS, Android) at 2:1. Empty: the default image, if any.' . ($placeholders ? ' {article_image} for the featured image.' : ''), $s['image'], $errors);
      $img('badge', 'Badge', 'Android status bar, single colour. Empty: the default badge.', $s['badge'], $errors);
      ?>
    </details>

    <details class="push-more"<?= $a !== [] || isset($errors['action0']) || isset($errors['action1']) ? ' open' : '' ?>>
      <summary>Action buttons (up to 2)</summary>
      <p class="hint">Shown by Chrome and Edge. Firefox desktop and Safari show no buttons; a click on the notification still opens the destination.</p>
      <?php for ($i = 0; $i < 2; $i++): $act = $a[$i] ?? ['title' => '', 'url' => '']; ?>
      <div class="push-grid push-action">
        <label class="f-label">Button <?= $i + 1 ?> label<input name="actions[<?= $i ?>][title]" value="<?= e($act['title']) ?>" maxlength="30" data-push-field="action<?= $i ?>_title" placeholder="<?= $i === 0 ? 'Read now' : 'More news' ?>"></label>
        <label class="f-label">Button <?= $i + 1 ?> opens<input name="actions[<?= $i ?>][url]" value="<?= e($act['url']) ?>" maxlength="500" data-push-field="action<?= $i ?>_url" placeholder="Destination URL"></label>
      </div>
      <?= push_err($errors, 'action' . $i) ?>
      <?php endfor; ?>
    </details>

    <details class="push-more"<?= isset($errors['tag']) || isset($errors['lang']) || isset($errors['meta']) ? ' open' : '' ?>>
      <summary>Behaviour and delivery</summary>
      <div class="push-grid">
        <label class="f-label">Click opens
          <select name="options[click]" data-push-field="click"><?php foreach (Payload::CLICK as $k => $l): ?><option value="<?= e($k) ?>"<?= $o['click'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
        <label class="f-label">Priority (Web Push urgency)
          <select name="options[urgency]"><?php foreach (Config::URGENCY as $k => $l): ?><option value="<?= e($k) ?>"<?= $o['urgency'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
        <label class="f-label">Keep for offline devices
          <select name="options[ttl]"><?php foreach ([3600 => '1 hour', 21600 => '6 hours', 86400 => '1 day', 259200 => '3 days', 604800 => '7 days', 2419200 => '28 days'] as $k => $l): ?><option value="<?= $k ?>"<?= (int) $o['ttl'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
        <label class="f-label">Language<input name="options[lang]" value="<?= e($o['lang']) ?>" maxlength="12" placeholder="<?= e(Config::lang()) ?>"></label>
        <label class="f-label">Text direction
          <select name="options[dir]"><?php foreach (Payload::DIRS as $k => $l): ?><option value="<?= e($k) ?>"<?= $o['dir'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
        <label class="f-label">Tag<input name="options[tag]" value="<?= e($o['tag']) ?>" maxlength="64" placeholder="automatic" aria-describedby="pf-tag-help"></label>
      </div>
      <p class="hint" id="pf-tag-help">Notifications with the same tag replace each other on the device (and an undelivered one at the push service). The notification ID is assigned when it is saved.</p>
      <?= push_err($errors, 'tag') . push_err($errors, 'lang') ?>
      <div class="push-checks">
        <label class="check"><input type="checkbox" name="options[require_interaction]" value="1" data-push-field="ri"<?= $o['require_interaction'] ? ' checked' : '' ?>> Stay on screen until the reader acts <span class="hint">(display duration; Chrome / Edge desktop)</span></label>
        <label class="check"><input type="checkbox" name="options[renotify]" value="1"<?= $o['renotify'] ? ' checked' : '' ?>> Alert again when it replaces one with the same tag</label>
        <label class="check"><input type="checkbox" name="options[silent]" value="1" data-push-field="silent"<?= $o['silent'] ? ' checked' : '' ?>> Silent: no sound or vibration <span class="hint">(browsers play the system sound; custom sounds are not supported)</span></label>
      </div>
      <label class="f-label">Custom metadata <small>(key=value, one per line, up to 10; passed to the service worker)</small>
        <textarea name="options[meta]" rows="2" placeholder="campaign=election-night"><?= e(implode("\n", array_map(static fn ($k, $v) => $k . '=' . $v, array_keys($o['meta']), $o['meta']))) ?></textarea></label>
      <?= push_err($errors, 'meta') ?>
    </details>
    <?php
}

/** The previews (one notification drawn the way each browser shows it), updated by push.js. */
function push_previews(): void
{
    $host = (string) parse_url(base_url('/'), PHP_URL_HOST);
    ?>
    <div class="push-pv" data-push-preview data-host="<?= e($host) ?>" data-site="<?= e(site_name()) ?>" data-icon="<?= e(Config::icon()) ?>" data-badge="<?= e(Config::badge()) ?>" data-image="<?= e(Config::image()) ?>" data-url="<?= e(Config::defaultUrl()) ?>" data-title="<?= e(Config::defaultTitle()) ?>">
      <div class="push-pv-tabs" role="tablist" aria-label="Preview">
        <?php foreach (['chrome-win' => 'Chrome · Windows', 'chrome-mac' => 'Chrome · macOS', 'edge' => 'Edge', 'firefox' => 'Firefox', 'android' => 'Chrome · Android', 'firefox-android' => 'Firefox · Android', 'safari' => 'Safari · iPhone'] as $k => $l): ?>
        <button type="button" role="tab" class="push-pv-tab" data-pv="<?= $k ?>" aria-selected="<?= $k === 'chrome-win' ? 'true' : 'false' ?>"><?= e($l) ?></button>
        <?php endforeach; ?>
      </div>
      <div class="push-pv-stage" data-pv-stage="chrome-win" aria-live="off"></div>
      <p class="hint push-pv-note" data-pv-note></p>
    </div>
    <?php
}
