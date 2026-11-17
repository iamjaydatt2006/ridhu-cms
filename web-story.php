<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

use App\WebStories;
use App\Html;

/* ---- resolve the story ---- */
$slug  = trim((string) ($_GET['slug'] ?? ''));
$story = $slug !== '' ? WebStories::findBySlugPublished($slug) : WebStories::latestPublished();

if ($story === null) {
    http_response_code(404);
    require __DIR__ . '/404.php';
    return;
}

$slides = WebStories::slides($story);
if ($slides === []) {
    http_response_code(404);
    require __DIR__ . '/404.php';
    return;
}

WebStories::incrementViews((int) $story['id']);

/* other published stories for the end-screen grid — TOP-VIEWED first, exclude current */
$others = array_values(array_filter(
    WebStories::mostViewed(41),
    static fn ($s): bool => (int) $s['id'] !== (int) $story['id']
));
$others = array_slice($others, 0, 40);

$siteName = (string) setting('site_name', 'Blue Tick News');
$wsBrand  = trim((string) setting('brand_color', '')); if (!preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $wsBrand)) { $wsBrand = '#e00000'; }
$pageUrl  = base_url('web-story/' . rawurlencode((string) $story['slug']));
$ogImage  = $story['cover_image'] ?: ($slides[0]['img'] ?? asset('img/og-cover.jpg'));
$ogImage  = preg_match('#^https?://#', (string) $ogImage) ? $ogImage : base_url(ltrim((string) $ogImage, '/'));
$metaDesc = $story['meta_desc'] ?: ($story['sub'] ?: trim(strip_tags((string) ($slides[0]['body'] ?? ''))));
?>
<!DOCTYPE html>
<html lang="<?= e((string) setting('site_lang', 'en')) ?>" dir="ltr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title><?= e(($story['meta_title'] ?: $story['title']) . ' — ' . $siteName) ?></title>
<meta name="description" content="<?= e($metaDesc) ?>">
<link rel="canonical" href="<?= e($pageUrl) ?>">
<meta property="og:type" content="article">
<meta property="og:title" content="<?= e($story['title']) ?>">
<meta property="og:description" content="<?= e($metaDesc) ?>">
<meta property="og:image" content="<?= e((string) $ogImage) ?>">
<meta property="og:url" content="<?= e($pageUrl) ?>">
<meta name="twitter:card" content="summary_large_image">
<link rel="icon" href="<?= e(brand_asset('brand_favicon', 'img/favicon-192.png')) ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:opsz,wght@14..32,400..700&display=swap" rel="stylesheet">
<style>
  /* Full-screen photo story player. Plain style: photos full-bleed, captions on a solid
     panel for legibility, square hairline controls; no gradients, blur or shadows. */
  :root{ --brand:<?= $wsBrand ?>; --bg:#000; --ink:#fff; --line:rgba(255,255,255,.28); --panel:rgba(0,0,0,.74); }
  *{ margin:0; padding:0; box-sizing:border-box; -webkit-tap-highlight-color:transparent; }
  html,body{ height:100%; overflow:hidden; }
  body{ background:var(--bg); color:var(--ink); font-family:"Inter",system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans Devanagari",sans-serif; }
  svg{ display:block; }
  :focus-visible{ outline:2px solid #fff; outline-offset:2px; }
  .sr-only{ position:absolute; width:1px; height:1px; margin:-1px; overflow:hidden; clip:rect(0 0 0 0); white-space:nowrap; }

  .ws-app{ position:fixed; inset:0; display:flex; flex-direction:column; background:var(--bg); }

  /* progress */
  .ws-progress{ display:flex; gap:4px; padding:calc(12px + env(safe-area-inset-top)) 14px 10px; z-index:40; background:var(--bg); }
  .ws-progress span{ flex:1; height:2px; background:rgba(255,255,255,.3); overflow:hidden; position:relative; }
  .ws-progress span i{ display:block; height:100%; background:#fff; transform:scaleX(0); transform-origin:left; }

  /* stage / track */
  .ws-stage{ flex:1; position:relative; min-height:0; overflow:hidden; }
  .ws-track{ display:flex; height:100%; will-change:transform; }
  .ws-slide{ position:relative; flex:0 0 100%; height:100%; background:#111; overflow:hidden; }
  .ws-slide img.bg{ position:absolute; inset:0; width:100%; height:100%; object-fit:cover; }
  .ws-slide .scrim{ display:none; }

  .cap{ position:absolute; left:0; right:0; bottom:0; z-index:5; padding:18px 20px calc(22px + env(safe-area-inset-bottom)); background:var(--panel); }
  .cap-in{ max-width:560px; margin:0 auto; }
  .cap-in h2{ font-size:clamp(20px,5.2vw,26px); font-weight:700; line-height:1.28; letter-spacing:-.01em; color:#fff; }
  .cap-in h2 .hl{ color:#fff; text-decoration:underline; text-decoration-thickness:2px; text-underline-offset:4px; }
  .cap-in p{ font-size:clamp(14px,3.8vw,16px); line-height:1.6; color:rgba(255,255,255,.9); margin-top:8px; }
  .cap-in p a{ display:inline-block; margin-top:6px; color:#fff; font-weight:600; text-decoration:underline; text-underline-offset:3px; position:relative; z-index:7; }
  .ws-source{ position:absolute; right:14px; top:52px; z-index:6; padding:2px 6px; background:var(--panel); font-size:11px; color:rgba(255,255,255,.8); }

  /* nav */
  .tapzone{ position:absolute; top:0; bottom:110px; width:32%; z-index:10; cursor:pointer; }
  .tapzone.prev{ left:0; } .tapzone.next{ right:0; width:45%; }
  .navbtn{ position:absolute; top:50%; transform:translateY(-50%); z-index:20; width:40px; height:40px;
    border:1px solid var(--line); background:var(--panel); color:#fff; cursor:pointer; display:grid; place-items:center; }
  .navbtn:hover{ background:#fff; color:#000; border-color:#fff; }
  .navbtn.prev{ left:12px; } .navbtn.next{ right:12px; }
  .navbtn[disabled]{ opacity:.25; pointer-events:none; }
  .navbtn svg{ width:18px; height:18px; fill:none; stroke:currentColor; stroke-width:2.2; stroke-linecap:round; stroke-linejoin:round; }

  .counter{ position:absolute; top:12px; right:14px; z-index:20; background:var(--panel); border:1px solid var(--line);
    padding:4px 10px; font-size:12px; font-weight:600; font-variant-numeric:tabular-nums; }
  .counter b{ color:#fff; }
  .ws-close{ position:absolute; top:11px; left:14px; z-index:20; width:34px; height:34px; display:grid; place-items:center;
    background:var(--panel); border:1px solid var(--line); color:#fff; }
  .ws-close:hover{ background:#fff; color:#000; }
  .ws-close svg{ width:16px; height:16px; fill:none; stroke:currentColor; stroke-width:2.2; stroke-linecap:round; }

  .hint{ display:inline-flex; align-items:center; gap:8px; margin-top:14px; font-size:12px; color:rgba(255,255,255,.75); }
  .hint svg{ width:14px; height:14px; fill:currentColor; }

  /* end screen */
  .end{ position:absolute; inset:0; z-index:30; background:#000; display:none; overflow-y:auto; padding:26px 18px calc(30px + env(safe-area-inset-bottom)); }
  .end.show{ display:block; }
  .end-in{ max-width:520px; margin:0 auto; }
  .ws-grid{ display:grid; grid-template-columns:repeat(2,1fr); gap:16px 12px; }
  .ws-card{ display:block; text-decoration:none; color:inherit; }
  .ws-card img{ display:block; width:100%; aspect-ratio:3/4; object-fit:cover; background:#111; }
  .ws-card .sc{ display:none; }
  .ws-card .bd{ padding-top:8px; }
  .ws-card .bg-badge{ display:none; }
  .ws-card .tt{ font-size:14px; font-weight:600; color:#fff; line-height:1.35; }
  .ws-card:hover .tt{ text-decoration:underline; }
  .ws-card .su{ font-size:11px; color:rgba(255,255,255,.65); margin-top:3px; }
  /* end-screen pagination */
  .ws-pager{ display:flex; align-items:center; justify-content:center; gap:14px; margin-top:20px; }
  .ws-pager[hidden]{ display:none; }
  .pg-btn{ width:36px; height:36px; border:1px solid var(--line); background:transparent; color:#fff; cursor:pointer; display:grid; place-items:center; }
  .pg-btn:hover:not([disabled]){ background:#fff; color:#000; border-color:#fff; }
  .pg-btn[disabled]{ opacity:.3; pointer-events:none; }
  .pg-btn svg{ width:16px; height:16px; fill:none; stroke:currentColor; stroke-width:2.2; stroke-linecap:round; stroke-linejoin:round; }
  .pg-dots{ display:flex; gap:7px; align-items:center; }
  .pg-dots button{ width:8px; height:8px; border:0; padding:0; cursor:pointer; background:rgba(255,255,255,.3); }
  .pg-dots button.on{ background:#fff; }
  .end-home{ display:block; text-align:center; margin-top:22px; color:rgba(255,255,255,.75); font-size:13px; text-decoration:underline; text-underline-offset:3px; }
  .end-home:hover{ color:#fff; }

  /* desktop: the player is a framed column on the white page */
  @media (min-width:900px){
    body{ background:#fff; }
    .ws-app{ max-width:460px; margin:0 auto; border-left:1px solid #111; border-right:1px solid #111; }
  }
</style>
<?= google_tag_html() ?>
</head>
<body>
<h1 class="sr-only"><?= e((string) $story['title']) ?></h1>
<div class="ws-app">
  <div class="ws-progress" id="wsProgress" aria-hidden="true">
    <?php foreach ($slides as $i => $s): ?><span><i></i></span><?php endforeach; ?>
  </div>

  <div class="ws-stage">
    <a class="ws-close" href="<?= e(base_url()) ?>" title="Close" aria-label="Close"><svg viewBox="0 0 24 24"><path d="M6 6l12 12M18 6L6 18"/></svg></a>
    <div class="counter" aria-live="polite"><b id="curSlide">1</b>/<?= count($slides) ?></div>

    <div class="ws-track" id="wsTrack">
      <?php foreach ($slides as $i => $s): ?>
      <div class="ws-slide<?= $i === 0 ? ' active' : '' ?><?= !empty($s['dark']) ? ' dark' : '' ?>">
        <img class="bg" src="<?= e($s['img']) ?>" alt="<?= e((string) $story['title']) ?>" title="<?= e((string) $story['title']) ?>" <?= $i === 0 ? '' : 'loading="lazy"' ?>>
        <div class="scrim"></div>
        <?php if ($s['heading'] !== '' || $s['body'] !== ''): ?>
        <div class="cap">
          <div class="cap-in">
            <?php if ($s['heading'] !== ''): ?><h2><?= Html::clean($s['heading']) ?></h2><?php endif; ?>
            <?php if ($s['body'] !== ''): ?><p><?= Html::clean($s['body']) ?></p><?php endif; ?>
            <?php if ($i === 0): ?><span class="hint">Tap to continue <svg viewBox="0 0 24 24"><path d="M5 12h12M13 6l6 6-6 6"/></svg></span><?php endif; ?>
          </div>
        </div>
        <?php endif; ?>
        <?php if (!empty($s['source'])): ?><div class="ws-source">Source: <?= e($s['source']) ?></div><?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>

    <div class="tapzone prev" id="tapPrev" aria-hidden="true"></div>
    <div class="tapzone next" id="tapNext" aria-hidden="true"></div>
    <button type="button" class="navbtn prev" id="navPrev" title="Previous" aria-label="Previous"><svg viewBox="0 0 24 24"><path d="M15 6l-6 6 6 6"/></svg></button>
    <button type="button" class="navbtn next" id="navNext" title="Next" aria-label="Next"><svg viewBox="0 0 24 24"><path d="M9 6l6 6-6 6"/></svg></button>

    <div class="end" id="wsEnd">
      <div class="end-in">
        <?php if ($others === []): ?>
          <p style="text-align:center;color:rgba(238,247,232,.6);font-size:13px;margin:8px 0 4px">No more stories right now.</p>
        <?php endif; ?>
        <div class="ws-grid" id="wsGrid">
          <?php foreach ($others as $o): $c = $o['cover_image'] ?: ''; $n = count(WebStories::slides($o)); ?>
          <a class="ws-card" href="<?= e(base_url('web-story/' . rawurlencode((string) $o['slug']))) ?>">
            <?php if ($c !== ''): ?><img src="<?= e($c) ?>" alt="<?= e($o['title']) ?>" title="<?= e($o['title']) ?>" loading="lazy"><?php endif; ?>
            <div class="sc"></div>
            <span class="bg-badge">Story</span>
            <div class="bd"><div class="tt"><?= e($o['title']) ?></div><div class="su"><?= $n ?> Slides · View</div></div>
          </a>
          <?php endforeach; ?>
        </div>
        <div class="ws-pager" id="wsPager" hidden>
          <button type="button" class="pg-btn" id="pgPrev" title="Previous page" aria-label="Previous page"><svg viewBox="0 0 24 24"><path d="M15 6l-6 6 6 6"/></svg></button>
          <div class="pg-dots" id="pgDots"></div>
          <button type="button" class="pg-btn" id="pgNext" title="Next page" aria-label="Next page"><svg viewBox="0 0 24 24"><path d="M9 6l6 6-6 6"/></svg></button>
        </div>
        <a class="end-home" href="<?= e(base_url()) ?>"><?= icon('arrow-left') ?>Back to <?= e($siteName) ?></a>
      </div>
    </div>
  </div>
</div>

<script>
(function(){
  var DUR = 6000;
  var track = document.getElementById('wsTrack');
  var slides = Array.prototype.slice.call(track.children);
  var fills = Array.prototype.slice.call(document.querySelectorAll('#wsProgress i'));
  var total = slides.length;
  var idx = 0, timer = null, startTs = 0, remaining = DUR, playing = true, ended = false, held = false;
  var endScreen = document.getElementById('wsEnd');
  var curEl = document.getElementById('curSlide');
  var navPrev = document.getElementById('navPrev'), navNext = document.getElementById('navNext');

  function render(anim){
    track.style.transition = anim === false ? 'none' : 'transform .42s cubic-bezier(.25,.8,.3,1)';
    track.style.transform = 'translateX(' + (-idx * 100) + '%)';
    slides.forEach(function(s,i){ s.classList.toggle('active', i === idx); });
    curEl.textContent = idx + 1;
    navPrev.disabled = idx === 0;
    fills.forEach(function(f,i){ f.style.transition='none'; f.style.transform = i < idx ? 'scaleX(1)' : 'scaleX(0)'; });
  }
  function startTimer(){
    clearTimeout(timer);
    startTs = Date.now();
    var f = fills[idx]; if(!f) return;
    void f.offsetWidth;
    f.style.transition = 'transform ' + remaining + 'ms linear';
    f.style.transform = 'scaleX(1)';
    timer = setTimeout(function(){ next(); }, remaining);
  }
  function pauseTimer(){
    clearTimeout(timer);
    remaining = Math.max(200, remaining - (Date.now() - startTs));
    var f = fills[idx]; if(!f) return;
    var m = getComputedStyle(f).transform;
    f.style.transition = 'none';
    f.style.transform = (m === 'none') ? 'scaleX(0)' : m;
  }
  function go(i){
    if(i < 0) i = 0;
    if(i > total - 1){ finish(); return; }
    idx = i; remaining = DUR; render(true);
    if(playing && !ended) startTimer();
  }
  function next(){ (idx >= total - 1) ? finish() : go(idx + 1); }
  function prev(){ if(idx > 0) go(idx - 1); }
  function finish(){ ended = true; playing = false; clearTimeout(timer); endScreen.classList.add('show'); }

  navNext.addEventListener('click', function(){ if(!ended) next(); });
  navPrev.addEventListener('click', function(){ if(!ended) prev(); });
  document.getElementById('tapNext').addEventListener('click', function(){ if(!ended) next(); });
  document.getElementById('tapPrev').addEventListener('click', function(){ if(!ended) prev(); });
  document.addEventListener('keydown', function(e){
    if(e.key === 'ArrowRight') next();
    else if(e.key === 'ArrowLeft') prev();
    else if(e.key === 'Escape') location.href = '<?= e(base_url()) ?>';
  });

  /* swipe + press-hold pause */
  var sx = 0, sy = 0, dx = 0, dragging = false, holdT = null;
  var stage = track.parentElement;
  stage.addEventListener('pointerdown', function(e){
    if(ended) return;
    dragging = true; sx = e.clientX; sy = e.clientY; dx = 0;
    track.style.transition = 'none';
    holdT = setTimeout(function(){ held = true; pauseTimer(); }, 260);
  });
  stage.addEventListener('pointermove', function(e){
    if(!dragging) return;
    dx = e.clientX - sx;
    if(Math.abs(dx) > 8){ clearTimeout(holdT); }
    track.style.transform = 'translateX(' + (-idx*100 + (dx / stage.offsetWidth) * 100) + '%)';
  });
  function release(e){
    if(!dragging) return;
    dragging = false; clearTimeout(holdT);
    var moved = Math.abs(dx);
    if(held){ held = false; render(false); if(playing && !ended) startTimer(); return; }
    if(moved > stage.offsetWidth * 0.18){ (dx < 0) ? next() : prev(); }
    else { render(true); }  // tap handled by tapzones; small drag snaps back
  }
  stage.addEventListener('pointerup', release);
  stage.addEventListener('pointercancel', function(){ dragging=false; clearTimeout(holdT); if(held){ held=false; if(playing&&!ended) startTimer(); } render(false); });

  render(false); startTimer();

  /* ---- end-screen "More Web Stories": 2-column grid + pagination (6 per page) ---- */
  (function(){
    var grid = document.getElementById('wsGrid');
    if(!grid) return;
    var cards = Array.prototype.slice.call(grid.querySelectorAll('.ws-card'));
    var PER = 6, pages = Math.ceil(cards.length / PER), page = 0;
    var pager = document.getElementById('wsPager');
    if(cards.length <= PER){ return; }           // no pagination needed
    var prev = document.getElementById('pgPrev'), nextB = document.getElementById('pgNext'), dots = document.getElementById('pgDots');
    for(var p=0; p<pages; p++){
      var d = document.createElement('button'); d.type='button'; d.setAttribute('aria-label','Page '+(p+1));
      (function(pi){ d.addEventListener('click', function(){ page=pi; show(); }); })(p);
      dots.appendChild(d);
    }
    function show(){
      cards.forEach(function(c,i){ c.style.display = (i >= page*PER && i < (page+1)*PER) ? '' : 'none'; });
      Array.prototype.forEach.call(dots.children, function(d,i){ d.classList.toggle('on', i===page); });
      prev.disabled = page===0; nextB.disabled = page===pages-1;
      grid.scrollIntoView({block:'nearest'});
    }
    prev.addEventListener('click', function(){ if(page>0){ page--; show(); } });
    nextB.addEventListener('click', function(){ if(page<pages-1){ page++; show(); } });
    pager.hidden = false; show();
  })();
})();
</script>
</body>
</html>
