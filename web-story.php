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
<html lang="<?= e(App\Seo::lang()) ?>" dir="ltr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<?= App\Seo::head(App\Seo::forStory(['sub' => $metaDesc] + $story, array_values(array_filter(array_map(static fn (array $sl): string => (string) ($sl['img'] ?? ''), $slides))))) ?>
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
  .icon{ fill:currentColor; }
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
  .navbtn svg{width:16px; height:16px; fill:currentColor; }

  .counter{ position:absolute; top:12px; right:14px; z-index:20; background:var(--panel); border:1px solid var(--line);
    padding:4px 10px; font-size:12px; font-weight:600; font-variant-numeric:tabular-nums; }
  .counter b{ color:#fff; }
  .ws-close{ position:absolute; top:11px; left:14px; z-index:20; width:34px; height:34px; display:grid; place-items:center;
    background:var(--panel); border:1px solid var(--line); color:#fff; }
  .ws-close:hover{ background:#fff; color:#000; }
  .ws-close svg{width:16px; height:16px; fill:currentColor; }

  .hint{ display:inline-flex; align-items:center; gap:8px; margin-top:14px; font-size:12px; color:rgba(255,255,255,.75); }
  .hint svg{width:16px; height:16px; fill:currentColor; }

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
  .pg-btn svg{width:16px; height:16px; fill:currentColor; }
  .pg-dots{ display:flex; gap:7px; align-items:center; }
  .pg-dots button{ width:24px; height:24px; border:8px solid transparent; padding:0; cursor:pointer; background:rgba(255,255,255,.3); background-clip:padding-box; }
  .pg-dots button.on{ background:#fff; }
  .end-home{ display:block; text-align:center; margin-top:22px; color:rgba(255,255,255,.75); font-size:13px; text-decoration:underline; text-underline-offset:3px; }
  .end-home:hover{ color:#fff; }
  .ws-play{ position:absolute; top:11px; left:56px; z-index:20; width:34px; height:34px; display:grid; place-items:center; border:1px solid var(--line); background:var(--panel); color:#fff; font-size:12px; cursor:pointer; }
  .ws-play .ic-play{ display:none; } .ws-play.paused .ic-play{ display:inline; } .ws-play.paused .ic-pause{ display:none; }
  .ws-play[hidden]{ display:none; }
  .skip-link{ position:absolute; left:8px; top:-60px; z-index:100; padding:8px 12px; background:#000; color:#fff; }
  .skip-link:focus{ top:8px; }
  :focus-visible{ outline:2px solid #fff; outline-offset:2px; box-shadow:0 0 0 4px #000; }
  @media (prefers-reduced-motion: reduce){ .ws-track{ transition:none !important; } .ws-progress i{ transition:none !important; } }

  /* desktop: the player is a framed column on the white page */
  @media (min-width:900px){
    body{ background:#fff; }
    .ws-app{ max-width:460px; margin:0 auto; border-left:1px solid #111; border-right:1px solid #111; }
  }
</style>
<?= google_tag_html() ?>
</head>
<body>
<a class="skip-link" href="#main-content">Skip to story</a>
<main id="main-content" class="ws-app" aria-labelledby="wsTitle" tabindex="-1">
<h1 class="sr-only" id="wsTitle"><?= e((string) $story['title']) ?></h1>
  <div class="ws-progress" id="wsProgress" aria-hidden="true">
    <?php foreach ($slides as $i => $s): ?><span><i></i></span><?php endforeach; ?>
  </div>

  <div class="ws-stage">
    <a class="ws-close" href="<?= e(base_url()) ?>" title="Close story" aria-label="Close story and go to the home page"><?= icon('close') ?></a>
    <button type="button" class="ws-play" id="wsPlay" aria-pressed="false" title="Pause" aria-label="Pause the slideshow"><span class="ic-pause" aria-hidden="true">&#10074;&#10074;</span><span class="ic-play" aria-hidden="true">&#9654;</span></button>
    <div class="counter" aria-hidden="true"><b id="curSlide">1</b>/<?= count($slides) ?></div>
    <p class="sr-only" id="wsStatus" role="status" aria-live="polite"></p>

    <div class="ws-track" id="wsTrack">
      <?php foreach ($slides as $i => $s): ?>
      <section class="ws-slide<?= $i === 0 ? ' active' : '' ?><?= !empty($s['dark']) ? ' dark' : '' ?>" aria-roledescription="slide" aria-label="Slide <?= $i + 1 ?> of <?= count($slides) ?>"<?= $i === 0 ? '' : ' aria-hidden="true" inert' ?>>
        <img class="bg" src="<?= e($s['img']) ?>" alt="<?= e(trim(App\Seo::plain((string) $s['heading'])) !== '' ? '' : (string) $story['title'] . ' — photo ' . ($i + 1)) ?>" <?= $i === 0 ? '' : 'loading="lazy"' ?>>
        <div class="scrim"></div>
        <?php if ($s['heading'] !== '' || $s['body'] !== ''): ?>
        <div class="cap">
          <div class="cap-in">
            <?php if ($s['heading'] !== ''): ?><h2><?= Html::clean($s['heading']) ?></h2><?php endif; ?>
            <?php if ($s['body'] !== ''): ?><p><?= Html::clean($s['body']) ?></p><?php endif; ?>
            <?php if ($i === 0): ?><span class="hint" aria-hidden="true">Tap to continue <?= icon('arrow-right') ?></span><?php endif; ?>
          </div>
        </div>
        <?php endif; ?>
        <?php if (!empty($s['source'])): ?><div class="ws-source">Source: <?= e($s['source']) ?></div><?php endif; ?>
      </section>
      <?php endforeach; ?>
    </div>

    <div class="tapzone prev" id="tapPrev" aria-hidden="true"></div>
    <div class="tapzone next" id="tapNext" aria-hidden="true"></div>
    <button type="button" class="navbtn prev" id="navPrev" title="Previous slide" aria-label="Previous slide"><?= icon('chevron-left') ?></button>
    <button type="button" class="navbtn next" id="navNext" title="Next slide" aria-label="Next slide"><?= icon('chevron-right') ?></button>

    <section class="end" id="wsEnd" aria-labelledby="wsEndH" inert tabindex="-1">
      <h2 class="sr-only" id="wsEndH">More web stories</h2>
      <div class="end-in">
        <?php if ($others === []): ?>
          <p style="text-align:center;color:rgba(238,247,232,.6);font-size:13px;margin:8px 0 4px">No more stories right now.</p>
        <?php endif; ?>
        <div class="ws-grid" id="wsGrid">
          <?php foreach ($others as $o): $c = $o['cover_image'] ?: ''; $n = count(WebStories::slides($o)); ?>
          <a class="ws-card" href="<?= e(base_url('web-story/' . rawurlencode((string) $o['slug']))) ?>">
            <?php if ($c !== ''): ?><img src="<?= e($c) ?>" alt="" loading="lazy"><?php endif; ?>
            <div class="sc"></div>
            <span class="bg-badge" aria-hidden="true">Story</span>
            <div class="bd"><div class="tt"><?= e($o['title']) ?></div><div class="su"><?= $n ?> Slides · View</div></div>
          </a>
          <?php endforeach; ?>
        </div>
        <div class="ws-pager" id="wsPager" hidden>
          <button type="button" class="pg-btn" id="pgPrev" title="Previous page" aria-label="Previous page"><?= icon('chevron-left') ?></button>
          <div class="pg-dots" id="pgDots"></div>
          <button type="button" class="pg-btn" id="pgNext" title="Next page" aria-label="Next page"><?= icon('chevron-right') ?></button>
        </div>
        <a class="end-home" href="<?= e(base_url()) ?>"><?= icon('arrow-left') ?>Back to <?= e($siteName) ?></a>
      </div>
    </section>
  </div>
</main>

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
    slides.forEach(function(s,i){
      var on = i === idx; s.classList.toggle('active', on);
      if (on) { s.removeAttribute('aria-hidden'); s.inert = false; } else { s.setAttribute('aria-hidden', 'true'); s.inert = true; }
    });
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
  var statusEl = document.getElementById('wsStatus'), playBtn = document.getElementById('wsPlay');
  function announce(){   // only for slide changes the reader asked for, not the automatic advance
    var h = slides[idx].querySelector('h2');
    statusEl.textContent = 'Slide ' + (idx + 1) + ' of ' + total + (h ? ': ' + h.textContent.trim() : '');
  }
  function setPlaying(v){
    playing = v && !ended;
    playBtn.setAttribute('aria-pressed', playing ? 'false' : 'true');
    playBtn.setAttribute('aria-label', playing ? 'Pause the slideshow' : 'Play the slideshow');
    playBtn.title = playing ? 'Pause' : 'Play';
    playBtn.classList.toggle('paused', !playing);
    if (playing) startTimer(); else pauseTimer();
  }
  function go(i, manual){
    if(i < 0) i = 0;
    if(i > total - 1){ finish(); return; }
    idx = i; remaining = DUR; render(true);
    if (manual) announce();
    if(playing && !ended) startTimer();
  }
  function next(manual){ (idx >= total - 1) ? finish() : go(idx + 1, manual); }
  function prev(manual){ if(idx > 0) go(idx - 1, manual); }
  function finish(){
    ended = true; playing = false; clearTimeout(timer);
    endScreen.classList.add('show'); endScreen.inert = false;
    playBtn.hidden = true;
    endScreen.focus();   // move keyboard and screen reader users to the end screen
  }

  navNext.addEventListener('click', function(){ if(!ended) next(true); });
  navPrev.addEventListener('click', function(){ if(!ended) prev(true); });
  playBtn.addEventListener('click', function(){ setPlaying(!playing); });
  document.getElementById('tapNext').addEventListener('click', function(){ if(!ended) next(true); });
  document.getElementById('tapPrev').addEventListener('click', function(){ if(!ended) prev(true); });
  document.addEventListener('keydown', function(e){
    if (e.target.closest && e.target.closest('input, textarea, select')) return;
    if(e.key === 'ArrowRight' && !ended) next(true);
    else if(e.key === 'ArrowLeft' && !ended) prev(true);
    else if(e.key === 'Escape') location.href = '<?= e(base_url()) ?>';
    else if((e.key === ' ' || e.key === 'k') && !ended && !(e.target.closest && e.target.closest('button, a'))) { e.preventDefault(); setPlaying(!playing); }
  });
  // Keyboard focus inside the player pauses it, so slides do not move while someone reads or tabs.
  document.querySelector('.ws-stage').addEventListener('focusin', function(e){ if (playing && e.target !== playBtn && !ended) setPlaying(false); });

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

  render(false);
  // Users who ask for reduced motion start paused; everyone else sees it play.
  if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) { setPlaying(false); } else { startTimer(); }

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
      var d = document.createElement('button'); d.type='button'; d.setAttribute('aria-label','Stories page '+(p+1)+' of '+pages);
      (function(pi){ d.addEventListener('click', function(){ page=pi; show(); }); })(p);
      dots.appendChild(d);
    }
    function show(){
      cards.forEach(function(c,i){ c.style.display = (i >= page*PER && i < (page+1)*PER) ? '' : 'none'; });
      Array.prototype.forEach.call(dots.children, function(d,i){ d.classList.toggle('on', i===page); if (i===page) d.setAttribute('aria-current','true'); else d.removeAttribute('aria-current'); });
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
