<?php

declare(strict_types=1);

/**
 * Tests of the website icon generator (App\SiteIcon) with the image engines of this server (Imagick and/or GD).
 * It replaces the current website icon while it runs and restores the previous settings at the end (the previous
 * generated files are not kept), so run it on a test copy:   php tools/site-icon-test.php --yes
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!in_array('--yes', $argv, true)) {
    fwrite(STDERR, "This test replaces the website icon of this site. Run it on a test copy, with --yes.\n");
    exit(2);
}
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\SiteIcon;
use App\Settings;

$pass = $fail = 0;
$t = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($detail !== '' ? '  — ' . $detail : '') . "\n";
};
$keys = ['site_icon_dir', 'site_icon_meta', 'site_icon_fit', 'site_icon_bg', 'site_icon_pad', 'brand_favicon'];
$saved = [];
foreach ($keys as $k) { $saved[$k] = Settings::raw($k); }
$tmp = sys_get_temp_dir() . '/sitc-' . bin2hex(random_bytes(3));
mkdir($tmp);
$px = static function (string $png, int $x, int $y): array {
    $g = imagecreatefrompng($png);
    $c = imagecolorsforindex($g, imagecolorat($g, $x, $y));
    return [$c['red'], $c['green'], $c['blue'], $c['alpha']];
};
echo 'Engines: imagick ' . (extension_loaded('imagick') ? 'yes' : 'no') . ', gd ' . (function_exists('imagecreatefrompng') ? 'yes' : 'no') . "\n";

// fixtures (GD writes PNG everywhere; WebP / JPEG through ImageEngine, whichever engine can write them)
$im = imagecreatetruecolor(512, 512);
imagealphablending($im, false);
imagesavealpha($im, true);
imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
imagefilledellipse($im, 256, 256, 400, 400, imagecolorallocate($im, 220, 20, 30));
imagepng($im, "$tmp/logo.png");
$wide = imagecreatetruecolor(800, 400);
imagefill($wide, 0, 0, imagecolorallocate($wide, 20, 60, 140));
imagefilledrectangle($wide, 0, 0, 99, 399, imagecolorallocate($wide, 0, 200, 0));
imagepng($wide, "$tmp/wide.png");
imagepng(imagecreatetruecolor(100, 100), "$tmp/small.png");
file_put_contents("$tmp/fake.png", "<?php echo 1; ?>\n" . str_repeat('x', 200));
$webp = App\ImageEngine::render("$tmp/logo.png", "$tmp/logo.webp", 'webp', [], 90)['ok'];
$jpg = App\ImageEngine::render("$tmp/wide.png", "$tmp/wide.jpg", 'jpg', [], 90)['ok'];

try {
    // validation
    $r = SiteIcon::inspect("$tmp/small.png");
    $t('a 100×100 image is refused', !$r['ok'] && str_contains($r['errors'][0] ?? '', 'at least 192'));
    $r = SiteIcon::inspect("$tmp/fake.png");
    $t('a file that is not an image is refused (contents, not the name)', !$r['ok'], $r['errors'][0] ?? '');
    $r = SiteIcon::inspect("$tmp/logo.png");
    $t('a transparent 512×512 PNG is accepted and recognised as transparent', $r['ok'] && $r['alpha'] && $r['width'] === 512);

    // generation
    $r = SiteIcon::generate("$tmp/logo.png", ['fit' => 'contain', 'bg' => 'transparent', 'pad' => 0], 'logo.png');
    $dir = APP_ROOT . '/assets/' . SiteIcon::dir();
    $t('generate from PNG', $r['ok'] && SiteIcon::active(), json_encode($r['errors']) . ' engine ' . $r['engine']);
    foreach (SiteIcon::PNG_SIZES as $f => $s) {
        $i = @getimagesize("$dir/$f");
        $t("$f is a valid {$s}×{$s} PNG", $i !== false && $i[0] === $s && $i[1] === $s && $i[2] === IMAGETYPE_PNG);
    }
    $t('favicon.ico holds 16, 32 and 48 px images', SiteIcon::icoSizes("$dir/favicon.ico") === [16, 32, 48]);
    $t('transparency kept: the corner of the 512 px icon is transparent, the centre is the logo colour', $px("$dir/android-chrome-512x512.png", 2, 2)[3] === 127 && array_slice($px("$dir/android-chrome-512x512.png", 256, 256), 0, 3) === [220, 20, 30]);
    $t('the Apple touch icon is never transparent (white behind a transparent logo)', $px("$dir/apple-touch-icon.png", 1, 1) === [255, 255, 255, 0]);
    $m = json_decode((string) file_get_contents("$dir/site.webmanifest"), true);
    $t('site.webmanifest lists the 192 and 512 icons', is_array($m) && count($m['icons']) >= 2 && str_contains($m['icons'][1]['src'], '512'));
    $t('browserconfig.xml points at the tile', str_contains((string) file_get_contents("$dir/browserconfig.xml"), 'mstile-150x150.png'));
    $tags = SiteIcon::tags();
    $t('HTML tags reference the versioned set', substr_count($tags, SiteIcon::dir()) >= 5 && str_contains($tags, 'theme-color'));
    $first = SiteIcon::dir();

    // a failing source never replaces a working set
    $r = SiteIcon::generate("$tmp/small.png");
    $t('a refused source leaves the current icons in place', !$r['ok'] && SiteIcon::dir() === $first && is_file(APP_ROOT . '/assets/' . $first . '/favicon.ico'));
    $r = SiteIcon::generate("$tmp/logo.png", ['fit' => 'contain', 'bg' => 'transparent', 'pad' => 0], 'logo.png');
    $t('the same image with the same options makes no duplicate set', $r['ok'] && !empty($r['unchanged']) && SiteIcon::dir() === $first);

    // contain / cover / background / padding, never distorted
    $src = $jpg ? "$tmp/wide.jpg" : "$tmp/wide.png";
    $r = SiteIcon::generate($src, ['fit' => 'contain', 'bg' => '#ffffff', 'pad' => 10], basename($src));
    $d = APP_ROOT . '/assets/' . SiteIcon::dir();
    $t('a new image replaces the set under a new name and the old set is deleted', $r['ok'] && SiteIcon::dir() !== $first && !is_dir(APP_ROOT . '/assets/' . $first));
    $c = $px("$d/android-chrome-512x512.png", 256, 256);
    $top = $px("$d/android-chrome-512x512.png", 256, 120);
    $t('contain: an 800×400 image is letterboxed (white above, image in the middle), not stretched', abs($c[2] - 140) < 12 && $top === [255, 255, 255, 0], json_encode([$c, $top]));
    $t('padding 10 %: the image starts at about 51 px from the left', $px("$d/android-chrome-512x512.png", 40, 256)[0] > 240 && $px("$d/android-chrome-512x512.png", 60, 256)[1] > 150);
    $r = SiteIcon::regenerate(['fit' => 'cover', 'bg' => 'transparent', 'pad' => 0]);
    $d = APP_ROOT . '/assets/' . SiteIcon::dir();
    $t('regenerate (cover): the square is filled and the sides are trimmed', $r['ok'] && $px("$d/android-chrome-512x512.png", 2, 256)[2] > 120 && $px("$d/android-chrome-512x512.png", 2, 256)[1] < 120, json_encode($px("$d/android-chrome-512x512.png", 2, 256)));
    if ($webp) {
        $r = SiteIcon::generate("$tmp/logo.webp", [], 'logo.webp');
        $t('generate from WebP (transparency kept)', $r['ok'] && $px(APP_ROOT . '/assets/' . SiteIcon::dir() . '/favicon-32x32.png', 0, 0)[3] === 127);
    } else {
        echo "SKIP WebP: no engine on this server writes WebP fixtures\n";
    }
    if (!$jpg) { echo "SKIP JPEG: no engine on this server writes JPEG fixtures (the contain test used PNG)\n"; }

    // removal
    SiteIcon::remove();
    $left = array_diff(scandir(APP_ROOT . '/assets/' . SiteIcon::ROOT) ?: [], ['.', '..']);
    $t('remove: no custom icon, files deleted, default icon in the tags', !SiteIcon::active() && $left === [] && str_contains(SiteIcon::tags(), 'favicon'));
} finally {
    foreach ($saved as $k => $v) { Settings::set($k, (string) ($v ?? '')); }
    Settings::flush();
    foreach (glob("$tmp/*") ?: [] as $f) { @unlink($f); }
    @rmdir($tmp);
}
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
