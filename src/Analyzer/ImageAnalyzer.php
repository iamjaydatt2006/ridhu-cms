<?php

declare(strict_types=1);

namespace App\Analyzer;

/**
 * Image checks: alt text (an empty alt on a decorative image is correct), dimensions, loading strategy
 * (the lead image must not be lazy), responsive sources, formats, file size and reachability.
 * Local images are measured on disk; other hosts get one HEAD request each through the SSRF guard.
 */
final class ImageAnalyzer
{
    public static function run(Document $d, Context $c): array
    {
        $C = static fn (...$a) => Check::make('images', ...$a);
        $imgs = array_values(array_filter($d->images, static fn ($i) => $i['src'] !== '' && !str_starts_with($i['src'], 'data:image/gif')));
        $content = array_values(array_filter($imgs, static fn ($i) => $i['inMain']));
        if ($content === []) {
            $fi = (string) ($c->article['featured_image'] ?? '');
            return [$C('img-none', 'Images', $c->pageType === 'article' || $c->mode === 'draft' ? ($fi !== '' ? 'pass' : 'warn') : 'na', 2, 'medium',
                $fi !== '' ? 'Lead image set; no images in the text.' : 'The article has no image.',
                'A large lead image is needed for Google Discover, social cards and AI answer previews.',
                'Add a lead image (1200 px wide or more) with alt text.')];
        }
        $out = [];
        $lead = $content[0];
        foreach ($content as $i) {
            if ($i['fetchpriority'] === 'high') { $lead = $i; break; }
        }
        $fi = (string) ($c->article['featured_image'] ?? '');
        if ($fi !== '') {
            foreach ($content as $i) { if (str_contains($i['src'], basename((string) parse_url($fi, PHP_URL_PATH)))) { $lead = $i; break; } }
        }
        $label = static fn (array $i): string => basename((string) parse_url($i['src'], PHP_URL_PATH)) ?: $i['src'];

        $missing = $emptyLinked = $fileAlt = [];
        // an alt that is only the file name (HTML Purifier writes one when alt is missing) describes nothing
        $isFileName = static fn (array $i): bool => $i['alt'] !== null && trim($i['alt']) !== ''
            && (strcasecmp(trim($i['alt']), basename((string) parse_url($i['src'], PHP_URL_PATH))) === 0
                || preg_match('/^[\w.-]+\.(?:jpe?g|png|webp|avif|gif|svg)$/i', trim($i['alt'])) === 1);
        foreach ($content as $i) {
            if ($i['alt'] === null) { $missing[] = $label($i); }
            elseif ($isFileName($i)) { $fileAlt[] = $label($i) . ' (alt is the file name)'; }
            elseif (trim($i['alt']) === '' && $i === $lead && !$i['hidden']) { $emptyLinked[] = $label($i) . ' (lead image)'; }
        }
        $out[] = $C('img-alt', 'Alt text', $missing !== [] || $fileAlt !== [] ? 'fail' : ($emptyLinked !== [] ? 'warn' : 'pass'), 3, 'high',
            $missing !== [] || $fileAlt !== [] ? trim(($missing !== [] ? count($missing) . ' of ' . count($content) . ' image(s) have no alt attribute. ' : '') . ($fileAlt !== [] ? count($fileAlt) . ' image(s) use the file name as alt text (the HTML sanitiser writes the file name when no alt was entered).' : '')) : ($emptyLinked !== [] ? 'The lead image has an empty alt.' : 'Every image has an alt attribute (empty alt marks decorative images, which is correct).'),
            'Alt text describes the picture for people who cannot see it and tells search engines what it shows. Decorative images should have alt="".',
            'Describe what the photo shows (who, what, where). Never invent details you cannot see in the picture.',
            ['items' => array_merge($missing, $fileAlt, $emptyLinked), 'element' => '<img alt>', 'fixer' => $c->articleId && $emptyLinked !== [] ? 'alt-from-library' : '']);

        $noDims = array_values(array_map($label, array_filter($content, static fn ($i) => $i['width'] === '' || $i['height'] === '')));
        $out[] = $C('img-dims', 'Width and height attributes', $noDims === [] ? 'pass' : 'warn', 2, 'medium',
            $noDims === [] ? 'Every image declares width and height.' : count($noDims) . ' image(s) without width/height.',
            'Declared dimensions let the browser reserve space, so the page does not jump while images load (layout shift, CLS).',
            'Add width and height (the CMS can add them for images from the media library).', ['items' => $noDims, 'fixer' => $c->articleId ? 'image-dims' : '']);

        $out[] = $C('img-lcp', 'Lead image loads first', $lead['loading'] === 'lazy' ? 'fail' : ($lead['fetchpriority'] === 'high' ? 'pass' : 'warn'), 2, 'high',
            'Lead image ' . $label($lead) . ': loading=' . ($lead['loading'] ?: 'eager (default)') . ', fetchpriority=' . ($lead['fetchpriority'] ?: 'not set') . '.',
            'The first large image is usually the Largest Contentful Paint. Lazy-loading it delays the page; fetchpriority="high" speeds it up.',
            $lead['loading'] === 'lazy' ? 'Remove loading="lazy" from the lead image.' : 'Add fetchpriority="high" to the lead image.', ['element' => '<img src="' . $lead['src'] . '">', 'location' => $c->pageType === 'article' ? 'article.php (dyn-figure)' : '']);

        $notLazy = [];
        foreach ($content as $i) {
            if ($i !== $lead && $i['loading'] !== 'lazy') { $notLazy[] = $label($i); }
        }
        $out[] = $C('img-lazy', 'Lazy loading below the fold', count($content) < 2 ? 'na' : ($notLazy === [] ? 'pass' : 'warn'), 1, 'low',
            count($content) < 2 ? 'Only one image.' : ($notLazy === [] ? 'All other images use loading="lazy".' : count($notLazy) . ' image(s) after the lead image load immediately.'),
            'Images further down need not load before the reader gets there; lazy loading saves data and speeds up the first view.',
            'Add loading="lazy" decoding="async" to images below the lead image.', ['items' => $notLazy]);

        $local = static fn (array $i): ?string => preg_match('#^(?:https?://[^/]+)?/?(assets/uploads/[^?\#]+)#', $i['abs'] ?: $i['src'], $m) && (\App\Analyzer\Fetcher::isOwn($i['abs']) || !preg_match('#^https?://#', $i['src'])) ? APP_ROOT . '/' . $m[1] : null;
        $noSrcset = [];
        foreach ($content as $i) {
            if (!$i['srcset'] && ($p = $local($i)) !== null && is_file($p) && ((int) (@getimagesize($p)[0] ?? 0)) > 800) { $noSrcset[] = $label($i); }
        }
        $out[] = $C('img-srcset', 'Responsive image sizes', $noSrcset === [] ? 'pass' : 'warn', 1, 'low',
            $noSrcset === [] ? 'Large local images offer srcset sizes (or no large local images).' : count($noSrcset) . ' large image(s) without srcset.',
            'Phones should download a smaller copy; srcset/sizes let the browser choose.',
            'Use images from the media library; it creates the sizes and the site adds srcset.', ['items' => $noSrcset]);

        $formats = [];
        $bad = [];
        foreach ($content as $i) {
            $ext = strtolower((string) pathinfo((string) parse_url($i['src'], PHP_URL_PATH), PATHINFO_EXTENSION));
            $ext = $ext === 'jpeg' ? 'jpg' : ($ext ?: 'unknown');
            $formats[$ext] = ($formats[$ext] ?? 0) + 1;
            if (in_array($ext, ['bmp', 'tif', 'tiff', 'heic', 'heif'], true)) { $bad[] = $label($i); }
        }
        $modern = ($formats['webp'] ?? 0) + ($formats['avif'] ?? 0);
        $out[] = $C('img-format', 'Image formats', $bad !== [] ? 'fail' : ($modern >= count($content) - ($formats['svg'] ?? 0) ? 'pass' : 'warn'), 1, $bad ? 'medium' : 'low',
            implode(', ', array_map(static fn ($k, $v) => strtoupper($k) . ' ' . $v, array_keys($formats), $formats)) . '.',
            'WebP and AVIF are much smaller than JPEG/PNG at the same quality; BMP/TIFF/HEIC are not shown by every browser.',
            'Upload through the media library: it converts to WebP. Images on other hosts cannot be converted here.', ['items' => $bad]);

        // size and reachability (max 12 images)
        $heavy = $broken = [];
        $checked = 0;
        foreach (array_slice($content, 0, 12) as $i) {
            $p = $local($i);
            if ($p !== null) {
                $checked++;
                if (!is_file($p)) { $broken[] = $label($i) . ' (file missing)'; continue; }
                if (filesize($p) > 400 * 1024) { $heavy[] = $label($i) . ' (' . round(filesize($p) / 1024) . ' KB)'; }
                continue;
            }
            if (!preg_match('#^https?://#', $i['abs'])) { continue; }
            [$code, $len] = self::head($i['abs']);
            if ($code === 429) { continue; }   // rate-limited by the other host: not tested, not counted as broken
            $checked++;
            if ($code !== 200) { $broken[] = $label($i) . ' (HTTP ' . ($code ?: 'no answer') . ')'; }
            elseif ($len > 400 * 1024) { $heavy[] = $label($i) . ' (' . round($len / 1024) . ' KB)'; }
        }
        $out[] = $C('img-reach', 'Images load', $checked === 0 ? 'na' : ($broken === [] ? 'pass' : 'fail'), 3, 'critical',
            $checked === 0 ? 'No image could be tested.' : ($broken === [] ? $checked . ' image(s) tested; all load.' : count($broken) . ' image(s) do not load.'),
            'A broken image leaves a gap in the story and an error for crawlers.', 'Replace or re-upload the missing image.', ['items' => $broken]);
        $out[] = $C('img-size', 'Image file size', $checked === 0 ? 'na' : ($heavy === [] ? 'pass' : 'warn'), 1, 'low',
            $heavy === [] ? 'No tested image is larger than 400 KB.' : count($heavy) . ' image(s) larger than 400 KB.',
            'Large files slow the page on mobile data.', 'Use the media library (WebP, sized copies) or compress the image.', ['items' => $heavy]);

        $out[] = $C('img-caption', 'Lead image caption or credit', $c->pageType === 'article' || $c->mode === 'draft' ? ($lead['caption'] !== '' || trim((string) ($c->article['image_caption'] ?? '') . ($c->article['image_credit'] ?? '')) !== '' ? 'pass' : 'warn') : 'na', 1, 'low',
            $lead['caption'] !== '' ? 'Caption: “' . mb_strimwidth($lead['caption'], 0, 80, '…') . '”.' : 'The lead image has no caption or credit.',
            'News photos normally carry a caption and the photographer or agency; it adds context and attribution.',
            'Add the caption and credit you have; leave them empty if they are unknown.');
        return $out;
    }

    /** HEAD through the SSRF guard. @return array{0:int,1:int} status, content-length */
    private static function head(string $url): array
    {
        $chk = Fetcher::check($url);
        if ($chk['error'] !== '' || !\App\Http::curlUsable()) {
            return [0, 0];
        }
        $c = curl_init($chk['url']);
        curl_setopt_array($c, [CURLOPT_NOBODY => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'Mozilla/5.0 RidhuSEOAnalyzer/1.0', CURLOPT_RETURNTRANSFER => true]
            + ($chk['resolve'] !== null ? [CURLOPT_RESOLVE => [$chk['resolve']]] : [CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4]));
        curl_exec($c);
        $code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
        $len = (int) curl_getinfo($c, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
        curl_close($c);
        if (in_array($code, [301, 302, 307, 308], true)) {
            $code = 200;   // redirected image: reachable (the browser follows it)
        }
        return [$code === 405 || $code === 403 ? 200 : $code, max(0, $len)];
    }
}
