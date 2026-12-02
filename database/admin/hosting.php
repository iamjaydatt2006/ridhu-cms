<?php

declare(strict_types=1);

/**
 * Hosting & Server (admin only): compatibility checks for this host (App\HostingCheck) with how to fix each problem
 * in hPanel / cPanel, the cron jobs to add, the web cron address, and the outgoing email (SMTP) settings with a test.
 */
require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Hosting;
use App\HostingCheck;
use App\Mailer;
use App\Settings;
use App\TrustedProxies;

Auth::requireRole('admin');

$mailErr = [];
$mailIn = null;
$proxyIn = null;
$proxyErr = [];
$cronLog = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    $msg = '';
    $kind = 'success';
    switch ((string) ($_POST['action'] ?? '')) {
        case 'http_checks':
            $r = HostingCheck::httpChecks();
            $bad = count(array_filter($r['checks'], static fn ($c) => $c[1] === HostingCheck::FAIL));
            $msg = $bad === 0 ? 'Web server checks finished: no problems.' : 'Web server checks finished: ' . $bad . ' problem(s), see “Web server”.';
            $kind = $bad === 0 ? 'success' : 'error';
            break;
        case 'cron_on':
        case 'cron_renew':
            Hosting::cronToken($_POST['action'] === 'cron_renew' || (string) (Settings::raw('cron_token') ?? '') === '');
            $msg = $_POST['action'] === 'cron_renew' ? 'A new web cron address was made; the old one no longer works. Update your cron job.' : 'The web cron address is on.';
            break;
        case 'cron_off':
            Settings::set('cron_token', '');
            $msg = 'The web cron address is off (cron.php answers 403). The command-line cron is not affected.';
            break;
        case 'cron_run':
            session_write_close();
            $r = App\Cron::run(['web' => true]);
            @session_start();
            $cronLog = $r['log'];
            $msg = $r['locked'] ? 'A cron run is already working; try again in a minute.' : 'Scheduled tasks ran in ' . $r['seconds'] . ' s' . ($r['skipped'] !== [] ? ' (waiting for a command-line run: ' . implode(', ', $r['skipped']) . ')' : '') . '.';
            break;
        case 'mail_save':
            $mailIn = $_POST;
            $r = Mailer::saveFile([
                'host' => $_POST['host'] ?? '', 'port' => $_POST['port'] ?? '', 'encryption' => $_POST['encryption'] ?? 'ssl',
                'username' => $_POST['username'] ?? '', 'password' => (string) ($_POST['password'] ?? ''), 'keep_password' => !empty($_POST['keep_password']),
                'from_email' => $_POST['from_email'] ?? '', 'from_name' => $_POST['from_name'] ?? '',
            ]);
            if ($r['ok']) {
                App\SeoLog::add('info', 'settings', 'Outgoing email (SMTP) settings saved by ' . (Auth::user()['username'] ?? 'an administrator'));
                $msg = 'Email settings saved. Send a test email to check them.';
                $mailIn = null;
            } else {
                $mailErr = $r['errors'];
                $msg = $mailErr['_'] ?? 'Check the highlighted email settings.';
                $kind = 'error';
            }
            break;
        case 'proxy_save':
        case 'proxy_cloudflare':
        case 'proxy_clear':
            $who = (string) (Auth::user()['username'] ?? 'an administrator');
            if ($_POST['action'] === 'proxy_cloudflare') {
                session_write_close();
                $cf = TrustedProxies::cloudflare();
                @session_start();
                if (!$cf['ok']) {
                    $msg = $cf['error'];
                    $kind = 'error';
                    break;
                }
                $r = TrustedProxies::save($cf['ranges'], $who, true);
            } elseif ($_POST['action'] === 'proxy_clear') {
                $r = TrustedProxies::save([], $who, false);
            } else {
                $proxyIn = mb_substr((string) ($_POST['ranges'] ?? ''), 0, 20000);
                $r = TrustedProxies::save(preg_split('/[\s,]+/', $proxyIn) ?: [], $who, false);
            }
            if ($r['ok']) {
                $proxyIn = null;
                App\SeoLog::add('info', 'settings', 'Trusted proxies set to ' . count($r['saved']) . ' range(s) by ' . $who . ($_POST['action'] === 'proxy_cloudflare' ? ' (Cloudflare)' : ''));
                $msg = $r['saved'] === [] ? 'No proxy is trusted now: every visitor is identified by the connecting address.' : count($r['saved']) . ' trusted proxy range(s) saved.';
            } else {
                $proxyErr = $r['errors'];
                $msg = 'Nothing was saved. ' . implode(' ', array_slice($r['errors'], 0, 5)) . (count($r['errors']) > 5 ? ' …' : '');
                $kind = 'error';
            }
            break;
        case 'mail_delete':
            $msg = Mailer::deleteFile() ? 'The SMTP settings saved here were removed.' : 'config/mail.php could not be deleted.';
            break;
        case 'mail_test':
            $to = trim((string) ($_POST['to'] ?? ''));
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $msg = 'Enter the address to send the test email to.';
                $kind = 'error';
                break;
            }
            session_write_close();
            $r = Mailer::send($to, 'Test email from ' . site_name(), "This is a test email from " . site_name() . " (" . base_url() . ").\n\nIf you can read it, outgoing email works: " . Mailer::describe() . ".\n\nSent on " . date('j M Y, H:i T') . '.');
            @session_start();
            Settings::set('mail_test_last', (string) json_encode(['at' => date('c'), 'ok' => $r['ok'], 'error' => $r['error'], 'transport' => $r['transport']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $msg = $r['ok'] ? 'The mail server accepted the test email for ' . $to . ' (' . $r['transport'] . '). Check that inbox, and the spam folder.' : 'The test email failed: ' . $r['error'];
            $kind = $r['ok'] ? 'success' : 'error';
            break;
    }
    if ($mailErr === [] && $proxyErr === [] && $cronLog === null) {
        $_SESSION['_admin_flash'] = [$kind, $msg];
        $act = (string) ($_POST['action'] ?? '');
        redirect(base_url('admin/hosting.php') . ($act === 'http_checks' ? '#web' : (str_starts_with($act, 'mail') ? '#email' : (str_starts_with($act, 'cron') ? '#cron' : (str_starts_with($act, 'proxy') ? '#proxies' : '')))));
    }
    $flash = [$kind, $msg];
}
$flash ??= $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$groups = HostingCheck::report();
$t = HostingCheck::tally($groups);
$http = HostingCheck::lastHttp();
$panel = Hosting::panelName();
$tok = (string) (Settings::raw('cron_token') ?? '');
$mc = Mailer::config();
$src = Mailer::source();
$mv = $mailIn ?? ($src === 'none' ? ['host' => '', 'port' => '465', 'encryption' => 'ssl', 'username' => '', 'from_email' => '', 'from_name' => ''] : $mc);
$hasPass = $src !== 'none' && $mc['password'] !== '';
$labels = [HostingCheck::PASS => ['p-pub', 'Pass'], HostingCheck::WARN => ['p-pend', 'Warning'], HostingCheck::FAIL => ['p-rej', 'Fail'], HostingCheck::INFO => ['p-draft', 'Info']];
$me = Auth::user();
$pxSaved = TrustedProxies::saved();
$pxCfg = array_values(array_filter((array) config('app.trusted_proxies', []), 'is_string'));
$pxRemote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$pxFwd = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
$pxCf = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
$pxStats = App\DbStats::summary(24);
$fe = static fn (string $k): string => isset($mailErr[$k]) ? '<p class="hs-err" id="hs-e-' . e($k) . '">' . e($mailErr[$k]) . '</p>' : '';
$fa = static fn (string $k): string => isset($mailErr[$k]) ? ' aria-invalid="true" aria-describedby="hs-e-' . e($k) . '"' : '';

$adminTitle  = 'Hosting & Server';
$adminActive = 'hosting';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head"><div><h1>Hosting &amp; Server</h1><p>What this server offers and what <?= e(cms_name()) ?> needs, with how to fix each problem in <?= e($panel) ?>. Read from this server just now.</p></div></div>
<?php if ($flash): [$fk, $fm] = is_array($flash) ? $flash : ['success', (string) $flash]; ?><div class="alert alert-<?= $fk === 'error' ? 'danger' : 'success' ?>" role="<?= $fk === 'error' ? 'alert' : 'status' ?>"><?= e((string) $fm) ?></div><?php endif; ?>

<section class="panel hs-summary" aria-label="Summary">
  <div class="panel-body hs-tally">
    <span><span class="pill p-pub">Pass</span> <?= (int) $t['pass'] ?></span>
    <span><span class="pill p-pend">Warning</span> <?= (int) $t['warn'] ?></span>
    <span><span class="pill p-rej">Fail</span> <?= (int) $t['fail'] ?></span>
    <span class="hint"><?= e(Hosting::webServer()) ?> · PHP <?= e(PHP_VERSION) ?> · <?= e($panel) ?></span>
    <form method="post" class="hs-inline"><?= csrf_field() ?><input type="hidden" name="action" value="http_checks"><button class="btn" type="submit" data-busy-label="Checking"><i class="fa-solid fa-globe" aria-hidden="true"></i>Run web server checks</button></form>
    <?php if ($http !== null): ?><span class="hint">Last web server check: <?= e(fmt_date((string) $http['at'], 'j M Y, H:i')) ?></span><?php endif; ?>
  </div>
</section>

<div class="sys-grid hs-grid">
  <?php foreach ($groups as $group => $rows): $gid = 'hs-' . substr(md5($group), 0, 8); ?>
  <section class="panel" aria-labelledby="<?= $gid ?>"<?= $group === 'Web server' ? ' id="web"' : '' ?>>
    <div class="panel-head"><h2 class="panel-title" id="<?= $gid ?>"><?= e($group) ?></h2></div>
    <ul class="list-r sys-list"><?php foreach ($rows as [$n, $s, $d, $fix]): ?>
      <li><span class="tx"><?= e($n) ?><small><?= e($d) ?></small><?php if ($fix !== ''): ?><small class="hs-fix"><b>How to fix:</b> <?= e($fix) ?></small><?php endif; ?></span><span class="pill <?= $labels[$s][0] ?>"><?= $labels[$s][1] ?></span></li>
    <?php endforeach; ?></ul>
  </section>
  <?php endforeach; ?>
</div>

<section class="panel" id="cron" aria-labelledby="hs-cron">
  <div class="panel-head"><h2 class="panel-title" id="hs-cron">Cron jobs</h2></div>
  <div class="panel-body form-stack">
    <p>Scheduled tasks (publishing, push notifications, scheduled backups, update checks, sitemaps, cleanup) run from a cron job every minute. A run never overlaps the previous one.</p>
    <h3 class="sub-h">Recommended: command-line cron</h3>
    <?php if ($panel === 'hPanel'): ?>
    <p>In hPanel → Websites → Manage → Advanced → Cron Jobs: choose the type <b>PHP</b>, paste this path as “Command to run”, and choose “Every minute” (or * in every schedule field). Hostinger's cron schedule uses UTC; that does not matter here, the CMS keeps its own time zone.</p>
    <pre class="sys-cmd" tabindex="0"><?= e(Hosting::cronScript()) ?></pre>
    <p><button type="button" class="btn sm ghost" data-copy-text="<?= e(Hosting::cronScript()) ?>"><i class="fa-solid fa-copy" aria-hidden="true"></i>Copy path</button></p>
    <p>Or the type <b>Custom</b> with this command (no output, so no log entries every minute):</p>
    <?php else: ?>
    <p>In <?= e($panel) ?> → Cron Jobs, add a job for every minute (* * * * *) with this command:</p>
    <?php endif; ?>
    <pre class="sys-cmd" tabindex="0" id="hs-cmd-cli"><?= e(Hosting::cronCommand()) ?></pre>
    <p><button type="button" class="btn sm ghost" data-copy-text="<?= e(Hosting::cronCommand()) ?>"><i class="fa-solid fa-copy" aria-hidden="true"></i>Copy command</button>
      <span class="hint">If the panel's PHP is another version, use the path of PHP <?= e(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION) ?> it lists (for example /opt/alt/php<?= e(PHP_MAJOR_VERSION . PHP_MINOR_VERSION) ?>/usr/bin/php).</span></p>
    <h3 class="sub-h">Alternative: web cron</h3>
    <p>For hosts without command-line cron, or an external cron service. It has PHP's time limit, so a scheduled backup waits for a command-line run when the limit is short.<?= $panel === 'hPanel' ? ' hPanel’s own Cron Jobs do not accept the special characters of this command: on Hostinger use the PHP cron above, and the address only with an external cron service.' : '' ?></p>
    <?php if ($tok !== ''): ?>
    <pre class="sys-cmd" tabindex="0"><?= e(Hosting::cronWebCommand()) ?></pre>
    <p><button type="button" class="btn sm ghost" data-copy-text="<?= e(Hosting::cronWebCommand()) ?>"><i class="fa-solid fa-copy" aria-hidden="true"></i>Copy command</button>
      <button type="button" class="btn sm ghost" data-copy-text="<?= e(Hosting::cronUrl()) ?>"><i class="fa-solid fa-link" aria-hidden="true"></i>Copy the address only</button></p>
    <p class="hint">Keep the address secret: anyone with it can start the scheduled tasks (nothing else).</p>
    <div class="btn-group">
      <form method="post" data-confirm="Make a new address? The current one stops working at once."><?= csrf_field() ?><input type="hidden" name="action" value="cron_renew"><button class="btn sm ghost" type="submit">New secret address</button></form>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="cron_off"><button class="btn sm ghost" type="submit">Turn the web cron off</button></form>
    </div>
    <?php else: ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="cron_on"><button class="btn sm" type="submit"><i class="fa-solid fa-link" aria-hidden="true"></i>Turn on the web cron address</button></form>
    <?php endif; ?>
    <h3 class="sub-h">Run now</h3>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="cron_run"><button class="btn sm ghost" type="submit" data-busy-label="Running"><i class="fa-solid fa-play" aria-hidden="true"></i>Run the scheduled tasks now</button></form>
    <?php if ($cronLog !== null): ?><pre class="sys-cmd hs-log" tabindex="0" aria-label="Output of the run"><?= e(implode("\n", $cronLog)) ?></pre><?php endif; ?>
  </div>
</section>

<section class="panel" id="proxies" aria-labelledby="hs-px">
  <div class="panel-head"><h2 class="panel-title" id="hs-px">Trusted proxies</h2></div>
  <div class="panel-body form-stack">
    <p>Only needed when a CDN (such as Cloudflare) or a reverse proxy of the host sits in front of the site. The visitor's address is then taken from the proxy's forwarded header, but only when the request really came from a listed range. Nothing is trusted automatically.</p>
    <ul class="list-r sys-list">
      <li><span class="tx">This request came from<small><?= e($pxRemote !== '' ? $pxRemote : 'unknown') ?> (the connecting address)</small></span></li>
      <li><span class="tx">Forwarded headers on this request<small><?= $pxFwd === '' && $pxCf === '' ? 'none' : e(trim(($pxFwd !== '' ? 'X-Forwarded-For: ' . $pxFwd : '') . ($pxCf !== '' ? ' · CF-Connecting-IP: ' . $pxCf : ''))) ?></small></span></li>
      <li><span class="tx">Address used for you<small><?= e(client_ip()) ?></small></span></li>
      <li><span class="tx">Evidence from the last 24 hours<small><?= $pxStats['requests'] > 0 ? (int) $pxStats['requests'] . ' requests from ' . (int) $pxStats['remotes'] . ' different connecting address(es). ' . ($pxStats['requests'] >= 200 && $pxStats['remotes'] <= 3 ? 'Almost everything arrives from a few addresses: a proxy is likely in front of the site' . ((float) ($pxStats['private_remote_share'] ?? 0) >= 0.9 ? ', on the server\'s own or a private network (a local reverse proxy such as nginx in front of Apache, or a test environment). Ask the host before trusting it.' : '.') : ($pxStats['requests'] >= 200 ? 'Visitors connect directly: no proxy is needed.' : 'Too few requests to tell.')) : 'Not available yet (no request statistics recorded).' ?></small></span></li>
    </ul>
    <p class="hint"><b>Do not add your own address, office or provider proxy.</b> A forwarded header on your own request usually comes from your network, not from a proxy in front of the site. Trusting an address that is not in front of the site lets anyone connecting from it choose their address (and slip past sign-in throttling).</p>
    <?php if ($pxCfg !== []): ?><p class="hint">Also trusted from config/config.php (app.trusted_proxies): <?= e(implode(', ', $pxCfg)) ?>.</p><?php endif; ?>
    <form method="post" class="hs-form" novalidate>
      <?= csrf_field() ?><input type="hidden" name="action" value="proxy_save">
      <label for="hs-px-r" class="hs-px-label">Trusted ranges (one IPv4/IPv6 address or CIDR range per line, at most /8 for IPv4 and /16 for IPv6)
        <textarea id="hs-px-r" name="ranges" rows="6" spellcheck="false" autocomplete="off"<?= $proxyErr !== [] ? ' aria-invalid="true" aria-describedby="hs-e-px"' : '' ?>><?= e($proxyIn ?? implode("\n", $pxSaved)) ?></textarea></label>
      <?php if ($proxyErr !== []): ?><ul class="hs-err" id="hs-e-px"><?php foreach ($proxyErr as $pe): ?><li><?= e($pe) ?></li><?php endforeach; ?></ul><?php endif; ?>
      <?php if (TrustedProxies::cloudflareHeader()): ?><p class="hint">CF-Connecting-IP is read (the ranges were loaded as Cloudflare's).</p><?php endif; ?>
      <div class="btn-group"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save trusted proxies</button></div>
    </form>
    <div class="btn-group">
      <form method="post" data-confirm="Replace the list with Cloudflare's current ranges? Only do this if the site is behind Cloudflare."><?= csrf_field() ?><input type="hidden" name="action" value="proxy_cloudflare"><button class="btn sm ghost" type="submit" data-busy-label="Loading"><i class="fa-solid fa-cloud" aria-hidden="true"></i>Load Cloudflare ranges</button></form>
      <?php if ($pxSaved !== []): ?><form method="post" data-confirm="Trust no proxy saved here?"><?= csrf_field() ?><input type="hidden" name="action" value="proxy_clear"><button class="btn sm ghost" type="submit">Clear</button></form><?php endif; ?>
    </div>
  </div>
</section>

<section class="panel" id="email" aria-labelledby="hs-mail">
  <div class="panel-head"><h2 class="panel-title" id="hs-mail">Email (SMTP)</h2></div>
  <div class="panel-body form-stack">
    <p>Password reset links, replies to contact messages and newsroom and backup notifications are sent with these settings. Now: <b><?= e(Mailer::describe()) ?></b>.</p>
    <p class="hint">Hostinger Email: server smtp.hostinger.com, port 465 with SSL (or 587 with TLS), the full mailbox address as username and the mailbox password. Other providers give their own values. The password is stored in config/mail.php (not in the database or backups) and is never shown again.</p>
    <form method="post" class="hs-form" novalidate>
      <?= csrf_field() ?><input type="hidden" name="action" value="mail_save">
      <div class="hs-row">
        <label for="hs-host">SMTP server<input id="hs-host" name="host" value="<?= e((string) ($mv['host'] ?? '')) ?>" maxlength="253" placeholder="smtp.hostinger.com" autocomplete="off" spellcheck="false"<?= $fa('host') ?>></label><?= $fe('host') ?>
        <label for="hs-enc">Encryption<select id="hs-enc" name="encryption"<?= $fa('encryption') ?>>
          <?php foreach (['ssl' => 'SSL (port 465)', 'tls' => 'TLS / STARTTLS (port 587)', 'none' => 'None (port 25, not recommended)'] as $k => $l): ?><option value="<?= $k ?>"<?= (string) ($mv['encryption'] ?? 'ssl') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
        </select></label>
        <label for="hs-port">Port<input id="hs-port" name="port" type="number" min="1" max="65535" value="<?= e((string) ($mv['port'] ?? '465')) ?>"<?= $fa('port') ?>></label><?= $fe('port') ?>
      </div>
      <div class="hs-row">
        <label for="hs-user">Username<input id="hs-user" name="username" value="<?= e((string) ($mv['username'] ?? '')) ?>" maxlength="254" autocomplete="off" spellcheck="false" placeholder="news@your-domain.com"<?= $fa('username') ?>></label><?= $fe('username') ?>
        <label for="hs-pass">Password<input id="hs-pass" name="password" type="password" maxlength="512" autocomplete="new-password" placeholder="<?= $hasPass ? 'Leave empty to keep the saved password' : '' ?>"<?= $fa('password') ?>></label><?= $fe('password') ?>
        <?php if ($hasPass): ?><input type="hidden" name="keep_password" value="1"><?php endif; ?>
      </div>
      <div class="hs-row">
        <label for="hs-from">Sender address<input id="hs-from" name="from_email" type="email" value="<?= e((string) ($mv['from_email'] ?? '')) ?>" maxlength="254" placeholder="the username" <?= $fa('from_email') ?>></label><?= $fe('from_email') ?>
        <label for="hs-fromname">Sender name<input id="hs-fromname" name="from_name" value="<?= e((string) ($mv['from_name'] ?? '')) ?>" maxlength="120" placeholder="<?= e(site_name()) ?>"<?= $fa('from_name') ?>></label><?= $fe('from_name') ?>
      </div>
      <p class="hint">The sender address should be a mailbox on the SMTP account (Hostinger rejects other senders).</p>
      <div class="btn-group"><button class="btn" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>Save email settings</button></div>
    </form>
    <?php if ($src === 'admin'): ?>
    <form method="post" data-confirm="Remove the SMTP settings saved here? Email then uses config/config.php or PHP mail()."><?= csrf_field() ?><input type="hidden" name="action" value="mail_delete"><button class="btn sm ghost" type="submit">Remove these settings</button></form>
    <?php elseif ($src === 'config'): ?>
    <p class="hint">The settings above come from config/config.php. Saving here stores them in config/mail.php, which then takes precedence.</p>
    <?php endif; ?>
    <h3 class="sub-h">Send a test email</h3>
    <form method="post" class="hs-inline hs-test"><?= csrf_field() ?><input type="hidden" name="action" value="mail_test">
      <label for="hs-to" class="sr-only">Send the test email to</label>
      <input id="hs-to" name="to" type="email" value="<?= e((string) ($me['email'] ?? '')) ?>" maxlength="254" required>
      <button class="btn sm" type="submit" data-busy-label="Sending"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Send test email</button>
    </form>
  </div>
</section>
<script src="hosting.js?v=<?= (int) @filemtime(__DIR__ . '/hosting.js') ?>" defer></script>
<?php require __DIR__ . '/includes/foot.php';
