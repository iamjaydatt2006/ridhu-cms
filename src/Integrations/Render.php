<?php

declare(strict_types=1);

namespace App\Integrations;

use App\Ads;

/**
 * The one place that puts integrations on public pages (includes/partials/header.php and footer.php call it):
 *
 *   head()       verification tags, Consent Mode defaults, Tag Manager, Google tag (GA4 / Google Ads), AdSense loader, <head> custom code
 *   bodyOpen()   Tag Manager <noscript>, "after <body>" custom code
 *   bodyClose()  cookie banner, AdSense loader when only ad units need it, "before </body>" custom code, assets/js/integrations.js
 *   ad()         one placement's advertisement (App\Ads), inArticle() the automatic in-story ads
 *
 * Admin pages, the login page, the installer and the API never include these templates. Every external script is
 * registered by its address, so the same library is never loaded twice (also when pasted again in custom code or
 * in an ad unit). Code that must wait for consent, or runs on some devices only, is put in an inert <template>
 * that assets/js/integrations.js runs when the condition holds (consent given; matchMedia for the screen size).
 */
final class Render
{
    /** @var array{type:string,article_id:int,category_ids:list<int>,preview:bool,ads_off:bool} */
    private static array $ctx = ['type' => 'other', 'article_id' => 0, 'category_ids' => [], 'preview' => false, 'ads_off' => false];
    /** @var array<string,true> script addresses already on the page */
    private static array $loaded = [];
    private static bool $needJs = false;
    private static bool $adsenseUnits = false;
    private static bool $adsenseLoader = false;
    /** @var array<string,true> placements switched off for this page (a story's own choice, Article Experience) */
    private static array $off = [];
    /** @var array<string,true> placements already shown on this page: one placement is one ad, never two (see ad()) */
    private static array $shown = [];

    public const MEDIA = ['mobile' => '(max-width: 767.98px)', 'tablet' => '(min-width: 768px) and (max-width: 1023.98px)', 'desktop' => '(min-width: 1024px)'];

    /** Placements not to fill on this page. */
    public static function disablePlacements(array $placements): void
    {
        foreach ($placements as $p) { self::$off[(string) $p] = true; }
    }

    /**
     * The advertisements a placement may show on this page, best first ([] when advertising is off here, for this
     * story or category, or nothing is booked). One query per request for all placements (Ads::eligible).
     * @return list<array<string,mixed>>
     */
    private static function candidates(string $placement): array
    {
        if (isset(self::$off[$placement]) || self::$ctx['preview'] || !self::adsAllowed()) {
            return [];
        }
        return array_values(array_filter(Ads::eligible($placement),
            static fn ($a) => $a['ad_type'] !== 'adsense' || (Config::adsenseOn() && trim((string) $a['ad_slot']) !== '')));
    }

    /** True when this placement will show an advertisement on this page if it is asked for (nothing is printed). */
    public static function available(string $placement): bool
    {
        return !isset(self::$shown[$placement]) && self::candidates($placement) !== [];
    }

    /** True when this placement has already shown an advertisement on this page (ad()). */
    public static function shown(string $placement): bool
    {
        return isset(self::$shown[$placement]);
    }

    /** Forget what this request has printed (tests, previews). */
    public static function reset(): void
    {
        self::$off = [];
        self::$shown = [];
        self::$loaded = [];
        self::$needJs = self::$adsenseUnits = self::$adsenseLoader = false;
        self::$ctx = ['type' => 'other', 'article_id' => 0, 'category_ids' => [], 'preview' => false, 'ads_off' => false];
    }

    /** Called by the header with the page's SEO type and the story / category when there is one. */
    public static function context(string $type, ?array $article = null, array $categoryIds = [], bool $preview = false): void
    {
        $cats = array_values(array_unique(array_filter(array_map('intval', $categoryIds))));
        $off = false;
        if ($article !== null) {
            $off = !empty($article['ads_off']);
        }
        $excluded = array_filter(array_map('intval', explode(',', Config::get('int_ads_exclude_cats'))));
        if ($excluded !== [] && array_intersect($excluded, $cats) !== []) {
            $off = true;
        }
        self::$ctx = ['type' => $type, 'article_id' => (int) ($article['id'] ?? 0), 'category_ids' => $cats, 'preview' => $preview, 'ads_off' => $off];
    }

    public static function ctx(): array
    {
        return self::$ctx;
    }

    /** Integrations run on this page at all? */
    public static function enabled(): bool
    {
        if (Config::on('int_kill')) {
            return false;
        }
        if (self::$ctx['preview'] && Config::on('int_skip_preview')) {
            return false;
        }
        return !(self::$ctx['type'] === 'error' && Config::on('int_skip_errors'));
    }

    /** Advertisements (and the AdSense loader) on this page? */
    public static function adsAllowed(): bool
    {
        return self::enabled() && Config::on('int_ads_on') && !self::$ctx['ads_off'];
    }

    /* ================================================================ head */

    public static function head(): string
    {
        $h = '';
        foreach (Config::verificationTags() as $name => $content) {
            $h .= '<meta name="' . e($name) . '" content="' . e($content) . '">' . "\n";
        }
        if (!self::enabled()) {
            return $h;
        }
        $consent = Config::consentOn();
        if ($consent) {
            $h .= self::consentBootstrap();
        }
        // Google Tag Manager (dataLayer values first, without replacing what is already there)
        if (Config::gtmOn() && !isset(self::$loaded['gtm'])) {
            self::$loaded['gtm'] = true;
            $dl = json_decode(Config::get('int_gtm_datalayer'), true);
            $js = '';
            if (is_array($dl) && $dl !== []) {
                $js .= 'window.dataLayer=window.dataLayer||[];window.dataLayer.push(' . json_encode($dl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ");\n";
            }
            $js .= "(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer','" . Config::gtmId() . "');";
            $tag = "<!-- Google Tag Manager -->\n<script>" . $js . "</script>\n<!-- End Google Tag Manager -->\n";
            $h .= $consent && Config::get('int_gtm_consent') === 'basic' ? self::gate($tag, 'analytics', '') : $tag;
        }
        // Google tag (gtag.js): GA4 and the Google Ads tag share one library; each ID is configured once
        $ga = Config::gaOn() ? Config::gaId() : '';
        $aw = Config::adsId();
        if (($ga !== '' || $aw !== '') && !isset(self::$loaded['gtag'])) {
            self::$loaded['gtag'] = true;
            $first = $ga !== '' ? $ga : $aw;
            $load = "<script async src=\"https://www.googletagmanager.com/gtag/js?id=" . $first . "\"></script>\n";
            $base = "window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());";
            if (!$consent) {
                $h .= "<!-- Google tag (gtag.js) -->\n" . $load . '<script>' . $base . ($ga !== '' ? "gtag('config','" . $ga . "');" : '') . ($aw !== '' && $aw !== $ga ? "gtag('config','" . $aw . "');" : '') . "</script>\n";
            } else {
                // with the banner: GA4 per its consent setting, the Google Ads tag after advertising consent; the library loads once
                $loader = "<script>if(!window.__rtGtag){window.__rtGtag=1;var s=document.createElement('script');s.async=true;s.src='https://www.googletagmanager.com/gtag/js?id=" . $first . "';document.head.appendChild(s);" . $base . "}</script>\n";
                if ($ga !== '') {
                    $t = "<!-- Google tag (gtag.js): Analytics -->\n" . $loader . "<script>gtag('config','" . $ga . "');</script>\n";
                    $h .= Config::get('int_ga_consent') === 'advanced' ? $t : self::gate($t, 'analytics', '');
                }
                if ($aw !== '' && $aw !== $ga) {
                    $h .= self::gate("<!-- Google tag (gtag.js): Google Ads -->\n" . $loader . "<script>gtag('config','" . $aw . "');</script>\n", 'advertising', '');
                }
            }
        }
        // AdSense: the loader once, in <head> (Auto ads); without Auto ads only on pages with an ad unit (bodyClose)
        if (Config::adsenseOn() && Config::on('int_adsense_auto') && self::adsAllowed()) {
            $h .= self::adsenseLoader();
        }
        foreach (Snippets::active('head') as $s) {
            $h .= self::snippet($s);
        }
        return $h;
    }

    /* ================================================================ body */

    public static function bodyOpen(): string
    {
        if (!self::enabled()) {
            return '';
        }
        $h = '';
        // without JavaScript nobody can give consent, so the <noscript> part only exists when GTM does not wait for it
        if (Config::gtmOn() && Config::on('int_gtm_noscript') && !(Config::consentOn() && Config::get('int_gtm_consent') === 'basic')) {
            $h .= '<!-- Google Tag Manager (noscript) --><noscript><iframe src="https://www.googletagmanager.com/ns.html?id=' . Config::gtmId()
                . '" height="0" width="0" style="display:none;visibility:hidden" title="Google Tag Manager"></iframe></noscript><!-- End Google Tag Manager (noscript) -->' . "\n";
        }
        foreach (Snippets::active('body_open') as $s) {
            $h .= self::snippet($s);
        }
        return $h;
    }

    public static function bodyClose(): string
    {
        if (!self::enabled()) {
            return '';
        }
        $h = '';
        if (self::$adsenseUnits && !self::$adsenseLoader && Config::adsenseOn() && self::adsAllowed()) {
            $h .= self::adsenseLoader();                        // Auto ads off: the loader only where units were placed
        }
        foreach (Snippets::active('body_close') as $s) {
            $h .= self::snippet($s);
        }
        if (Config::consentOn()) {
            $h .= self::banner();
            self::$needJs = true;
        }
        if (self::$needJs) {
            $v = (int) @filemtime(APP_ROOT . '/assets/js/integrations.js');
            $h .= '<script src="' . e(asset('js/integrations.js')) . '?v=' . $v . '" defer></script>' . "\n";
        }
        return $h;
    }

    /* ================================================================ pieces */

    private static function adsenseLoader(): string
    {
        if (self::$adsenseLoader || isset(self::$loaded['adsbygoogle'])) {
            return '';
        }
        self::$adsenseLoader = true;
        self::$loaded['adsbygoogle'] = true;
        $tag = '<script async src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=' . Config::adsenseClient() . '" crossorigin="anonymous"></script>' . "\n";
        if (!Config::consentOn()) {
            return $tag;
        }
        return match (Config::get('int_adsense_consent')) {
            // non-personalised ads until the visitor accepts advertising cookies (applies from the next request)
            'npa'   => '<script>(window.adsbygoogle=window.adsbygoogle||[]).requestNonPersonalizedAds=(window.RTConsent&&RTConsent.has("advertising"))?0:1;</script>' . "\n" . $tag,
            'wait'  => self::gate($tag, 'advertising', ''),
            default => $tag,
        };
    }

    /** Consent Mode v2 defaults (denied) before any Google tag, then the visitor's saved choice. */
    private static function consentBootstrap(): string
    {
        $v = (int) Config::get('int_consent_version');
        return "<script>(function(){window.dataLayer=window.dataLayer||[];window.gtag=window.gtag||function(){dataLayer.push(arguments);};"
            . "gtag('consent','default',{ad_storage:'denied',ad_user_data:'denied',ad_personalization:'denied',analytics_storage:'denied',functionality_storage:'denied',personalization_storage:'denied',security_storage:'granted',wait_for_update:500});"
            . "var c=null;try{c=JSON.parse(localStorage.getItem('rt_consent')||'null');}catch(e){}if(!c||c.v!==" . $v . "){c=null;}"
            . "window.RTConsent={v:" . $v . ",state:c,has:function(k){return k==='necessary'||!!(this.state&&this.state[k]);}};"
            . "if(c){var g=function(b){return b?'granted':'denied';};gtag('consent','update',{ad_storage:g(c.advertising),ad_user_data:g(c.advertising),ad_personalization:g(c.advertising),analytics_storage:g(c.analytics),functionality_storage:g(c.functional),personalization_storage:g(c.functional)});}"
            . "})();</script>\n";
    }

    /** Wrap code in an inert <template> that integrations.js runs once consent and screen size allow. */
    private static function gate(string $code, string $consent, string $media, int $cap = 0, string $capKey = ''): string
    {
        self::$needJs = true;
        return '<template data-rt-run' . ($consent !== '' && $consent !== 'necessary' ? ' data-consent="' . e($consent) . '"' : '')
            . ($media !== '' ? ' data-media="' . e($media) . '"' : '') . ($cap > 0 ? ' data-cap="' . $cap . '" data-cap-key="' . e($capKey) . '"' : '') . '>' . $code . "</template>\n";
    }

    private static function media(string $devices): string
    {
        if ($devices === '' || $devices === 'all') {
            return '';
        }
        $q = [];
        foreach (explode(',', $devices) as $d) {
            if (isset(self::MEDIA[$d])) { $q[] = self::MEDIA[$d]; }
        }
        return count($q) === 3 ? '' : implode(', ', $q);
    }

    /** One custom code entry for this page (or '' when its targeting does not match). */
    private static function snippet(array $s): string
    {
        return Snippets::matches($s, self::$ctx) ? self::snippetBody($s) : '';
    }

    /** What a matching page receives for an entry (admin preview; nothing is registered as loaded). */
    public static function previewSnippet(array $s): string
    {
        $keep = self::$loaded;
        $js = self::$needJs;
        self::$loaded = [];
        $out = self::snippetBody($s + ['id' => 0, 'version' => 0]);
        self::$loaded = $keep;
        self::$needJs = $js;
        return $out;
    }

    private static function snippetBody(array $s): string
    {
        $code = self::dedupe((string) $s['code']);
        if (($s['placement'] ?? 'head') === 'head') {
            $code = Snippets::withoutCanonical($code);   // the page prints its one canonical itself (Seo::head)
        }
        if (trim($code) === '') {
            return '';
        }
        if ($s['loading'] !== 'as_is') {
            $attr = $s['loading'] === 'async' ? 'async' : 'defer';
            $code = (string) preg_replace_callback('#<script\b([^>]*\bsrc\s*=[^>]*)>#i', static fn ($m) => preg_match('/\b(async|defer)\b/i', $m[1]) ? $m[0] : '<script' . $m[1] . ' ' . $attr . '>', $code);
        }
        $label = "<!-- custom code #" . (int) $s['id'] . ' v' . (int) $s['version'] . " -->\n";
        $consent = Config::consentOn() ? (string) $s['consent'] : 'necessary';
        $media = self::media((string) $s['devices']);
        return $consent === 'necessary' && $media === '' ? $label . $code . "\n" : $label . self::gate($code, $consent, $media);
    }

    /** Remove <script src> tags whose library is already on the page (AdSense loader, gtag.js, the same URL). */
    public static function dedupe(string $html): string
    {
        return (string) preg_replace_callback('#<script\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\'][^>]*>\s*</script>\s*#i', static function (array $m): string {
            $k = self::scriptKey($m[1]);
            if (isset(self::$loaded[$k])) {
                return '';
            }
            self::$loaded[$k] = true;
            if ($k === 'adsbygoogle') { self::$adsenseLoader = true; }
            return $m[0];
        }, $html);
    }

    private static function scriptKey(string $src): string
    {
        $u = strtolower(html_entity_decode($src));
        if (str_contains($u, 'pagead2.googlesyndication.com/pagead/js/adsbygoogle.js')) { return 'adsbygoogle'; }
        if (str_contains($u, 'googletagmanager.com/gtag/js')) { return 'gtag'; }
        if (str_contains($u, 'googletagmanager.com/gtm.js')) { return 'gtm'; }
        return (string) preg_replace('#^(https?:)?//#', '', $u);
    }

    /* ================================================================ advertisements */

    /**
     * The advertisement for a placement ('' = none). Image ads of the placement rotate together, as before; a code,
     * AdSense, script or iframe ad with the highest priority is shown alone. $repeat = an extra copy (in-article):
     * only image and AdSense ads repeat, other code never runs twice on one page.
     */
    public static function ad(string $placement, bool $repeat = false): string
    {
        if (isset(self::$off[$placement])) {
            return '';
        }
        if (self::$ctx['preview']) {
            return self::previewBox($placement);                // previews never request a real ad
        }
        // A placement is shown once per page. A template that asks again (another include, a second code path) gets
        // nothing, so two banners of one placement never stand side by side; only a placement repeated on purpose
        // (in-article units between paragraphs) passes $repeat. Checked before the database is asked.
        if (!$repeat && isset(self::$shown[$placement])) {
            return '';
        }
        $rows = self::candidates($placement);
        if ($rows === []) {
            return '';
        }
        $top = $rows[0];
        if ($top['ad_type'] === 'image') {
            $img = array_values(array_filter($rows, static fn ($a) => $a['ad_type'] === 'image'));
            $slides = [];
            $devices = [];
            foreach ($img as $a) {
                foreach (ad_images($a) as $src) { $slides[] = ad_img_link($src, (string) ($a['target_url'] ?? ''), (string) ($a['title'] ?: 'Advertisement')); }
                $devices = array_merge($devices, $a['devices'] === 'all' ? ['desktop', 'tablet', 'mobile'] : explode(',', (string) $a['devices']));
            }
            if ($slides === []) {
                return '';
            }
            self::$shown[$placement] = true;
            return self::unit(ad_build_slider($slides), $placement, implode(',', array_unique($devices)), max(array_map(static fn ($a) => (int) $a['min_height'], $img)), (int) $img[0]['id']);
        }
        if ($repeat && !in_array($top['ad_type'], ['adsense'], true)) {
            return '';
        }
        $code = match ($top['ad_type']) {
            'adsense' => self::adsenseUnit($top),
            'iframe'  => self::iframeAd($top),
            default   => self::dedupe((string) $top['html_code']),
        };
        if (trim($code) === '') {
            return '';
        }
        $consent = Config::consentOn() && ($top['ad_type'] !== 'adsense' || Config::get('int_adsense_consent') === 'wait') ? 'advertising' : '';
        $media = self::media((string) $top['devices']);
        $cap = (int) $top['session_cap'];
        $inner = $consent !== '' || $media !== '' || $cap > 0 ? self::gate($code, $consent, $media, $cap, 'ad' . (int) $top['id']) : $code;
        self::$shown[$placement] = true;
        return self::unit($inner, $placement, (string) $top['devices'], (int) $top['min_height'], (int) $top['id']);
    }

    /** Placeholder in previews: where an ad would go, and which one. */
    private static function previewBox(string $placement): string
    {
        if (self::$ctx['ads_off'] || !Config::on('int_ads_on')) {
            return '';
        }
        $rows = Ads::eligible($placement);
        $label = Ads::PLACEMENTS[$placement][1] ?? $placement;
        $top = $rows[0] ?? null;
        return '<div class="ad-unit ad-preview" data-ad-preview="' . e($placement) . '" style="min-height:' . max(60, (int) ($top['min_height'] ?? 0)) . 'px">'
            . '<span><b>Ad placement:</b> ' . e($label) . '<br>' . ($top !== null ? 'Would show: ' . e((string) $top['title']) . ' (' . e(Ads::TYPES[(string) $top['ad_type']] ?? '') . ')' : 'No active ad here') . '</span></div>';
    }

    /** The unit box: device classes (CSS hides the whole labelled block elsewhere) and reserved height (no layout shift). */
    private static function unit(string $inner, string $placement, string $devices, int $minHeight, int $id): string
    {
        $cls = 'ad-unit ad-slot-responsive ad-p-' . preg_replace('/[^a-z0-9_]/', '', $placement);
        if ($devices !== '' && $devices !== 'all' && self::media($devices) !== '') {
            $cls .= ' rt-dev';
            foreach (explode(',', $devices) as $d) { $cls .= ' rt-dev-' . substr($d, 0, 1); }
        }
        return '<div class="' . $cls . '" data-ad="' . $id . '"' . ($minHeight > 0 ? ' style="min-height:' . $minHeight . 'px"' : '') . '>' . $inner . '</div>';
    }

    private static function adsenseUnit(array $a): string
    {
        $client = preg_match('/^ca-pub-\d{16}$/', (string) $a['ad_client']) ? (string) $a['ad_client'] : Config::adsenseClient();
        $slot = preg_replace('/\D/', '', (string) $a['ad_slot']);
        if ($client === '' || $slot === '') {
            return '';
        }
        self::$adsenseUnits = true;
        $fmt = (string) $a['ad_format'];
        // the attributes of Google's ad unit code for each format (AdSense → Ads → By ad unit)
        [$style, $extra] = match ($fmt) {
            'fluid'                               => ['display:block;text-align:center', ' data-ad-layout="in-article" data-ad-format="fluid"'],
            'rectangle', 'horizontal', 'vertical' => ['display:block', ' data-ad-format="' . $fmt . '"'],
            default                               => ['display:block', ' data-ad-format="auto" data-full-width-responsive="true"'],
        };
        return '<ins class="adsbygoogle" style="' . $style . '" data-ad-client="' . e($client) . '" data-ad-slot="' . e($slot) . '"' . $extra . '></ins>'
            . '<script>(window.adsbygoogle=window.adsbygoogle||[]).push({});</script>';
    }

    private static function iframeAd(array $a): string
    {
        $src = safe_http_url((string) $a['target_url']);
        if ($src === '' || !str_starts_with($src, 'https://')) {
            return '';
        }
        $h = max(50, (int) $a['min_height'] ?: 250);
        return '<iframe src="' . e($src) . '" title="' . e((string) ($a['title'] ?: 'Advertisement')) . '" width="100%" height="' . $h . '" loading="lazy" style="border:0;display:block" referrerpolicy="strict-origin-when-cross-origin" sandbox="allow-scripts allow-popups allow-popups-to-escape-sandbox allow-same-origin"></iframe>';
    }

    /**
     * Automatic in-story ads: at the first gap after top-level paragraph N (and every M after it, up to the maximum), only between two
     * top-level paragraphs, never inside a heading, list, table, quote, figure or embed, and only in long enough stories.
     */
    public static function inArticle(string $html, string $label = 'Advertisement in the story'): string
    {
        if (!Config::on('int_ads_inarticle_on') || isset(self::$off['in_article']) || (!self::adsAllowed() && !(self::$ctx['preview'] && Config::on('int_ads_on') && !self::$ctx['ads_off']))) {
            return $html;
        }
        if (text_word_count(strip_tags($html)) < (int) Config::get('int_ads_inarticle_words')) {
            return $html;
        }
        $after = max(1, (int) Config::get('int_ads_inarticle_after'));
        $every = max(0, (int) Config::get('int_ads_inarticle_every'));
        $max = max(1, (int) Config::get('int_ads_inarticle_max'));
        // the first gap between two paragraphs at or after paragraph N, then the next gap at least M paragraphs later
        $points = [];
        $next = $after;
        foreach (self::paragraphBreaks($html) as $n => $pos) {
            if (count($points) >= $max || ($points !== [] && $every === 0)) { break; }
            if ($n >= $next) {
                $points[] = $pos;
                $next = $n + max(1, $every);
            }
        }
        if ($points === []) {
            return $html;
        }
        $tag = mb_substr(trim(strip_tags(Config::get('int_ads_label'))), 0, 40);
        $out = '';
        $prev = 0;
        foreach ($points as $i => $pos) {
            $unit = self::ad('in_article', $i > 0);
            if ($unit === '') { break; }
            $out .= substr($html, $prev, $pos - $prev) . '<aside class="ad-slot ad-inline ad-slot-in-article" aria-label="' . e($label) . '">'
                . ($tag !== '' ? '<span class="ad-tag" aria-hidden="true">' . e($tag) . '</span>' : '') . $unit . '</aside>';
            $prev = $pos;
        }
        return $out . substr($html, $prev);
    }

    /**
     * Offsets right after the n-th top-level </p> that is followed by another top-level <p> (1-based n => offset).
     * A small tag scanner (the story HTML is already sanitised by App\Html): depth counts every non-void element.
     * @return array<int,int>
     */
    public static function paragraphBreaks(string $html): array
    {
        static $void = ['area' => 1, 'base' => 1, 'br' => 1, 'col' => 1, 'embed' => 1, 'hr' => 1, 'img' => 1, 'input' => 1, 'link' => 1, 'meta' => 1, 'source' => 1, 'track' => 1, 'wbr' => 1];
        preg_match_all('#<(/?)([a-zA-Z][a-zA-Z0-9-]*)\b[^>]*?(/?)>#', $html, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        $depth = 0;
        $tops = [];                                             // top-level elements: [name, start, end]
        $cur = null;
        foreach ($m as $t) {
            $name = strtolower($t[2][0]);
            $close = $t[1][0] === '/';
            $self = $t[3][0] === '/' || isset($void[$name]);
            $pos = $t[0][1];
            if ($close) {
                $depth = max(0, $depth - 1);
                if ($depth === 0 && $cur !== null) { $tops[] = [$cur, $pos + strlen($t[0][0])]; $cur = null; }
                continue;
            }
            if ($self) {
                if ($depth === 0) { $tops[] = [$name, $pos + strlen($t[0][0])]; }
                continue;
            }
            if ($depth === 0) { $cur = $name; }
            $depth++;
        }
        $out = [];
        $n = 0;
        for ($i = 0, $c = count($tops); $i < $c; $i++) {
            if ($tops[$i][0] !== 'p') { continue; }
            $n++;
            if (isset($tops[$i + 1]) && $tops[$i + 1][0] === 'p') { $out[$n] = $tops[$i][1]; }
        }
        return $out;
    }

    /* ================================================================ cookie banner */

    private static function banner(): string
    {
        $fn = Config::on('int_consent_functional');
        $pol = trim(Config::get('int_consent_policy'));
        $polUrl = $pol === '' ? '' : (str_starts_with($pol, '/') ? base_url(ltrim($pol, '/')) : $pol);
        $row = static fn (string $k, string $title, string $text, bool $locked = false): string =>
            '<li class="rtc-cat"><label><input type="checkbox" name="' . $k . '"' . ($locked ? ' checked disabled' : '') . '> <span><b>' . e($title) . '</b> ' . e($text) . '</span></label></li>';
        return '<section class="rtc" id="rt-consent" role="region" aria-labelledby="rtc-h" hidden data-version="' . (int) Config::get('int_consent_version') . '">'
            . '<div class="rtc-box"><h2 class="rtc-h" id="rtc-h">' . e(Config::get('int_consent_title')) . '</h2>'
            . '<p class="rtc-t">' . e(Config::get('int_consent_text')) . ($polUrl !== '' ? ' <a href="' . e($polUrl) . '">Privacy policy</a>' : '') . '</p>'
            . '<form class="rtc-prefs" id="rtc-prefs" hidden><fieldset><legend class="visually-hidden">Cookie categories</legend><ul>'
            . $row('necessary', 'Necessary', 'Sign-in, security and your cookie choice. Always on.', true)
            . $row('analytics', 'Analytics', 'Anonymous statistics about visits (for example Google Analytics).')
            . $row('advertising', 'Advertising', 'Ads and ad measurement (for example Google AdSense). Without it, ads are not personalised.')
            . ($fn ? $row('functional', 'Functional', 'Embedded content and features that remember settings.') : '')
            . '</ul></fieldset></form>'
            . '<div class="rtc-acts"><button type="button" class="btn btn-primary" data-rtc="all">Accept all</button>'
            . '<button type="button" class="btn btn-secondary" data-rtc="reject">Reject optional</button>'
            . '<button type="button" class="btn btn-secondary" data-rtc="custom" aria-expanded="false" aria-controls="rtc-prefs">Customize</button>'
            . '<button type="button" class="btn btn-primary" data-rtc="save" hidden>Save choices</button></div></div></section>' . "\n";
    }
}
