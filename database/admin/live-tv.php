<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Auth;
use App\Settings;
use App\YouTube;

Auth::requirePermission('live_tv');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    // Accept a pasted video link too (watch?v=, youtu.be/, /live/, /shorts/, /embed/) — keep just the 11-char id.
    $liveId = trim((string) ($_POST['youtube_live_id'] ?? ''));
    if (preg_match('~(?:[?&]v=|youtu\.be/|/(?:live|shorts|embed)/)([A-Za-z0-9_-]{11})~', $liveId, $m)) {
        $liveId = $m[1];
    }
    $liveBad = $liveId !== '' && !preg_match('~^[A-Za-z0-9_-]{11}$~', $liveId);
    Settings::setMany([
        'youtube_channel_id' => trim((string) ($_POST['youtube_channel_id'] ?? '')),
        'youtube_api_key'    => trim((string) ($_POST['youtube_api_key'] ?? '')),
        'youtube_max_videos' => (string) max(1, min(50, (int) ($_POST['youtube_max_videos'] ?? 24))),
        'youtube_live_id'    => $liveBad ? '' : $liveId,
    ]);
    // Channel/key just changed — drop cached YouTube data so it takes effect immediately.
    foreach (glob(APP_ROOT . '/storage/cache/yt_*.cache') ?: [] as $f) {
        @unlink($f);
    }
    $_SESSION['_admin_flash'] = $liveBad
        ? 'Saved — but the Live video ID was not a valid YouTube video link/ID, so it was cleared.'
        : 'Live TV settings saved.';
    redirect(base_url('admin/live-tv.php'));
}

$flash = $_SESSION['_admin_flash'] ?? null;
unset($_SESSION['_admin_flash']);

$chanRaw  = (string) setting('youtube_channel_id', '');
$apiKey   = (string) setting('youtube_api_key', '');
$maxVideo = (int) (setting('youtube_max_videos', '24') ?: 24);
$liveIdV  = (string) setting('youtube_live_id', '');

// Live preview of the currently-saved channel (cached; safe to call).
$channel = YouTube::isConfigured() ? YouTube::channel() : null;

$adminTitle  = 'Live TV';
$adminActive = 'livetv';
require __DIR__ . '/includes/head.php';

?>
<div class="page-head">
  <div><h1>Live TV &amp; YouTube</h1><p>Connect a YouTube channel &mdash; its videos show on the Live TV page automatically</p></div>
  <a class="btn ghost" target="_blank" rel="noopener" href="<?= e(base_url('live-tv.php')) ?>">View Live TV page<i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i><span class="sr-only"> (opens in a new tab)</span></a>
</div>

<?php if ($flash !== null): ?>
<div class="alert alert-success"><?= e((string) $flash) ?></div>
<?php endif; ?>

<!-- Connection status / channel preview -->
<?php if ($channel !== null): ?>
<div class="panel" style="margin-bottom:20px">
  <div class="panel-body pad" style="display:flex;align-items:center;gap:16px;flex-wrap:wrap">
    <?php if (($channel['thumb'] ?? '') !== ''): ?><img src="<?= e($channel['thumb']) ?>" alt="" style="width:60px;height:60px;border-radius:50%;object-fit:cover;flex:0 0 auto"><?php endif; ?>
    <div style="flex:1 1 auto;min-width:180px">
      <div style="display:flex;align-items:center;gap:8px"><span style="width:9px;height:9px;border-radius:50%;background:var(--success);display:inline-block"></span><strong style="font-size:var(--fs-lg)"><?= e($channel['title']) ?></strong> <span style="font-size:var(--fs-xs);color:var(--success);font-weight:700">CONNECTED</span></div>
      <div style="font-size:var(--fs-sm);color:var(--muted);margin-top:4px"><?= e(num_short((int) ($channel['subs'] ?? 0))) ?> subscribers &middot; <?= e(num_short((int) ($channel['videos'] ?? 0))) ?> videos</div>
      <?php if ((int) ($channel['videos'] ?? 0) === 0): ?>
      <div style="font-size:var(--fs-sm);color:var(--ink);margin-top:4px">This channel has no videos yet — the Live TV page shows a &ldquo;coming soon&rdquo; placeholder until you upload.</div>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php elseif ($chanRaw !== '' || $apiKey !== ''): ?>
<div class="alert alert-info">Not connected — couldn't resolve this channel. Check the Channel value and the API key below. If the key is restricted in Google Cloud, allow &ldquo;YouTube Data API v3&rdquo; (no HTTP-referrer restriction).</div>
<?php endif; ?>

<form method="post" autocomplete="off" style="max-width:720px">
  <?= csrf_field() ?>
  <div class="panel">
    <div class="panel-head"><h2 class="panel-title">YouTube channel</h2></div>
    <div class="panel-body pad" style="display:flex;flex-direction:column;gap:16px">
      <label class="f-label">YouTube Channel
        <span style="font-weight:400;color:var(--muted)">Paste the channel URL, @handle, or ID (UC…) — e.g. https://www.youtube.com/@YourChannel</span>
        <input name="youtube_channel_id" value="<?= e($chanRaw) ?>" placeholder="https://www.youtube.com/@YourChannel">
      </label>
      <label class="f-label">YouTube Data API v3 key
        <span style="font-weight:400;color:var(--muted)">Required to pull the channel's videos. Create one in Google Cloud Console.
          <a href="help-youtube-api.php" style="font-weight:600;color:var(--brand)">Key कैसे बनाएँ? (step-by-step help)</a> &middot;
          <a href="https://www.youtube.com/results?search_query=<?= rawurlencode('youtube data api v3 key kaise banaye') ?>" target="_blank" rel="noopener" style="font-weight:600;color:var(--brand)"><i class="fa-solid fa-circle-play" aria-hidden="true"></i>Video tutorial</a></span>
        <input name="youtube_api_key" value="<?= e($apiKey) ?>" placeholder="AIza…">
      </label>
      <label class="f-label">Videos to show
        <input type="number" name="youtube_max_videos" min="1" max="50" value="<?= e((string) $maxVideo) ?>" style="max-width:140px">
      </label>
      <label class="f-label">Live video ID <span style="font-weight:400;color:var(--muted)">(optional — set only when you go live with a specific stream/video)</span>
        <span style="font-weight:400;color:var(--muted)">Paste the live/video link or its ID. Leave empty to play the whole channel.
          <a href="help-youtube-api.php#live-id" style="font-weight:600;color:var(--brand)">Live ID कैसे मिलेगा? (help)</a> &middot;
          <a href="https://www.youtube.com/results?search_query=<?= rawurlencode('youtube live stream kaise kare') ?>" target="_blank" rel="noopener" style="font-weight:600;color:var(--brand)"><i class="fa-solid fa-circle-play" aria-hidden="true"></i>YouTube पर लाइव कैसे करें</a></span>
        <input name="youtube_live_id" value="<?= e($liveIdV) ?>" placeholder="https://www.youtube.com/live/… or dQw4w9WgXcQ" style="max-width:460px">
      </label>
      <div><button class="btn" type="submit" style="padding:12px 24px"><i class="fa-solid fa-plug" aria-hidden="true"></i>Save &amp; Connect</button></div>
    </div>
  </div>
</form>
<?php require __DIR__ . '/includes/foot.php';
