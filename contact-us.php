<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use App\ContactMessages;

$sent   = false;
$errors = [];
$old    = ['name' => '', 'email' => '', 'subject' => '', 'body' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (trim((string) ($_POST['website'] ?? '')) !== '') {
        // Honeypot tripped — almost certainly a bot. Pretend success, store nothing.
        $sent = true;
    } elseif (time() - (int) ($_SESSION['_contact_last'] ?? 0) < 30) {
        $errors[] = 'Please wait a moment before sending another message.';
    } else {
        $old = [
            'name'    => trim((string) ($_POST['name'] ?? '')),
            'email'   => trim((string) ($_POST['email'] ?? '')),
            'subject' => trim((string) ($_POST['subject'] ?? '')),
            'body'    => trim((string) ($_POST['body'] ?? '')),
        ];
        if ($old['name'] === '')                               { $errors[] = 'Please enter your name.'; }
        if (!filter_var($old['email'], FILTER_VALIDATE_EMAIL)) { $errors[] = 'Please enter a valid email address.'; }
        if (mb_strlen($old['body']) < 10)                      { $errors[] = 'Your message must be at least 10 characters long.'; }

        if ($errors === []) {
            ContactMessages::create([
                'name' => $old['name'], 'email' => $old['email'], 'subject' => $old['subject'],
                'body' => $old['body'], 'ip' => client_ip(),
            ]);
            $_SESSION['_contact_last'] = time();
            $sent = true;
            $old  = ['name' => '', 'email' => '', 'subject' => '', 'body' => ''];
        }
    }
}

$page = App\Pages::bySlug('contact-us');
$meta = App\Seo::forStatic('contact-us', (string) ($page['title'] ?? 'Contact Us'), (string) (($page['meta_desc'] ?? '') ?: excerpt((string) ($page['body'] ?? ''), 30)), 'contact-us.php');

$cEmail = setting('contact_email', '');   // empty = not shown
$cAds   = setting('contact_ads_email', '');
$cPhone = trim((string) setting('contact_phone', ''));
$cAddr  = App\Organization::displayAddress();

require __DIR__ . '/includes/partials/header.php';
?>
<article class="page-body">
      <?= breadcrumb_html($meta['breadcrumbs']) ?>
      <h1 class="page-h1"><?= e($page['title'] ?? 'Contact Us') ?></h1>
      <?= page_body($page['body'] ?? '<h2>Get in Touch</h2><p>We welcome your news tips, questions, suggestions, and partnership inquiries.</p>', (string) ($page['title'] ?? 'Contact Us')) ?>
      <?php
        // only addresses that are set and valid; one block when both are the same
        $okMail = static fn ($m): bool => filter_var(trim((string) $m), FILTER_VALIDATE_EMAIL) !== false;
        [$cEmail, $cAds] = [$okMail($cEmail) ? trim((string) $cEmail) : '', $okMail($cAds) ? trim((string) $cAds) : ''];
        $news = App\SeoConfig::isNews();
      ?>
      <?php if ($cEmail !== '' && ($cAds === '' || $cAds === $cEmail)): ?>
      <h2>Email</h2>
      <p><a href="mailto:<?= e($cEmail) ?>"><?= e($cEmail) ?></a> &mdash; <?= $news ? 'for news tips, suggestions, advertising, and partnerships' : 'for questions, suggestions and partnerships' ?>.<?php if ($cAds !== ''): ?> Also see our <a href="advertise.php">Advertise</a> page.<?php endif; ?></p>
      <?php else: ?>
      <?php if ($cEmail !== ''): ?><h2><?= $news ? 'Editorial and News Tips' : 'Email' ?></h2>
      <p>Email: <a href="mailto:<?= e($cEmail) ?>"><?= e($cEmail) ?></a></p><?php endif; ?>
      <?php if ($cAds !== ''): ?><h2>Advertising and Partnerships</h2>
      <p>Email: <a href="mailto:<?= e($cAds) ?>"><?= e($cAds) ?></a> &mdash; or see our <a href="advertise.php">Advertise</a> page.</p><?php endif; ?>
      <?php endif; ?>
      <?php if ($cPhone !== ''): ?><h2>Phone</h2>
      <p><?= phone_links($cPhone) ?></p><?php endif; ?>
      <?php if ($cAddr !== ''): ?><h2>Office Address</h2>
      <p><?= e(site_name()) ?>, <?= e($cAddr) ?></p><?php endif; ?>
      <?php if (($cTime = trim((string) setting('contact_timings', ''))) !== ''): ?><h2>Hours</h2><p>Hours: <?= e($cTime) ?></p><?php endif; ?>
      <?php if (($cEdit = trim((string) setting('editorial_email', ''))) !== ''): ?>
      <h2>Editorial</h2>
      <p>For anything related to site content, please email us<br><a href="mailto:<?= e($cEdit) ?>"><?= e($cEdit) ?></a></p>
      <?php endif; ?>
      <?php if (($cEd = trim((string) setting('editor_name', ''))) !== ''): ?><h2>Editor-in-Chief</h2><p><?= e($cEd) ?></p><?php endif; ?>
      <?php if (($cPrgi = trim((string) setting('prgi_reg_no', ''))) !== ''): ?><h2>PRGI Registration Number</h2><p><?= e($cPrgi) ?></p><?php endif; ?>
      <h2>Send Us a Message</h2>
      <?php if ($sent): ?>
        <div class="notice notice--ok" role="status">Thank you! We have received your message &mdash; we will get back to you soon.</div>
      <?php endif; ?>
      <?php if ($errors !== []): ?>
        <div class="notice notice--err" id="ct-errors" role="alert"><?= e(implode(' ', $errors)) ?></div>
      <?php endif; ?>
      <?php
      $ctErrs = [];
      foreach ($errors as $er) {
          if (stripos($er, 'name') !== false) $ctErrs['name'] = $er;
          elseif (stripos($er, 'email') !== false) $ctErrs['email'] = $er;
          else $ctErrs['body'] = $er;
      }
      $ctIf = static fn (string $f): string => isset($ctErrs[$f]) ? ' aria-invalid="true" aria-describedby="ct-err-' . $f . '"' : '';
      ?>
      <form class="comment-form form" method="post" novalidate aria-labelledby="ctFormH">
        <?= csrf_field() ?>
        <h3 class="sr-only" id="ctFormH">Send a message</h3>
        <div class="hp-field" aria-hidden="true"><label>Leave this blank<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
        <div class="cf-row">
          <div class="field">
            <label class="field-label" for="ct-name">Name <span class="req" aria-hidden="true">*</span></label>
            <input class="input" id="ct-name" type="text" name="name" value="<?= e($old['name']) ?>" autocomplete="name" required aria-required="true"<?= $ctIf('name') ?>>
            <?php if (isset($ctErrs['name'])): ?><p class="field-err" id="ct-err-name" role="alert"><?= e($ctErrs['name']) ?></p><?php endif; ?>
          </div>
          <div class="field">
            <label class="field-label" for="ct-email">Email <span class="req" aria-hidden="true">*</span></label>
            <input class="input" id="ct-email" type="email" name="email" value="<?= e($old['email']) ?>" autocomplete="email" required aria-required="true"<?= $ctIf('email') ?>>
            <?php if (isset($ctErrs['email'])): ?><p class="field-err" id="ct-err-email" role="alert"><?= e($ctErrs['email']) ?></p><?php endif; ?>
          </div>
        </div>
        <div class="field">
          <label class="field-label" for="ct-subject">Subject</label>
          <input class="input" id="ct-subject" type="text" name="subject" value="<?= e($old['subject']) ?>">
        </div>
        <div class="field">
          <label class="field-label" for="ct-body">Message <span class="req" aria-hidden="true">*</span></label>
          <textarea class="input" id="ct-body" name="body" rows="6" minlength="10" required aria-required="true" aria-describedby="ct-body-help<?= isset($ctErrs['body']) ? ' ct-err-body' : '' ?>"><?= e($old['body']) ?></textarea>
          <p class="field-help" id="ct-body-help">At least 10 characters.</p>
          <?php if (isset($ctErrs['body'])): ?><p class="field-err" id="ct-err-body" role="alert"><?= e($ctErrs['body']) ?></p><?php endif; ?>
        </div>
        <div class="form-actions">
          <button class="btn btn-primary" type="submit">Send message</button>
          <p class="field-help"><span class="req" aria-hidden="true">*</span> Required</p>
        </div>
      </form>
</article>
<?php require __DIR__ . '/includes/partials/footer.php';
