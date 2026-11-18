<?php

declare(strict_types=1);

/**
 * Sanitiser regression test: malicious payloads must be neutralised and the
 * supported article HTML must survive. Run: php tools/sanitizer-test.php
 * Exit code 0 = all pass. No database needed.
 */

require dirname(__DIR__) . '/src/Html.php';

use App\Html;

$attacks = [
    'script tag'          => '<p>a</p><script>alert(1)</script>',
    'script mixed case'   => '<ScRiPt>alert(1)</sCrIpT>',
    'img onerror'         => '<img src="x.jpg" onerror="alert(1)">',
    'svg onload'          => '<svg onload="alert(1)"><circle r="5"/></svg>',
    'svg in img data'     => '<img src="data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9YWxlcnQoMSk+">',
    'javascript href'     => '<a href="javascript:alert(1)">x</a>',
    'entity javascript'   => '<a href="jav&#x61;script&colon;alert(1)">x</a>',
    'tab in scheme'       => "<a href=\"java\tscript:alert(1)\">x</a>",
    'vbscript'            => '<a href="vbscript:msgbox(1)">x</a>',
    'data html link'      => '<a href="data:text/html,<script>alert(1)</script>">x</a>',
    'iframe untrusted'    => '<iframe src="https://evil.example/x"></iframe>',
    'iframe srcdoc'       => '<iframe srcdoc="<script>alert(1)</script>"></iframe>',
    'object'              => '<object data="x.swf"></object>',
    'embed'               => '<embed src="x.swf">',
    'form'                => '<form action="https://evil.example"><input name="p"><button>Go</button></form>',
    'meta refresh'        => '<meta http-equiv="refresh" content="0;url=https://evil.example">',
    'style tag'           => '<style>body{display:none}</style><p>x</p>',
    'style url()'         => '<p style="background:url(javascript:alert(1))">x</p>',
    'style expression'    => '<p style="width:expression(alert(1))">x</p>',
    'style overlay'       => '<div style="position:fixed;top:0;left:0;width:100%;height:100%;z-index:9999">x</div>',
    'link stylesheet'     => '<link rel="stylesheet" href="https://evil.example/x.css">',
    'base href'           => '<base href="https://evil.example/">',
    'onmouseover quoted'  => '<p onmouseover=\'alert(1)\'>x</p>',
    'onfocus autofocus'   => '<div tabindex="1" autofocus onfocus="alert(1)">x</div>',
    'math'                => '<math><mi xlink:href="javascript:alert(1)">x</mi></math>',
    'unknown script src'  => '<script src="https://evil.example/x.js"></script>',
    'broken nesting'      => '<p><b><i>x</p></b><img src=x onerror=alert(1)//',
    'placeholder forgery' => '<p>KEEPEMBED000000000000X0Z</p>',
];
$mustNotContain = ['<script', 'onerror', 'onload', 'onmouseover', 'onfocus', 'javascript:', 'vbscript:', 'data:', '<iframe', '<object', '<embed',
    '<form', '<input', '<meta', '<style', '<svg', '<math', 'expression(', 'url(', '<link', '<base', 'position:fixed', 'evil.example'];

$keep = [
    'headings'     => ['<h2>Title</h2><h3>Sub</h3>', ['<h2>Title</h2>', '<h3>Sub</h3>']],
    'inline'       => ['<p><strong>b</strong> <em>i</em> <u>u</u> <s>s</s> <sub>2</sub><sup>3</sup> <code>c</code></p>', ['<strong>b</strong>', '<u>u</u>', '<s>s</s>', '<sub>2</sub>', '<code>c</code>']],
    'lists'        => ['<ul><li>a</li></ul><ol><li>b</li></ol>', ['<ul><li>a</li></ul>', '<ol><li>b</li></ol>']],
    'blockquote'   => ['<blockquote><p>q</p></blockquote>', ['<blockquote><p>q</p></blockquote>']],
    'figure'       => ['<figure class="image"><img src="/assets/a.jpg" alt="A" width="800" height="450" loading="lazy" decoding="async"><figcaption>Cap</figcaption></figure>', ['<figure class="image">', 'loading="lazy"', 'decoding="async"', '<figcaption>Cap</figcaption>']],
    'table'        => ['<table><caption>T</caption><thead><tr><th scope="col">H</th></tr></thead><tbody><tr><td colspan="2">D</td></tr></tbody><tfoot><tr><td>F</td></tr></tfoot></table>', ['<caption>T</caption>', 'scope="col"', 'colspan="2"', '<tfoot>']],
    'pre code'     => ['<pre><code class="language-php">echo 1;</code></pre>', ['<pre><code class="language-php">echo 1;</code></pre>']],
    'hr div span'  => ['<div class="note" id="n1"><span class="x">t</span></div><hr>', ['<div class="note" id="n1">', '<span class="x">t</span>', '<hr']],
    'new tab link' => ['<a href="https://example.com" target="_blank">x</a>', ['target="_blank"', 'noopener']],
    'mailto link'  => ['<a href="mailto:desk@example.com">m</a>', ['href="mailto:desk@example.com"']],
    'align style'  => ['<p style="text-align:center;color:red">c</p>', ['text-align:center']],
    'youtube'      => ['<figure class="media"><oembed url="https://www.youtube.com/watch?v=dQw4w9WgXcQ"></oembed></figure>', ['https://www.youtube.com/embed/dQw4w9WgXcQ']],
    'yt iframe'    => ['<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ" onload="alert(1)"></iframe>', ['src="https://www.youtube.com/embed/dQw4w9WgXcQ"']],
];

$fail = 0;
foreach ($attacks as $name => $html) {
    foreach ([Html::clean($html), Html::forStorage($html)] as $mode => $out) {
        $low = strtolower($out);
        foreach ($mustNotContain as $bad) {
            if (str_contains($low, $bad) && !($bad === 'onload' && str_contains($low, 'youtube'))) {
                $fail++;
                printf("FAIL  %-20s %s contains %s: %s\n", $name, $mode ? 'store' : 'render', $bad, $out);
            }
        }
    }
}
foreach ($keep as $name => [$html, $needles]) {
    $out = Html::clean($html);
    foreach ($needles as $n) {
        if (!str_contains($out, $n)) {
            $fail++;
            printf("FAIL  keep %-15s missing %s in: %s\n", $name, $n, $out);
        }
    }
    if (str_contains(strtolower($out), 'color:red') || str_contains(strtolower($out), 'onload')) {
        $fail++;
        printf("FAIL  keep %-15s leaked disallowed attribute: %s\n", $name, $out);
    }
}
// Storage keeps oEmbed editable and is idempotent.
$st = Html::forStorage($keep['youtube'][0]);
if (!str_contains($st, '<oembed url="https://www.youtube.com/watch?v=dQw4w9WgXcQ">')) { $fail++; echo "FAIL  storage oembed: $st\n"; }
if (Html::forStorage($st) !== $st) { $fail++; echo "FAIL  storage not idempotent\n"; }

$total = count($attacks) * 2 + count($keep) + 2;
echo $fail === 0 ? "OK    sanitizer: {$total} checks passed\n" : "\n{$fail} failure(s)\n";
exit($fail === 0 ? 0 : 1);
