<?php

declare(strict_types=1);

/**
 * Settings → Integrations & Monetization: AdSense and ads.txt, advertising rules, Google Analytics 4, Google Tag
 * Manager, verification, custom <head> / <body> / footer code, cookie consent, advanced loading and security
 * options, activity log with restore. Admins only: this page decides what code runs on every reader's page.
 */

require __DIR__ . '/includes/guard.php';

use App\Ads;
use App\Auth;
use App\Integrations\AdsTxt;
use App\Integrations\Checker;
use App\Integrations\Config;
use App\Integrations\Csp;
use App\Integrations\Log;
use App\Integrations\Render;
use App\Integrations\Snippets;

if (!Auth::isAdmin()) {
    App\ErrorPages::send(403, ['admin' => true]);
}
$uid = (int) Auth::id();

$tabs = [
    'overview'     => ['Overview', 'fa-gauge-high'],
    'adsense'      => ['Google AdSense', 'fa-rectangle-ad'],
    'analytics'    => ['Google Analytics', 'fa-chart-line'],
    'gtm'          => ['Google Tag Manager', 'fa-tags'],
    'verification' => ['Search Console & verification', 'fa-circle-check'],
    'ads'          => ['Advertising', 'fa-bullhorn'],
    'head'         => ['Header code', 'fa-code'],
    'body'         => ['Body code', 'fa-code'],
    'footer'       => ['Footer code', 'fa-code'],
    'meta'         => ['Verification & meta tags', 'fa-tag'],
    'consent'      => ['Cookie consent', 'fa-cookie-bite'],
    'advanced'     => ['Advanced', 'fa-sliders'],
    'logs'         => ['Activity logs', 'fa-clock-rotate-left'],
];
$tab = array_key_exists((string) ($_GET['tab'] ?? ''), $tabs) ? (string) $_GET['tab'] : 'overview';
$codeTabs = ['head' => 'head', 'body' => 'body_open', 'footer' => 'body_close'];
$back = static fn (string $t, array $q = []): string => base_url('admin/integrations.php?' . http_build_query(['tab' => $t] + $q));
$flash = static function (string $msg, string $kind = 'ok'): void { $_SESSION['_int_flash'][] = [$kind, $msg]; };

$formErrors = [];
$formWarn = [];
$snippetForm = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $op = (string) ($_POST['op'] ?? '');
    switch ($op) {
        case 'save':
            $area = (string) ($_POST['area'] ?? '');
            $in = $_POST;
            if ($area === 'verification') {
                $st = [];
                foreach ((array) ($_POST['vstatus'] ?? []) as $k => $v) {
                    if (in_array($v, ['not_started', 'waiting', 'verified', 'failed'], true)) { $st[preg_replace('/[^a-z_]/', '', (string) $k)] = $v; }
                }
                $in['int_verify_status'] = $st === [] ? '' : (string) json_encode($st);
            }
            [$formErrors, $formWarn] = Config::save($area, $in, $uid);
            if ($formErrors === []) {
                $flash((Config::AREA_LABELS[$area] ?? 'Settings') . ' saved.');
                foreach ($formWarn as $w) { $flash($w, 'warn'); }
                redirect($back((string) ($_POST['return'] ?? $tab)));
            }
            break;

        case 'quick':                                           // overview switches
            $area = (string) ($_POST['area'] ?? '');
            $key = (string) ($_POST['key'] ?? '');
            if (isset(Config::AREAS[$area][$key]) && Config::AREAS[$area][$key][1] === 'bool') {
                $in = Config::area($area, false);
                if ($in[$key] === '1') { unset($in[$key]); } else { $in[$key] = '1'; }
                foreach (Config::AREAS[$area] as $k => [, $t]) { if ($t === 'bool' && $k !== $key && ($in[$k] ?? '') !== '1') { unset($in[$k]); } }
                [$e, $w] = Config::save($area, $in, $uid);
                $e === [] ? $flash(Config::AREAS[$area][$key][0] . (isset($in[$key]) ? ' turned on.' : ' turned off.')) : $flash(implode(' ', $e), 'error');
                foreach ($w as $x) { $flash($x, 'warn'); }
            }
            redirect($back('overview'));

        case 'snippet_save':
            $id = (int) ($_POST['id'] ?? 0);
            [$e, $formErrors, $formWarn] = Snippets::clean($_POST, $id);
            $old = $id > 0 ? Snippets::find($id) : null;
            // executable code needs an explicit confirmation when it is switched on or changed while on
            $runs = (bool) preg_match('#<(script|iframe)\b#i', (string) $e['code']);
            $newlyLive = $e['is_active'] && ($old === null || !(int) $old['is_active'] || (string) $old['code'] !== (string) $e['code']);
            if ($runs && $newlyLive && empty($_POST['confirm_exec'])) {
                $formErrors[] = 'This code runs JavaScript on every matching reader\'s page. Tick “I trust this code” to switch it on, or save it switched off.';
            }
            if ($formErrors === []) {
                $sid = Snippets::save($e, $uid);
                $flash('“' . $e['name'] . '” saved' . ($e['is_active'] ? ' and active.' : ' (switched off).'));
                foreach ($formWarn as $w) { $flash($w, 'warn'); }
                $t = array_search($e['placement'], $codeTabs, true) ?: 'head';
                redirect($back($e['placement'] === 'body_close' && $tab === 'body' ? 'body' : $t, ['edit' => $sid]));
            }
            $snippetForm = $e;
            break;

        case 'snippet_toggle':
            $s = Snippets::find((int) ($_POST['id'] ?? 0));
            if ($s !== null) {
                Snippets::setActive((int) $s['id'], !(int) $s['is_active'], $uid);
                $flash('“' . $s['name'] . '” ' . ((int) $s['is_active'] ? 'switched off.' : 'switched on.'));
            }
            redirect($back($tab));

        case 'snippet_delete':
            $s = Snippets::find((int) ($_POST['id'] ?? 0));
            if ($s !== null && Snippets::delete((int) $s['id'], $uid)) {
                $flash('“' . $s['name'] . '” deleted. Its last version is in the activity log, where it can be restored.');
            }
            redirect($back($tab));

        case 'restore':
            $err = Log::restore((int) ($_POST['log'] ?? 0), $uid);
            $err === '' ? $flash('Restored. Restored custom code and ads start switched off: check them, then turn them on.') : $flash($err, 'error');
            redirect($back('logs'));

        case 'adstxt_google':
            $cur = Config::get('int_ads_txt');
            if (AdsTxt::googleLine() === '') {
                $flash('Save a valid Publisher ID first.', 'error');
            } elseif (AdsTxt::hasGoogleLine($cur)) {
                $flash('ads.txt already has the AdSense line.');
            } else {
                [$e] = Config::save('adstxt', ['int_ads_txt' => AdsTxt::withGoogleLine($cur)], $uid);
                $e === [] ? $flash('Added “' . AdsTxt::googleLine() . '” at the end of ads.txt. No other line was changed.') : $flash(implode(' ', $e), 'error');
            }
            redirect($back('adsense') . '#adstxt');

        case 'adstxt_import':
            $phys = AdsTxt::physical();
            if ($phys !== null && !empty($_POST['confirm_replace'])) {
                [$e] = Config::save('adstxt', ['int_ads_txt' => $phys], $uid);
                $e === [] ? $flash('The ads.txt file was copied here. Delete the file from the website folder on the server so this version is served.') : $flash(implode(' ', $e), 'error');
            } elseif ($phys !== null) {
                $flash('Tick the confirmation to replace the text saved here with the file.', 'error');
            }
            redirect($back('adsense') . '#adstxt');
    }
}

$msgs = $_SESSION['_int_flash'] ?? [];
unset($_SESSION['_int_flash']);

/* ---------------------------------------------------------------- helpers for the forms */
$help = [
    'int_adsense_client' => 'AdSense → Account → Account information. ca-pub- followed by 16 digits (pub-… also works).',
    'int_adsense_auto' => 'Puts the AdSense code on every page where ads are allowed, so Auto ads can run. Which Auto ad formats appear (in-page, anchor, vignette, side rails) is chosen in AdSense → Ads → By site, not here. Off: the code is only added to pages with an AdSense unit (Ads).',
    'int_adsense_meta' => 'Adds <meta name="google-adsense-account" content="ca-pub-…">, one of the ways AdSense checks site ownership.',
    'int_adsense_status' => 'Your own note of where the account stands. The CMS cannot read it from Google.',
    'int_adsense_consent' => 'Only used when the cookie banner is on. Non-personalised = ads are shown but not personalised until consent (from the next page). Wait = no AdSense at all until consent.',
    'ga_measurement_id' => 'Google Analytics → Admin → Data streams → your web stream. G- followed by letters and digits.',
    'int_ga_consent' => 'With the cookie banner on: Basic = the tag loads only after analytics consent. Advanced = it loads at once, Consent Mode tells Google that cookies are denied until consent (cookieless pings).',
    'google_ads_id' => 'Only for Google Ads conversion tracking (AW-…). Shares the Google tag with Analytics; loads after advertising consent when the banner is on.',
    'ga_api_secret' => 'Used only on the server (never printed on the website). Leave blank to keep the saved secret.',
    'int_gtm_id' => 'Tag Manager → your container. GTM- followed by letters and digits.',
    'int_gtm_consent' => 'With the cookie banner on: Advanced = the container loads at once and its tags read Consent Mode (recommended when the tags in the container respect consent). Basic = the container loads only after analytics consent.',
    'int_gtm_noscript' => 'The <iframe> Google gives for browsers without JavaScript, right after <body>. Left out when the container waits for consent (nobody can consent without JavaScript).',
    'int_gtm_datalayer' => 'Optional. Pushed into the dataLayer before the container loads, without replacing anything already there. Example: {"site": "The Ridhu Times", "language": "en"}',
    'int_ads_on' => 'Off: no advertisement and no AdSense code on any page (also Auto ads).',
    'int_ads_label' => 'Shown above every ad (policies require ads to be distinguishable from content). Blank = no label.',
    'int_ads_exclude_cats' => 'Category IDs separated by commas. Stories in these categories and their category pages show no ads.',
    'int_ads_inarticle_on' => 'Puts the “Inside the story” ad between two paragraphs. Never inside a heading, list, table, quote, image or embed.',
    'int_consent_on' => 'Shows a banner on the first visit. Analytics, advertising and functional code marked as needing consent waits until the visitor accepts it. Necessary cookies (sign-in, security, this choice) need no consent.',
    'int_consent_version' => 'Raise it after you change what the website collects: every visitor is asked again.',
    'int_consent_policy' => 'Linked from the banner. A site path (/privacy-policy.php) or an https:// address.',
    'int_kill' => 'Stops every integration (AdSense, Analytics, Tag Manager, custom code, ads, banner) at once, without changing their settings. Verification tags stay.',
    'int_csp_snippet_hosts' => 'The browser only runs scripts from hosts listed in the Content-Security-Policy. On: the https:// hosts of external scripts and frames in active custom code and ad code are allowed automatically.',
    'int_csp_script' => 'One https:// host per line, e.g. https://cdn.example.com or https://*.example.com. Needed for scripts that load more scripts from other hosts.',
    'int_csp_frame' => 'Hosts allowed to appear in frames (iframes), one per line.',
    'int_csp_connect' => 'Hosts scripts may send data to (fetch, beacons), one per line.',
];
$field = static function (string $area, string $k, array $vals, ?string $labelOverride = null) use ($help, &$formErrors): string {
    [$label, $type] = Config::AREAS[$area][$k];
    $label = $labelOverride ?? $label;
    $v = $_SERVER['REQUEST_METHOD'] === 'POST' && $formErrors !== [] && isset($_POST[$k]) && is_string($_POST[$k]) ? (string) $_POST[$k] : (string) ($vals[$k] ?? '');
    $id = 'f-' . $k;
    $h = isset($help[$k]) ? '<p class="hint" id="' . $id . '-h">' . e($help[$k]) . '</p>' : '';
    $desc = isset($help[$k]) ? ' aria-describedby="' . $id . '-h"' : '';
    if ($type === 'bool') {
        $on = $_SERVER['REQUEST_METHOD'] === 'POST' && $formErrors !== [] ? isset($_POST[$k]) : $v === '1';
        return '<div class="field int-sw"><label class="switch" for="' . $id . '"><input type="checkbox" id="' . $id . '" name="' . $k . '" value="1"' . ($on ? ' checked' : '') . $desc . '><span class="track" aria-hidden="true"></span>' . e($label) . '</label>' . $h . '</div>';
    }
    if (str_starts_with($type, 'select:')) {
        $names = ['not_connected' => 'Not connected yet', 'getting_ready' => 'Getting ready (Google is reviewing the site)', 'ready' => 'Ready (ads can be shown)', 'needs_attention' => 'Needs attention',
                  'npa' => 'Show non-personalised ads', 'wait' => 'Show no AdSense at all', 'ignore' => 'Ignore the banner for AdSense', 'basic' => 'Basic: load after consent', 'advanced' => 'Advanced: load at once with Consent Mode'];
        $o = '';
        foreach (explode('|', substr($type, 7)) as $opt) { $o .= '<option value="' . e($opt) . '"' . ($v === $opt ? ' selected' : '') . '>' . e($names[$opt] ?? $opt) . '</option>'; }
        return '<div class="field"><label class="f-label-above" for="' . $id . '">' . e($label) . '</label><select id="' . $id . '" name="' . $k . '"' . $desc . '>' . $o . '</select>' . $h . '</div>';
    }
    if ($type === 'textarea') {
        return '<div class="field"><label class="f-label-above" for="' . $id . '">' . e($label) . '</label><textarea id="' . $id . '" name="' . $k . '" rows="4"' . $desc . ' spellcheck="false">' . e($v) . '</textarea>' . $h . '</div>';
    }
    if ($type === 'secret') {
        return '<div class="field"><label class="f-label-above" for="' . $id . '">' . e($label) . '</label><input id="' . $id . '" type="password" name="' . $k . '" value="" autocomplete="new-password" placeholder="' . ($v !== '' ? 'Saved (hidden)' : 'Not set') . '"' . $desc . '>'
            . ($v !== '' ? '<label class="ep-check" style="margin-top:6px"><input type="checkbox" name="_clear[]" value="' . $k . '"> Remove the saved secret</label>' : '') . $h . '</div>';
    }
    $num = str_starts_with($type, 'int:') ? explode(':', $type) : null;
    return '<div class="field"><label class="f-label-above" for="' . $id . '">' . e($label) . '</label><input id="' . $id . '" name="' . $k . '" value="' . e($v) . '"'
        . ($num ? ' type="number" min="' . $num[1] . '" max="' . $num[2] . '"' : ' autocomplete="off" spellcheck="false"') . $desc . '>' . $h . '</div>';
};
$formOpen = static fn (string $area, string $title, string $return = ''): string => '<form method="post" class="panel int-form" novalidate>' . csrf_field()
    . '<input type="hidden" name="op" value="save"><input type="hidden" name="area" value="' . e($area) . '">' . ($return !== '' ? '<input type="hidden" name="return" value="' . e($return) . '">' : '')
    . '<div class="panel-head"><h2 class="panel-title">' . e($title) . '</h2></div><div class="panel-body form-stack">';
$formClose = static fn (string $label = 'Save changes'): string => '<div class="int-save"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>' . e($label) . '</button></div></div></form>';
$pill = static fn (string $state): string => match ($state) {
    'on' => '<span class="pill p-pub">On</span>', 'attn' => '<span class="pill p-pend">Needs attention</span>', 'error' => '<span class="pill p-rej">Problem</span>', default => '<span class="pill p-draft">Off</span>',
};
$last = Log::lastPerArea();
$lastTxt = static fn (string $area): string => isset($last[$area]) ? 'Last changed ' . fmt_date((string) $last[$area]['created_at'], 'j M Y, g:i A') . ' by ' . e((string) ($last[$area]['user_name'] ?? 'someone')) : 'Not changed yet';

$adminTitle  = 'Integrations & Monetization';
$adminActive = 'integrations';
require __DIR__ . '/includes/head.php';
$cm = static fn (string $f): string => e(base_url('assets/vendor/' . $f)) . '?v=' . (int) @filemtime(APP_ROOT . '/assets/vendor/' . $f);
?>
<link rel="stylesheet" href="<?= $cm('codemirror/codemirror.css') ?>">
<div class="page-head">
  <div><h1>Integrations &amp; Monetization</h1><p>AdSense, Analytics, Tag Manager, verification, custom code and consent for the public website. Admin pages never load any of it.</p></div>
  <div class="page-actions"><a class="btn ghost" href="<?= e($back('overview', ['test' => 1])) ?>#test"><i class="fa-solid fa-vial" aria-hidden="true"></i>Test configuration</a></div>
</div>
<?php foreach ($msgs as [$k, $m]): ?><div class="alert <?= $k === 'error' ? 'alert-danger' : ($k === 'warn' ? 'alert-warning' : 'alert-success') ?>" role="<?= $k === 'error' ? 'alert' : 'status' ?>"><?= e($m) ?></div><?php endforeach; ?>
<?php if ($formErrors !== []): ?><div class="alert alert-danger" role="alert"><strong>Not saved:</strong><ul class="int-list"><?php foreach ($formErrors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<?php if ($formWarn !== [] && $formErrors !== []): ?><div class="alert alert-warning" role="status"><ul class="int-list"><?php foreach ($formWarn as $w): ?><li><?= e($w) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<?php if (Config::on('int_kill')): ?><div class="alert alert-warning" role="status"><strong>Emergency switch is on:</strong> no integration runs on the website (Advanced).</div><?php endif; ?>

<nav class="tabs int-tabs" aria-label="Integrations sections">
  <?php foreach ($tabs as $k => [$l, $ic]): ?><a href="<?= e($back($k)) ?>"<?= $tab === $k ? ' class="on" aria-current="page"' : '' ?>><i class="fa-solid <?= $ic ?>" aria-hidden="true"></i><?= e($l) ?></a><?php endforeach; ?>
</nav>

<?php /* ======================================================== OVERVIEW */ if ($tab === 'overview'):
    $snip = Snippets::activeCounts();
    $cards = [
        ['adsense', 'Google AdSense', 'int_adsense_on', Config::adsenseOn() ? 'on' : (Config::on('int_adsense_on') ? 'error' : 'off'), Config::adsenseOn() ? Config::adsenseClient() . (Config::on('int_adsense_auto') ? ' · Auto ads code' : ' · units only') : 'Publisher ID ' . (Config::adsenseClient() ?: 'not set')],
        ['analytics', 'Google Analytics 4', 'int_ga_on', Config::gaOn() ? 'on' : (Config::on('int_ga_on') ? 'error' : 'off'), Config::gaId() ?: 'Measurement ID not set'],
        ['gtm', 'Google Tag Manager', 'int_gtm_on', Config::gtmOn() ? (Config::gaOn() ? 'attn' : 'on') : (Config::on('int_gtm_on') ? 'error' : 'off'), Config::gtmId() ?: 'Container ID not set'],
        ['ads', 'Advertising', 'int_ads_on', Config::on('int_ads_on') ? 'on' : 'off', (int) App\Database::scalar('SELECT COUNT(*) FROM advertisements WHERE is_active = 1') . ' active ads · in-article ' . (Config::on('int_ads_inarticle_on') ? 'on' : 'off')],
        ['consent', 'Cookie consent', 'int_consent_on', Config::consentOn() ? 'on' : 'off', Config::consentOn() ? 'Consent Mode v2 · version ' . (int) Config::get('int_consent_version') : 'Everything loads without asking'],
    ];
?>
<div class="int-cards">
  <?php foreach ($cards as [$area, $title, $key, $state, $sum]): ?>
  <section class="panel int-card" aria-labelledby="c-<?= $area ?>">
    <div class="int-card-h"><h2 id="c-<?= $area ?>"><?= e($title) ?></h2><?= $pill($state) ?></div>
    <p class="int-card-s"><?= e($sum) ?></p>
    <p class="hint"><?= $lastTxt($area) ?></p>
    <?php $needsId = ['adsense' => Config::adsenseClient(), 'analytics' => Config::gaId(), 'gtm' => Config::gtmId()]; $noId = isset($needsId[$area]) && $needsId[$area] === '' && !Config::on($key); ?>
    <div class="int-card-a">
      <?php if ($noId): ?>
      <a class="btn sm" href="<?= e($back($area)) ?>">Set up<span class="sr-only"> <?= e($title) ?></span></a>
      <?php else: ?>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="op" value="quick"><input type="hidden" name="area" value="<?= $area ?>"><input type="hidden" name="key" value="<?= $key ?>">
        <button class="btn sm<?= Config::on($key) ? ' ghost' : '' ?>" type="submit"<?= Config::on($key) ? ' data-confirm="Turn ' . e($title) . ' off on the website?"' : '' ?>><?= Config::on($key) ? 'Turn off' : 'Turn on' ?><span class="sr-only"> <?= e($title) ?></span></button></form>
      <a class="btn sm ghost" href="<?= e($back($area)) ?>">Configure<span class="sr-only"> <?= e($title) ?></span></a>
      <?php endif; ?>
    </div>
  </section>
  <?php endforeach; ?>
  <section class="panel int-card" aria-labelledby="c-code">
    <div class="int-card-h"><h2 id="c-code">Custom code</h2><?= $pill(array_sum($snip) > 0 ? 'on' : 'off') ?></div>
    <p class="int-card-s"><?= $snip['head'] ?> in &lt;head&gt; · <?= $snip['body_open'] ?> after &lt;body&gt; · <?= $snip['body_close'] ?> before &lt;/body&gt;</p>
    <p class="hint"><?= $lastTxt('snippet') ?></p>
    <div class="int-card-a"><a class="btn sm ghost" href="<?= e($back('head')) ?>">Header</a><a class="btn sm ghost" href="<?= e($back('body')) ?>">Body</a><a class="btn sm ghost" href="<?= e($back('footer')) ?>">Footer</a></div>
  </section>
  <section class="panel int-card" aria-labelledby="c-ver">
    <?php $vt = Config::verificationTags(); unset($vt['google-adsense-account']); ?>
    <div class="int-card-h"><h2 id="c-ver">Verification</h2><?= $pill($vt !== [] || Config::verificationFiles() !== [] ? 'on' : 'off') ?></div>
    <p class="int-card-s"><?= count($vt) ?> meta tag<?= count($vt) === 1 ? '' : 's' ?> · <?= count(Config::verificationFiles()) ?> file<?= count(Config::verificationFiles()) === 1 ? '' : 's' ?></p>
    <p class="hint"><?= $lastTxt('verification') ?></p>
    <div class="int-card-a"><a class="btn sm ghost" href="<?= e($back('verification')) ?>">Configure<span class="sr-only"> verification</span></a></div>
  </section>
</div>

<section class="panel" id="test" aria-labelledby="test-h" style="margin-top:16px">
  <div class="panel-head"><h2 class="panel-title" id="test-h">Validation</h2>
    <a class="btn sm" style="margin-left:auto" href="<?= e($back('overview', ['test' => 1])) ?>#test"><i class="fa-solid fa-vial" aria-hidden="true"></i>Test configuration</a></div>
  <div class="panel-body">
    <?php $lvl = ['ok' => ['p-pub', 'OK'], 'warn' => ['p-pend', 'Warning'], 'error' => ['p-rej', 'Error'], 'info' => ['p-draft', 'Note']]; $cfg = Checker::config(); ?>
    <h3 class="int-h3">Saved settings</h3>
    <?php if ($cfg === []): ?><p class="muted">Nothing is configured yet.</p><?php endif; ?>
    <ul class="int-checks"><?php foreach ($cfg as $c): ?><li><span class="pill <?= $lvl[$c['level']][0] ?>"><?= $lvl[$c['level']][1] ?></span> <span class="int-area"><?= e(Config::AREA_LABELS[$c['area']] ?? $c['area']) ?></span> <?= e($c['text']) ?></li><?php endforeach; ?></ul>
    <?php if (!empty($_GET['test'])): $live = Checker::live(); ?>
    <h3 class="int-h3">Live website (fetched just now)</h3>
    <?php foreach ($live['pages'] as $pg): ?>
    <h4 class="int-h4"><?= e($pg['label']) ?> · <a href="<?= e($pg['url']) ?>" target="_blank" rel="noopener"><?= e($pg['url']) ?><span class="sr-only"> (opens in a new tab)</span></a> · HTTP <?= (int) $pg['code'] ?></h4>
    <ul class="int-checks"><?php foreach ($pg['checks'] as [$lv, $tx]): ?><li><span class="pill <?= $lvl[$lv][0] ?>"><?= $lvl[$lv][1] ?></span> <?= e($tx) ?></li><?php endforeach; ?></ul>
    <?php endforeach; ?>
    <h4 class="int-h4">ads.txt · <a href="<?= e($live['adstxt']['url']) ?>" target="_blank" rel="noopener"><?= e($live['adstxt']['url']) ?><span class="sr-only"> (opens in a new tab)</span></a></h4>
    <ul class="int-checks"><li><?php $at = $live['adstxt']; ?><?= $at['code'] === 200 ? '<span class="pill p-pub">OK</span> Reachable (HTTP 200, ' . e($at['type']) . ')' : '<span class="pill ' . (Config::adsenseOn() ? 'p-rej">Error' : 'p-draft">Note') . '</span> HTTP ' . (int) $at['code'] . ($at['code'] === 404 ? ': no ads.txt is published' : '') ?>.</li>
      <?php if (Config::adsenseOn()): ?><li><?= $at['google'] ? '<span class="pill p-pub">OK</span> The AdSense line for ' . e(substr(Config::adsenseClient(), 3)) . ' is in the served file.' : '<span class="pill p-rej">Error</span> The served file has no line for ' . e(substr(Config::adsenseClient(), 3)) . '.' ?></li><?php endif; ?></ul>
    <?php foreach ($live['notes'] as $n): ?><p class="hint"><?= e($n) ?></p><?php endforeach; ?>
    <?php else: ?><p class="hint">“Test configuration” also fetches the homepage, the newest story and /ads.txt and counts what is really on the page.</p><?php endif; ?>
  </div>
</section>

<?php /* ======================================================== ADSENSE */ elseif ($tab === 'adsense'): $v = Config::area('adsense'); $txt = Config::get('int_ads_txt'); $phys = AdsTxt::physical(); $val = AdsTxt::validate($phys ?? $txt); ?>
<?= $formOpen('adsense', 'Google AdSense') ?>
  <p class="hint"><?= $lastTxt('adsense') ?>. The official AdSense code is added once to the &lt;head&gt; of public pages, never to admin pages, and not where ads are switched off (Advertising, a story's “No ads”).</p>
  <?= $field('adsense', 'int_adsense_on', $v) ?>
  <div class="set-grid int-grid"><?= $field('adsense', 'int_adsense_client', $v) ?><?= $field('adsense', 'int_adsense_status', $v) ?></div>
  <?= $field('adsense', 'int_adsense_auto', $v) ?>
  <?= $field('adsense', 'int_adsense_meta', $v) ?>
  <?= $field('adsense', 'int_adsense_consent', $v) ?>
  <?php if (Config::adsenseClient() !== ''): ?>
  <details class="int-pre"><summary>Code that is added</summary><pre class="int-code" tabindex="0">&lt;script async src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=<?= e(Config::adsenseClient()) ?>" crossorigin="anonymous"&gt;&lt;/script&gt;
<?= Config::on('int_adsense_meta') ? '&lt;meta name="google-adsense-account" content="' . e(Config::adsenseClient()) . '"&gt;' : '' ?></pre></details>
  <?php endif; ?>
  <p class="hint">Ad units for fixed places are created in <a href="ads.php">Ads</a> (type “Google AdSense ad unit”). Do not click your own ads or ask readers to click them: AdSense policies forbid it.</p>
<?= $formClose() ?>

<section class="panel" id="adstxt" aria-labelledby="adstxt-h" style="margin-top:16px">
  <div class="panel-head"><h2 class="panel-title" id="adstxt-h">ads.txt</h2><a class="btn sm ghost" style="margin-left:auto" href="<?= e(base_url('ads.txt')) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i><?= e(base_url('ads.txt')) ?><span class="sr-only"> (opens in a new tab)</span></a></div>
  <div class="panel-body form-stack">
    <p class="hint">Tells ad buyers which companies may sell ads on this website. Served at <code>/ads.txt</code>. One record per line: <code>domain, account ID, DIRECT or RESELLER, certification ID</code>. Lines starting with # are comments.</p>
    <?php if ($phys !== null): ?>
    <div class="alert alert-warning" role="status">A file <code>ads.txt</code> exists in the website folder. The web server sends that file, so the text below is not what visitors get.
      <form method="post" class="int-inline"><?= csrf_field() ?><input type="hidden" name="op" value="adstxt_import"><label class="ep-check"><input type="checkbox" name="confirm_replace" value="1"> Replace the text below with the file's <?= count(preg_split('/\R/', trim($phys)) ?: []) ?> lines</label> <button class="btn sm" type="submit">Import the file</button></form>
      <details><summary>Show the file</summary><pre class="int-code" tabindex="0"><?= e($phys) ?></pre></details></div>
    <?php endif; ?>
    <ul class="int-checks">
      <li><?= $val['records'] > 0 ? '<span class="pill p-pub">' . (int) $val['records'] . ' record' . ($val['records'] === 1 ? '' : 's') . '</span>' : '<span class="pill p-pend">Empty</span>' ?> <?= $phys === null ? ($txt === '' ? 'Nothing is published: /ads.txt answers 404.' : 'Published from the text below.') : 'From the file in the website folder.' ?></li>
      <?php foreach ($val['errors'] as $er): ?><li><span class="pill p-rej">Error</span> <?= e($er) ?></li><?php endforeach; ?>
      <?php foreach ($val['warnings'] as $w): ?><li><span class="pill p-pend">Warning</span> <?= e($w) ?></li><?php endforeach; ?>
      <?php if (Config::adsenseClient() !== ''): ?><li><?= AdsTxt::hasGoogleLine($phys ?? $txt) ? '<span class="pill p-pub">OK</span> The AdSense line for ' . e(substr(Config::adsenseClient(), 3)) . ' is there.' : '<span class="pill p-pend">Missing</span> No line for your AdSense account: <code>' . e(AdsTxt::googleLine()) . '</code>' ?></li><?php endif; ?>
    </ul>
    <?php if (Config::adsenseClient() !== '' && !AdsTxt::hasGoogleLine($txt)): ?>
    <form method="post" class="int-inline"><?= csrf_field() ?><input type="hidden" name="op" value="adstxt_google"><button class="btn sm" type="submit"><i class="fa-solid fa-plus" aria-hidden="true"></i>Add the AdSense line</button> <span class="hint">Adds one line at the end; no other line changes.</span></form>
    <?php endif; ?>
    <form method="post" class="form-stack" data-adstxt><?= csrf_field() ?><input type="hidden" name="op" value="save"><input type="hidden" name="area" value="adstxt"><input type="hidden" name="return" value="adsense">
      <label class="f-label-above" for="f-int_ads_txt">ads.txt content</label>
      <textarea id="f-int_ads_txt" name="int_ads_txt" rows="8" class="int-mono" spellcheck="false" data-original="<?= e($txt) ?>"><?= e($_POST['int_ads_txt'] ?? $txt) ?></textarea>
      <div class="int-save"><button class="btn" type="submit" data-adstxt-save><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save and publish ads.txt</button></div>
    </form>
  </div>
</section>

<?php /* ======================================================== ANALYTICS */ elseif ($tab === 'analytics'): $v = Config::area('analytics', false); ?>
<?= $formOpen('analytics', 'Google Analytics 4') ?>
  <p class="hint"><?= $lastTxt('analytics') ?>. The official Google tag (gtag.js) is loaded once on public pages and sends one page view per page load (this website has no client-side navigation). UTM and other campaign parameters stay in the address, so attribution works as usual. No personal data is sent by the CMS; admin pages are never tracked.</p>
  <?= $field('analytics', 'int_ga_on', $v) ?>
  <div class="set-grid int-grid"><?= $field('analytics', 'ga_measurement_id', $v) ?><?= $field('analytics', 'int_ga_consent', $v) ?></div>
  <p class="hint">Enhanced measurement (scrolls, outbound clicks, site search, file downloads) is switched on or off in Google Analytics → Admin → Data streams → Enhanced measurement; it needs no change here. <a href="help-google-analytics.php">Step-by-step guide: find your Measurement ID</a></p>
  <?= $field('analytics', 'google_ads_id', $v) ?>
  <?= $field('analytics', 'ga_api_secret', $v) ?>
  <?php if (Config::gaId() !== ''): ?>
  <details class="int-pre"><summary>Code that is added</summary><pre class="int-code" tabindex="0">&lt;script async src="https://www.googletagmanager.com/gtag/js?id=<?= e(Config::gaId()) ?>"&gt;&lt;/script&gt;
&lt;script&gt;
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());
  gtag('config', '<?= e(Config::gaId()) ?>');
&lt;/script&gt;</pre></details>
  <?php endif; ?>
  <p class="hint">This page does not show visitor numbers: that needs a separate, signed-in connection to the Google Analytics Data API. Open Google Analytics → Reports → Realtime to see the tag working.</p>
  <?php if (Config::gtmOn()): ?><div class="alert alert-warning" role="status">Tag Manager is on too. If its container has a GA4 tag for the same property, turn one of them off, or every page view counts twice.</div><?php endif; ?>
<?= $formClose() ?>

<?php /* ======================================================== GTM */ elseif ($tab === 'gtm'): $v = Config::area('gtm'); ?>
<?= $formOpen('gtm', 'Google Tag Manager') ?>
  <p class="hint"><?= $lastTxt('gtm') ?>. The container script goes into &lt;head&gt; and the &lt;noscript&gt; part right after &lt;body&gt;, once each, on public pages only.</p>
  <?= $field('gtm', 'int_gtm_on', $v) ?>
  <div class="set-grid int-grid"><?= $field('gtm', 'int_gtm_id', $v) ?><?= $field('gtm', 'int_gtm_consent', $v) ?></div>
  <?= $field('gtm', 'int_gtm_noscript', $v) ?>
  <div class="field"><label class="f-label-above" for="f-int_gtm_datalayer">Initial dataLayer values (JSON object)</label>
    <textarea id="f-int_gtm_datalayer" name="int_gtm_datalayer" rows="4" class="int-mono" spellcheck="false" aria-describedby="f-int_gtm_datalayer-h"><?= e((string) ($_POST['int_gtm_datalayer'] ?? $v['int_gtm_datalayer'])) ?></textarea>
    <p class="hint" id="f-int_gtm_datalayer-h"><?= e($help['int_gtm_datalayer']) ?></p></div>
  <?php if (Config::gaOn()): ?><div class="alert alert-warning" role="status">Google Analytics <?= e(Config::gaId()) ?> is installed directly as well. If the container also sends to it, turn one off, or page views count twice.</div><?php endif; ?>
<?= $formClose() ?>

<?php /* ======================================================== META TAGS (what the head carries) */ elseif ($tab === 'meta'):
    $metaRows = [];
    foreach (Config::verificationTags() as $mn => $mc) { $metaRows[] = [$mn, $mc, $mn === 'google-adsense-account' ? 'Google AdSense' : 'Verification', $mn === 'google-adsense-account' ? 'adsense' : 'verification']; }
    foreach (Snippets::all('head') as $sn) {
        if (!(int) $sn['is_active'] || !preg_match_all('#<meta\b[^>]*\b(?:name|property)\s*=\s*["\']([^"\']+)["\'][^>]*\bcontent\s*=\s*["\']([^"\']*)["\']#i', (string) $sn['code'], $mm, PREG_SET_ORDER)) { continue; }
        foreach ($mm as $x) { $metaRows[] = [$x[1], $x[2], 'Header code “' . $sn['name'] . '”', 'head']; }
    }
    $dupNames = array_keys(array_filter(array_count_values(array_map(static fn ($r) => strtolower($r[0]), $metaRows)), static fn ($n) => $n > 1)); ?>
<section class="panel" aria-labelledby="mt-h">
  <div class="panel-head"><h2 class="panel-title" id="mt-h">Meta tags added by integrations</h2>
    <a class="btn sm" style="margin-left:auto" href="<?= e($back('verification')) ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i>Verification codes</a>
    <a class="btn sm ghost" href="<?= e($back('head', ['new' => 1])) ?>#snippet-form"><i class="fa-solid fa-plus" aria-hidden="true"></i>Other meta tag</a></div>
  <div class="panel-body">
    <p class="hint">Every public page's &lt;head&gt; gets these, after the page's own SEO tags (title, description, canonical, Open Graph, X cards and JSON-LD come from the SEO settings and are not changed here). A verification tag only proves ownership once the service checks it.</p>
    <?php if ($dupNames !== []): ?><div class="alert alert-warning" role="status">The same meta tag appears more than once: <?= e(implode(', ', $dupNames)) ?>. Keep one, or the service may read the wrong value.</div><?php endif; ?>
    <div class="tbl-wrap"><table class="tbl-cards" data-nosort><caption class="sr-only">Meta tags</caption><thead><tr><th scope="col">Name</th><th scope="col">Content</th><th scope="col">From</th><th scope="col"><span class="sr-only">Copy</span></th></tr></thead><tbody>
      <?php if ($metaRows === []): ?><tr><td colspan="4" class="tbl-empty">No verification or custom meta tags yet.</td></tr><?php endif; ?>
      <?php foreach ($metaRows as [$mn, $mc, $from, $t]): $tagHtml = '<meta name="' . $mn . '" content="' . $mc . '">'; ?>
      <tr><td class="cell-main"><code><?= e($mn) ?></code></td><td class="int-break"><code><?= e($mc) ?></code></td><td><a href="<?= e($back($t)) ?>"><?= e($from) ?></a></td><td><button type="button" class="btn sm ghost" data-copy-text="<?= e($tagHtml) ?>"><i class="fa-solid fa-copy" aria-hidden="true"></i>Copy<span class="sr-only"> <?= e($mn) ?></span></button></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
  </div>
</section>

<?php /* ======================================================== VERIFICATION */ elseif ($tab === 'verification'): $v = Config::area('verification');
    $st = json_decode(Config::get('int_verify_status'), true) ?: [];
    $svc = ['google_site_verification' => ['google', 'Google Search Console', 'Search Console → Add property → URL prefix → HTML tag. Paste the code or the whole tag.', 'https://search.google.com/search-console'],
            'bing_site_verification' => ['bing', 'Bing Webmaster Tools', 'Settings → Verify ownership → HTML Meta Tag (msvalidate.01).', 'https://www.bing.com/webmasters'],
            'facebook_domain_verification' => ['meta', 'Meta (Facebook) domain verification', 'Business Settings → Brand safety → Domains → Meta-tag verification.', 'https://business.facebook.com/settings'],
            'int_verify_pinterest' => ['pinterest', 'Pinterest', 'Settings → Claimed accounts → Website → Add HTML tag (p:domain_verify).', 'https://www.pinterest.com/settings/claim'],
            'int_verify_yandex' => ['yandex', 'Yandex Webmaster', 'Add site → Meta tag (yandex-verification).', 'https://webmaster.yandex.com']];
    $stNames = ['not_started' => 'Not started', 'waiting' => 'Added, waiting for the service', 'verified' => 'Verified (confirmed in the service)', 'failed' => 'Failed in the service']; ?>
<?= $formOpen('verification', 'Search Console & website verification', 'verification') ?>
  <p class="hint"><?= $lastTxt('verification') ?>. Each code becomes a &lt;meta&gt; tag in the &lt;head&gt; of every public page (also when the emergency switch is on). Saving a code does not verify the website: press “Verify” in the service itself, then record the result here.</p>
  <?php foreach ($svc as $k => [$sk, $name, $how, $url]): $code = (string) $v[$k]; $metaName = ['google' => 'google-site-verification', 'bing' => 'msvalidate.01', 'meta' => 'facebook-domain-verification', 'pinterest' => 'p:domain_verify', 'yandex' => 'yandex-verification'][$sk]; ?>
  <fieldset class="int-fs"><legend><?= e($name) ?></legend>
    <div class="set-grid int-grid">
      <div class="field"><label class="f-label-above" for="f-<?= $k ?>">Verification code</label><input id="f-<?= $k ?>" name="<?= $k ?>" value="<?= e((string) ($_POST[$k] ?? $code)) ?>" spellcheck="false" autocomplete="off" aria-describedby="f-<?= $k ?>-h"><p class="hint" id="f-<?= $k ?>-h"><?= e($how) ?> <a href="<?= e($url) ?>" target="_blank" rel="noopener">Open<span class="sr-only"> <?= e($name) ?> (new tab)</span></a></p></div>
      <div class="field"><label class="f-label-above" for="vs-<?= $sk ?>">Status (your record)</label><select id="vs-<?= $sk ?>" name="vstatus[<?= $sk ?>]"><?php foreach ($stNames as $sv => $sl): ?><option value="<?= $sv ?>"<?= ($st[$sk] ?? ($code !== '' ? 'waiting' : 'not_started')) === $sv ? ' selected' : '' ?>><?= e($sl) ?></option><?php endforeach; ?></select></div>
    </div>
    <?php if ($code !== ''): $tagHtml = '<meta name="' . $metaName . '" content="' . $code . '">'; ?><p class="int-tagline"><code><?= e($tagHtml) ?></code> <button type="button" class="btn sm ghost" data-copy-text="<?= e($tagHtml) ?>"><i class="fa-solid fa-copy" aria-hidden="true"></i>Copy</button></p><?php endif; ?>
  </fieldset>
  <?php endforeach; ?>
  <div class="field"><label class="f-label-above" for="f-int_verify_files">Verification files (one per line: <code>filename | content</code>)</label>
    <textarea id="f-int_verify_files" name="int_verify_files" rows="3" class="int-mono" spellcheck="false" aria-describedby="vf-h"><?= e((string) ($_POST['int_verify_files'] ?? $v['int_verify_files'])) ?></textarea>
    <p class="hint" id="vf-h">For services that ask you to upload a file instead of a tag. Allowed names: google…html (Search Console “HTML file”), BingSiteAuth.xml, pinterest-…html, yandex_…html. Example: <code>google1234567890abcdef.html | google-site-verification: google1234567890abcdef.html</code></p></div>
  <?php if (Config::verificationFiles() !== []): ?><ul class="int-checks"><?php foreach (Config::verificationFiles() as $fn => $fc): ?><li><span class="pill p-pub">Served</span> <a href="<?= e(base_url($fn)) ?>" target="_blank" rel="noopener"><?= e(base_url($fn)) ?><span class="sr-only"> (new tab)</span></a></li><?php endforeach; ?></ul><?php endif; ?>
  <p class="hint">Other &lt;meta&gt; tags (for example a theme or app tag) go into <a href="<?= e($back('head')) ?>">Header code</a>: it checks that only head content is used.</p>
<?= $formClose() ?>

<?php /* ======================================================== ADVERTISING */ elseif ($tab === 'ads'): $v = Config::area('ads');
    $counts = []; foreach (App\Database::select("SELECT placement, COUNT(*) n, SUM(is_active = 1 AND (start_date IS NULL OR start_date <= CURDATE()) AND (end_date IS NULL OR end_date >= CURDATE())) live FROM advertisements GROUP BY placement") as $r) { $counts[(string) $r['placement']] = $r; } ?>
<?= $formOpen('ads', 'Advertising rules') ?>
  <p class="hint"><?= $lastTxt('ads') ?>. Individual ads (images, AdSense units, code) are managed in <a href="ads.php">Ads</a>. A story can switch ads off in its editor (Publish → “No ads on this story”).</p>
  <?= $field('ads', 'int_ads_on', $v) ?>
  <div class="set-grid int-grid"><?= $field('ads', 'int_ads_label', $v) ?><?= $field('ads', 'int_ads_exclude_cats', $v) ?></div>
  <fieldset class="int-fs"><legend>Automatic in-article ads</legend>
    <?= $field('ads', 'int_ads_inarticle_on', $v) ?>
    <div class="set-grid int-grid"><?= $field('ads', 'int_ads_inarticle_after', $v) ?><?= $field('ads', 'int_ads_inarticle_every', $v) ?><?= $field('ads', 'int_ads_inarticle_max', $v) ?><?= $field('ads', 'int_ads_inarticle_words', $v) ?></div>
    <p class="hint">Fewer, well-placed ads keep pages fast (Core Web Vitals) and within AdSense policy; repeated in-article ads only repeat image and AdSense units.</p>
  </fieldset>
<?= $formClose() ?>
<section class="panel" style="margin-top:16px" aria-labelledby="pl-h">
  <div class="panel-head"><h2 class="panel-title" id="pl-h">Placements</h2><a class="btn sm" style="margin-left:auto" href="ads.php"><i class="fa-solid fa-plus" aria-hidden="true"></i>Manage ads</a></div>
  <div class="panel-body tbl-wrap"><table class="tbl-cards" data-nosort><caption class="sr-only">Ad placements</caption><thead><tr><th scope="col">Placement</th><th scope="col">Area</th><th scope="col">Size</th><th scope="col" class="num">Ads</th><th scope="col" class="num">Showing now</th></tr></thead><tbody>
    <?php foreach (Ads::PLACEMENTS as $pk => [$area, $label, $size]): ?><tr><td class="cell-main"><?= e($label) ?> <code class="int-key"><?= e($pk) ?></code></td><td><?= e($area) ?></td><td><?= e($size) ?></td><td class="num"><?= (int) ($counts[$pk]['n'] ?? 0) ?></td><td class="num"><?= (int) ($counts[$pk]['live'] ?? 0) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
</section>

<?php /* ======================================================== CUSTOM CODE */ elseif (isset($codeTabs[$tab])):
    $place = $codeTabs[$tab];
    $list = $tab === 'body' ? array_merge(Snippets::all('body_open')) : Snippets::all($place);
    $editId = (int) ($_GET['edit'] ?? 0);
    $editing = $snippetForm ?? ($editId > 0 ? Snippets::find($editId) : null) ?? (isset($_GET['new']) ? Snippets::blank($place) : null);
    $intro = ['head' => 'Code entered here will be inserted inside the website\'s <head> section: meta tags, JSON-LD, CSS, preconnect hints and scripts that must load early.',
              'body' => 'Code entered here will be inserted right after the opening <body> tag (for example the Tag Manager <noscript> part, tracking pixels, small HTML widgets). For code at the end of the page, choose “Right before </body>” or use Footer code.',
              'footer' => 'Code entered here will be inserted right before the closing </body> tag: chat widgets, conversion scripts and other code that should not delay the page.'][$tab]; ?>
<div class="alert alert-info int-note" role="note"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> <?= e($intro) ?> It is printed exactly as written (it has to run), only on public pages, and only admins can change it. Every version is kept in the activity log.</div>
<?php if ($editing !== null): $f = $editing; $fid = (int) ($f['id'] ?? 0); $pg = $f['pages'] === 'all' ? [] : explode(',', (string) $f['pages']); $dv = $f['devices'] === 'all' ? array_keys(Snippets::DEVICES) : explode(',', (string) $f['devices']); ?>
<form method="post" class="panel int-form" id="snippet-form" novalidate>
  <?= csrf_field() ?><input type="hidden" name="op" value="snippet_save"><input type="hidden" name="id" value="<?= $fid ?>">
  <div class="panel-head"><h2 class="panel-title"><?= $fid > 0 ? 'Edit “' . e((string) $f['name']) . '”' : 'New code' ?></h2>
    <?php if ($fid > 0): ?><span class="hint" style="margin-left:auto">Version <?= (int) ($f['version'] ?? 1) ?> · <?= e(fmt_date((string) ($f['updated_at'] ?? ''), 'j M Y, g:i A')) ?> · <a href="<?= e($back('logs', ['area' => 'snippet', 'ref' => $fid])) ?>">History</a></span><?php endif; ?></div>
  <div class="panel-body form-stack">
    <div class="set-grid int-grid">
      <div class="field"><label class="f-label-above" for="s-name">Name <span class="req" aria-hidden="true">*</span></label><input id="s-name" name="name" maxlength="120" required value="<?= e((string) $f['name']) ?>" placeholder="e.g. Meta Pixel"></div>
      <div class="field"><label class="f-label-above" for="s-place">Placement</label><select id="s-place" name="placement"><?php foreach (Snippets::PLACEMENTS as $pk => $pl): ?><option value="<?= $pk ?>"<?= $f['placement'] === $pk ? ' selected' : '' ?>><?= e($pl) ?></option><?php endforeach; ?></select></div>
    </div>
    <div class="field"><label class="f-label-above" for="s-desc">Description</label><input id="s-desc" name="description" maxlength="255" value="<?= e((string) ($f['description'] ?? '')) ?>" placeholder="What it is for, who asked for it"></div>
    <div class="field"><div class="f-head"><label for="s-code">Code <span class="req" aria-hidden="true">*</span></label>
      <span class="int-ed-tools"><button type="button" class="btn sm ghost" data-ed="format"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>Format</button><button type="button" class="btn sm ghost" data-ed="copy"><i class="fa-solid fa-copy" aria-hidden="true"></i>Copy</button><button type="button" class="btn sm ghost" data-ed="clear"><i class="fa-solid fa-eraser" aria-hidden="true"></i>Clear</button></span></div>
      <textarea id="s-code" name="code" rows="14" class="int-mono" spellcheck="false" data-code-editor aria-describedby="s-code-h"><?= e((string) $f['code']) ?></textarea>
      <p class="hint" id="s-code-h">Paste the code exactly as the service gives it. Detected: <span data-kinds><?= e(implode(', ', Snippets::kinds((string) $f['code']))) ?></span>.</p></div>
    <fieldset class="int-fs"><legend>Where it runs</legend>
      <label class="ep-check"><input type="checkbox" name="pages_all" value="1"<?= $pg === [] ? ' checked' : '' ?> data-pages-all> Entire public website</label>
      <div class="int-checkgrid" data-pages><?php foreach (Snippets::PAGES as $pk => $pl): ?><label class="ep-check"><input type="checkbox" name="pages[]" value="<?= $pk ?>"<?= in_array($pk, $pg, true) ? ' checked' : '' ?>> <?= e($pl) ?></label><?php endforeach; ?></div>
      <div class="set-grid int-grid">
        <div class="field"><label class="f-label-above" for="s-arts">Only these stories (IDs)</label><input id="s-arts" name="article_ids" value="<?= e((string) ($f['article_ids'] ?? '')) ?>" placeholder="e.g. 45, 61" aria-describedby="s-tg-h"></div>
        <div class="field"><label class="f-label-above" for="s-cats">Only these categories (IDs)</label><input id="s-cats" name="category_ids" value="<?= e((string) ($f['category_ids'] ?? '')) ?>" placeholder="e.g. 3, 7" aria-describedby="s-tg-h"></div>
      </div>
      <p class="hint" id="s-tg-h">With IDs, the code runs only on those stories, those category pages and stories in those categories. Never on admin pages, sign-in, the installer, the API<?= Config::on('int_skip_preview') ? ' or previews' : '' ?>.</p>
      <div><span class="f-label-above">Devices</span><div class="int-checkgrid"><?php foreach (Snippets::DEVICES as $dk => $dl): ?><label class="ep-check"><input type="checkbox" name="devices[]" value="<?= $dk ?>"<?= in_array($dk, $dv, true) ? ' checked' : '' ?>> <?= e($dl) ?></label><?php endforeach; ?></div>
        <p class="hint">Decided by screen width in the browser (not by guessing from the browser name). Code limited to some devices runs after the page has loaded.</p></div>
    </fieldset>
    <div class="set-grid int-grid">
      <div class="field"><label class="f-label-above" for="s-consent">Consent</label><select id="s-consent" name="consent"><?php foreach (Snippets::CONSENTS as $ck => $cl): ?><option value="<?= $ck ?>"<?= $f['consent'] === $ck ? ' selected' : '' ?>><?= e($cl) ?></option><?php endforeach; ?></select>
        <p class="hint"><?= Config::consentOn() ? 'Code that needs consent waits until the visitor accepts that category.' : 'The cookie banner is off, so this setting has no effect yet.' ?></p></div>
      <div class="field"><label class="f-label-above" for="s-load">Script loading</label><select id="s-load" name="loading"><?php foreach (Snippets::LOADING as $lk => $ll): ?><option value="<?= $lk ?>"<?= $f['loading'] === $lk ? ' selected' : '' ?>><?= e($ll) ?></option><?php endforeach; ?></select>
        <p class="hint">Keep “As written” unless the vendor says so: some code must run in order.</p></div>
      <div class="field"><label class="f-label-above" for="s-prio">Priority</label><input id="s-prio" type="number" name="priority" min="0" max="999" value="<?= (int) $f['priority'] ?>"><p class="hint">Lower numbers run first within the same placement.</p></div>
    </div>
    <label class="switch int-active" for="s-active"><input type="checkbox" id="s-active" name="is_active" value="1"<?= (int) $f['is_active'] ? ' checked' : '' ?>><span class="track" aria-hidden="true"></span>Active</label>
    <label class="ep-check int-trust" data-trust hidden><input type="checkbox" name="confirm_exec" value="1"> I trust this code. It runs JavaScript on readers' pages, can read what they see and type there, and can send it elsewhere.</label>
    <?php if (trim((string) $f['code']) !== '' && $fid > 0): ?>
    <details class="int-pre"><summary>Preview: what a matching page receives</summary><pre class="int-code" tabindex="0"><?= e(Render::previewSnippet($f)) ?></pre></details>
    <?php endif; ?>
    <div class="int-save"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save</button><a class="btn ghost" href="<?= e($back($tab)) ?>">Cancel</a></div>
  </div>
</form>
<?php endif; ?>
<section class="panel" style="margin-top:16px" aria-labelledby="sl-h">
  <div class="panel-head"><h2 class="panel-title" id="sl-h"><?= e($tabs[$tab][0]) ?> (<?= count($list) ?>)</h2>
    <a class="btn sm" style="margin-left:auto" href="<?= e($back($tab, ['new' => 1])) ?>#snippet-form"><i class="fa-solid fa-plus" aria-hidden="true"></i>Add code</a></div>
  <div class="panel-body tbl-wrap"><table class="tbl-cards" data-nosort><caption class="sr-only"><?= e($tabs[$tab][0]) ?></caption>
    <thead><tr><th scope="col">Name</th><th scope="col">Contains</th><th scope="col">Runs on</th><th scope="col">Consent</th><th scope="col">Status</th><th scope="col">Last change</th><th scope="col">Actions</th></tr></thead><tbody>
    <?php if ($list === []): ?><tr><td colspan="7" class="tbl-empty">No code here yet. “Add code” to paste a verification tag, a pixel or a widget.</td></tr><?php endif; ?>
    <?php foreach ($list as $s): ?>
    <tr><td class="cell-main"><strong><?= e((string) $s['name']) ?></strong><?= $s['description'] ? '<div class="cm-adm-small">' . e((string) $s['description']) . '</div>' : '' ?><div class="cm-adm-small"><?= e(Snippets::PLACEMENTS[$s['placement']]) ?> · priority <?= (int) $s['priority'] ?> · v<?= (int) $s['version'] ?></div></td>
      <td><?= e(implode(', ', Snippets::kinds((string) $s['code']))) ?></td>
      <td><?= $s['pages'] === 'all' ? 'Whole site' : e(implode(', ', array_map(static fn ($p) => Snippets::PAGES[$p] ?? $p, explode(',', (string) $s['pages'])))) ?><?= $s['article_ids'] || $s['category_ids'] ? '<div class="cm-adm-small">selected stories / categories</div>' : '' ?><?= $s['devices'] !== 'all' ? '<div class="cm-adm-small">' . e(ucwords(str_replace(',', ', ', (string) $s['devices']))) . '</div>' : '' ?></td>
      <td><?= e(ucfirst((string) $s['consent'])) ?></td>
      <td><?= (int) $s['is_active'] ? '<span class="pill p-pub">Active</span>' : '<span class="pill p-draft">Off</span>' ?></td>
      <td class="cm-adm-small"><?= e(fmt_date((string) $s['updated_at'], 'j M Y, g:i A')) ?><br><?= e((string) ($s['updated_name'] ?? '')) ?></td>
      <td><div class="cm-adm-acts">
        <a class="btn sm ghost" href="<?= e($back($tab, ['edit' => (int) $s['id']])) ?>#snippet-form"><i class="fa-solid fa-pen" aria-hidden="true"></i>Edit<span class="sr-only"> <?= e((string) $s['name']) ?></span></a>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="op" value="snippet_toggle"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>"><button class="btn sm ghost" type="submit"<?= !(int) $s['is_active'] && preg_match('#<(script|iframe)\b#i', (string) $s['code']) ? ' data-confirm="Switch on “' . e((string) $s['name']) . '”? Its JavaScript runs on readers\' pages."' : '' ?>><?= (int) $s['is_active'] ? 'Turn off' : 'Turn on' ?><span class="sr-only"> <?= e((string) $s['name']) ?></span></button></form>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="op" value="snippet_delete"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>"><button class="btn sm danger" type="submit" data-confirm="Delete “<?= e((string) $s['name']) ?>”? Its last version stays in the activity log."><i class="fa-solid fa-trash" aria-hidden="true"></i><span class="sr-only">Delete <?= e((string) $s['name']) ?></span></button></form>
      </div></td></tr>
    <?php endforeach; ?>
  </tbody></table></div>
  <?php if ($tab === 'body'): $closing = Snippets::all('body_close'); if ($closing !== []): ?><p class="hint" style="padding:0 16px 16px">“Right before &lt;/body&gt;” code (<?= count($closing) ?>) is listed under <a href="<?= e($back('footer')) ?>">Footer code</a>.</p><?php endif; endif; ?>
</section>

<?php /* ======================================================== CONSENT */ elseif ($tab === 'consent'): $v = Config::area('consent'); ?>
<?= $formOpen('consent', 'Cookie consent & privacy') ?>
  <p class="hint"><?= $lastTxt('consent') ?>. The banner sends the visitor's choice to Google Consent Mode v2 (ad_storage, ad_user_data, ad_personalization, analytics_storage) and runs code marked as needing consent only after it is given. The choice is kept for 180 days in the visitor's browser; “Cookie preferences” in the footer reopens it.</p>
  <?= $field('consent', 'int_consent_on', $v) ?>
  <div class="set-grid int-grid"><?= $field('consent', 'int_consent_title', $v) ?><?= $field('consent', 'int_consent_policy', $v) ?></div>
  <?= $field('consent', 'int_consent_text', $v) ?>
  <div class="set-grid int-grid"><?= $field('consent', 'int_consent_functional', $v) ?><?= $field('consent', 'int_consent_version', $v) ?></div>
  <div class="alert alert-info" role="note">For visitors in the EEA, the UK and Switzerland, Google requires publishers using AdSense to use a Google-certified consent management platform (IAB TCF), such as AdSense → Privacy &amp; messaging. This banner is not certified. If you have readers there, set up Google's message and keep AdSense on “Show non-personalised ads” or “Wait” here.</div>
<?= $formClose() ?>

<?php /* ======================================================== ADVANCED */ elseif ($tab === 'advanced'): $v = Config::area('advanced'); ?>
<?= $formOpen('advanced', 'Advanced settings') ?>
  <p class="hint"><?= $lastTxt('advanced') ?>.</p>
  <?= $field('advanced', 'int_kill', $v) ?>
  <div class="set-grid int-grid"><?= $field('advanced', 'int_skip_preview', $v) ?><?= $field('advanced', 'int_skip_errors', $v) ?></div>
  <fieldset class="int-fs"><legend>Content Security Policy</legend>
    <?= $field('advanced', 'int_csp_snippet_hosts', $v) ?>
    <div class="set-grid int-grid"><?= $field('advanced', 'int_csp_script', $v) ?><?= $field('advanced', 'int_csp_frame', $v) ?><?= $field('advanced', 'int_csp_connect', $v) ?></div>
    <p class="hint">AdSense and Tag Manager hosts are added automatically while they are on. Admin pages keep the strict policy.</p>
    <details class="int-pre"><summary>Policy sent with public pages now</summary><pre class="int-code" tabindex="0"><?= e(str_replace('; ', ";\n", Csp::header(true))) ?></pre></details>
  </fieldset>
  <fieldset class="int-fs"><legend>Script loading</legend>
    <p class="hint">Built-in integrations follow the vendors' instructions (AdSense, gtag.js and Tag Manager load asynchronously). Each custom code entry has its own “Script loading” and “Consent” settings; async or defer is never added automatically, because some code must run in order. Every external script is loaded once per page, even when pasted twice.</p>
  </fieldset>
<?= $formClose() ?>

<?php /* ======================================================== LOGS */ elseif ($tab === 'logs'):
    $lf = ['area' => (string) ($_GET['area'] ?? ''), 'ref' => (int) ($_GET['ref'] ?? 0)];
    $total = Log::search($lf, 1, 0)['total'];
    $pg = paginate($total, 25, [25, 50, 100]);
    $log = Log::search($lf, $pg['per_page'], $pg['offset']);
    $diff = static function (?string $b, ?string $a): string {
        $bb = json_decode((string) $b, true) ?: [];
        $aa = json_decode((string) $a, true) ?: [];
        $out = '';
        foreach (array_unique(array_merge(array_keys($bb), array_keys($aa))) as $k) {
            $x = (string) json_encode($bb[$k] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $y = (string) json_encode($aa[$k] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($x === $y) { continue; }
            $out .= '<tr><th scope="row">' . e((string) $k) . '</th><td><pre class="int-code">' . e(mb_strimwidth(trim($x, '"'), 0, 4000, '…')) . '</pre></td><td><pre class="int-code">' . e(mb_strimwidth(trim($y, '"'), 0, 4000, '…')) . '</pre></td></tr>';
        }
        return $out === '' ? '<p class="hint">No stored values.</p>' : '<div class="tbl-wrap"><table class="int-diff" data-nosort><thead><tr><th scope="col">Setting</th><th scope="col">Before</th><th scope="col">After</th></tr></thead><tbody>' . $out . '</tbody></table></div>';
    }; ?>
<form method="get" class="panel lb-filters" role="search" aria-label="Filter the activity log"><input type="hidden" name="tab" value="logs">
  <div class="panel-body lb-filter-row">
    <label class="f-label">Section<select name="area"><option value="">All</option><?php foreach (Config::AREA_LABELS as $ak => $al): ?><option value="<?= $ak ?>"<?= $lf['area'] === $ak ? ' selected' : '' ?>><?= e($al) ?></option><?php endforeach; ?></select></label>
    <?php if ($lf['ref']): ?><input type="hidden" name="ref" value="<?= $lf['ref'] ?>"><?php endif; ?>
    <div class="lb-filter-go"><button class="btn sm" type="submit"><i class="fa-solid fa-filter" aria-hidden="true"></i>Apply</button><?php if ($lf['area'] !== '' || $lf['ref']): ?><a class="btn sm ghost" href="<?= e($back('logs')) ?>">Clear</a><?php endif; ?></div>
  </div>
</form>
<section class="panel" aria-labelledby="log-h">
  <div class="panel-head"><h2 class="panel-title" id="log-h">Activity log<?= $lf['ref'] ? ' · #' . $lf['ref'] : '' ?></h2></div>
  <p class="hint" style="padding:12px 16px 0">Secrets (API keys) are never written here. Restore puts a recorded version back; restored custom code and ads start switched off.</p>
  <ol class="int-log">
    <?php if ($log['rows'] === []): ?><li class="muted" style="padding:24px">No changes recorded yet.</li><?php endif; ?>
    <?php foreach ($log['rows'] as $r): $canRestore = ($r['action'] === 'deleted' ? $r['before_json'] : $r['after_json']) !== null && $r['action'] !== 'restored'; ?>
    <li class="int-log-i">
      <div class="int-log-m"><span class="pill"><?= e(Config::AREA_LABELS[$r['area']] ?? $r['area']) ?></span> <span class="pill <?= $r['action'] === 'deleted' || $r['action'] === 'disabled' ? 'p-rej' : ($r['action'] === 'enabled' || $r['action'] === 'created' ? 'p-pub' : '') ?>"><?= e(Log::ACTIONS[$r['action']] ?? $r['action']) ?></span>
        <time datetime="<?= e(date('c', (int) strtotime((string) $r['created_at']))) ?>"><?= e(fmt_date((string) $r['created_at'], 'j M Y, g:i:s A')) ?></time> · <?= e((string) ($r['user_name'] ?? 'System')) ?> · #<?= (int) $r['id'] ?></div>
      <p class="int-log-s"><?= e((string) $r['summary']) ?></p>
      <?php if ($r['before_json'] !== null || $r['after_json'] !== null): ?><details><summary>Show the change</summary><?= $diff($r['before_json'], $r['after_json']) ?></details><?php endif; ?>
      <?php if ($canRestore): ?><form method="post" class="int-inline"><?= csrf_field() ?><input type="hidden" name="op" value="restore"><input type="hidden" name="log" value="<?= (int) $r['id'] ?>"><button class="btn sm ghost" type="submit" data-confirm="Restore the configuration recorded in entry #<?= (int) $r['id'] ?>?"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i><?= $r['action'] === 'deleted' ? 'Restore the deleted version' : 'Restore this version' ?></button></form><?php endif; ?>
    </li>
    <?php endforeach; ?>
  </ol>
  <?= admin_pager_bar($pg, 'integrations.php', 'entries', [25, 50, 100]) ?>
</section>
<?php endif; ?>

<script src="<?= $cm('codemirror/codemirror.min.js') ?>" defer></script>
<script src="<?= $cm('js-beautify/beautify-html.min.js') ?>" defer></script>
<script src="integrations.js?v=<?= (int) @filemtime(__DIR__ . '/integrations.js') ?>" defer></script>
<?php require __DIR__ . '/includes/foot.php';
