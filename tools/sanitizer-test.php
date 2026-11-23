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
    // HTML5 media and the editor's style properties
    'video js src'        => '<video src="javascript:alert(1)" onplay="alert(1)" controls></video>',
    'source js src'       => '<video controls><source src="javascript:alert(1)" type="video/mp4"></video>',
    'track data src'      => '<video controls><source src="/a.mp4"><track src="data:text/vtt,x" kind="captions"></video>',
    'video poster js'     => '<video controls poster="javascript:alert(1)"><source src="/a.mp4"></video>',
    'audio onerror'       => '<audio controls onerror="alert(1)"><source src="/a.mp3"></audio>',
    'img srcset js'       => '<img src="/a.jpg" alt="a" srcset="javascript:alert(1) 1x, /b.jpg 2x">',
    'details ontoggle'    => '<details open ontoggle="alert(1)"><summary>s</summary>x</details>',
    'font-family inject'  => '<p style="font-family:expression(alert(1)), Arial">x</p>',
    'color url'           => '<p style="color:url(javascript:alert(1));background-color:url(https://evil.example/x.png)">x</p>',
    'picture js srcset'   => '<picture><source srcset="javascript:alert(1)"><img src="/a.jpg" alt="a"></picture>',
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
    'pre code'     => ['<pre><code class="language-php">echo 1;</code></pre>', ['<code class="language-php">echo 1;</code></pre>']],
    'hr div span'  => ['<div class="note" id="n1"><span class="x">t</span></div><hr>', ['<div class="note" id="n1">', '<span class="x">t</span>', '<hr']],
    'new tab link' => ['<a href="https://example.com" target="_blank">x</a>', ['target="_blank"', 'noopener']],
    'mailto link'  => ['<a href="mailto:desk@example.com">m</a>', ['href="mailto:desk@example.com"']],
    'align style'  => ['<p style="text-align:center;position:absolute">c</p>', ['text-align:center']],
    'editor style' => ['<p style="color:rgb(255,0,0);background-color:#ff0;font-size:18px;font-family:Faustina,Georgia,serif;line-height:1.5;margin-left:20px">s</p>',
        ['color:rgb(255,0,0)', 'background-color:#ff0', 'font-size:18px', 'font-family:Faustina, Georgia, serif', 'line-height:1.5', 'margin-left:20px']],
    'text html5'   => ['<p><mark>m</mark> <del datetime="2026-01-01">d</del> <ins>i</ins> <small>s</small> <abbr title="T">A</abbr> <cite>c</cite> <q>q</q> <dfn>d</dfn> <time datetime="2026-11-23">t</time> <kbd>k</kbd> <samp>s</samp> <var>v</var> <bdi>b</bdi> <bdo dir="rtl">o</bdo> a<wbr>b <ruby>漢<rp>(</rp><rt>kan</rt><rp>)</rp></ruby></p>',
        ['<mark>m</mark>', '<del datetime="2026-01-01">', '<ins>i</ins>', '<abbr title="T">', '<q>q</q>', '<time datetime="2026-11-23">', '<kbd>k</kbd>', '<bdo dir="rtl">', '<wbr', '<rt>kan</rt>']],
    'lists html5'  => ['<ol start="3" type="a" reversed><li value="5">x</li></ol><dl><dt>T</dt><dd>D</dd></dl>', ['start="3"', 'type="a"', 'reversed', 'value="5"', '<dt>T</dt>', '<dd>D</dd>']],
    'details'      => ['<details open><summary>More</summary><p>x</p></details>', ['<details open', '<summary>More</summary>']],
    'video file'   => ['<figure class="media"><video controls preload="metadata"><source src="/assets/uploads/a.mp4" type="video/mp4"></video><figcaption>V</figcaption></figure>', ['<video', 'controls', 'src="/assets/uploads/a.mp4"', '<figcaption>V</figcaption>']],
    'indent'       => ['<p style="margin-left:40px">x</p>', ['margin-left:40px']],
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
    if (str_contains(strtolower($out), 'position:') || str_contains(strtolower($out), 'onload')) {
        $fail++;
        printf("FAIL  keep %-15s leaked disallowed attribute: %s\n", $name, $out);
    }
}
// Storage keeps oEmbed editable and is idempotent.
$st = Html::forStorage($keep['youtube'][0]);
if (!str_contains($st, '<oembed url="https://www.youtube.com/watch?v=dQw4w9WgXcQ">')) { $fail++; echo "FAIL  storage oembed: $st\n"; }
if (Html::forStorage($st) !== $st) { $fail++; echo "FAIL  storage not idempotent\n"; }
// Fonts the editor does not offer are removed; storing twice changes nothing.
$ff = Html::forStorage('<p style="font-family:Comic Sans MS, Papyrus">x</p>');
if (str_contains($ff, 'font-family')) { $fail++; echo "FAIL  unknown font kept: $ff\n"; }
$ed = Html::forStorage($keep['editor style'][0] . $keep['text html5'][0] . $keep['video file'][0]);
if (Html::forStorage($ed) !== $ed) { $fail++; echo "FAIL  editor markup storage not idempotent\n"; }

$total = count($attacks) * 2 + count($keep) + 4;
echo $fail === 0 ? "OK    sanitizer: {$total} checks passed\n" : "\n{$fail} failure(s)\n";
exit($fail === 0 ? 0 : 1);
