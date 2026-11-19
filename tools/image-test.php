<?php

declare(strict_types=1);

/**
 * Image processing tests (App\ImageEngine, App\Media). Runs real conversions on generated fixtures and
 * verifies every output from its bytes. Engines are switched off with ImageEngine::$disabled to test the
 * fallbacks; an engine that is not installed here is reported as NOT TESTED, never as passed.
 *
 *   php tools/image-test.php
 *
 * Media-library rows and files created by the test are removed at the end.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/includes/bootstrap.php';

use App\Database;
use App\ImageEngine as IE;
use App\Media;

$pass = $fail = $skip = 0;
$t = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($detail !== '' ? '  — ' . $detail : '') . "\n";
    $ok ? $pass++ : $fail++;
};
$na = static function (string $name, string $why) use (&$skip): void {
    echo 'NOT TESTED ' . $name . '  — ' . $why . "\n";
    $skip++;
};
$use = static function (array $off): void { IE::$disabled = $off; IE::reset(); };

$dir = sys_get_temp_dir() . '/ridhu-img-' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
$f = static fn (string $n): string => $dir . '/' . $n;

// ---------------------------------------------------------------- fixtures
$use([]);
$caps = IE::caps();
$hasImagick = $caps['imagick']['write'] !== [];
$hasGd = function_exists('gd_info');
$hasFf = $caps['ffmpeg']['path'] !== '';
if (!$hasGd) {
    echo "GD is needed to generate the test fixtures.\n";
    exit(1);
}
// opaque photo-like PNG and a PNG with a fully transparent corner
$im = imagecreatetruecolor(1600, 1000);
for ($y = 0; $y < 1000; $y += 50) { imagefilledrectangle($im, 0, $y, 1599, $y + 49, imagecolorallocate($im, intdiv($y, 4) % 255, 120, 200 - intdiv($y, 8) % 200)); }
imagepng($im, $f('photo.png'));
$a = imagecreatetruecolor(800, 600);
imagealphablending($a, false);
imagesavealpha($a, true);
imagefill($a, 0, 0, imagecolorallocatealpha($a, 0, 0, 0, 127));
imagefilledellipse($a, 400, 300, 500, 400, imagecolorallocatealpha($a, 220, 30, 30, 0));
imagepng($a, $f('alpha.png'));
imagegif($im, $f('flat.gif'));
if (function_exists('imagejpeg') && !empty(gd_info()['JPEG Support'])) {   // a real JPEG fixture: GD when it can, else ffmpeg
    imagejpeg($im, $f('photo.jpg'), 90);
} elseif ($hasFf) {
    IE::run([$caps['ffmpeg']['path'], '-y', '-v', 'error', '-i', $f('photo.png'), '-q:v', '4', $f('photo.jpg')], 60);
}
$jpgOk = is_file($f('photo.jpg')) && (IE::probe($f('photo.jpg'))['format'] ?? '') === 'jpg';

/** Render and check the output really is $fmt at the expected size (content, not extension). */
$conv = static function (string $src, string $fmt, array $ops = []) use ($f): array {
    $out = $f('out-' . bin2hex(random_bytes(3)) . '.' . $fmt);
    $r = IE::render($src, $out, $fmt, $ops, 80);
    $p = $r['ok'] ? IE::probe($out) : null;
    return $r + ['probe' => $p, 'path' => $out, 'real' => $p !== null && $p['format'] === $fmt];
};
/** Alpha of pixel (x, y) of a PNG written by the test (0 = opaque, 127 = transparent). */
$alphaAt = static function (string $png, int $x, int $y): int {
    $g = @imagecreatefrompng($png);
    return $g ? (imagecolorat($g, $x, $y) >> 24) & 0x7F : -1;
};

// ---------------------------------------------------------------- 1 / 3. Imagick available
if ($hasImagick) {
    $use([]);
    $r = $conv($f('photo.png'), 'webp', ['width' => 800]);
    $t('1 Imagick + GD: Imagick is the active engine', IE::environment()['active'] === 'imagick' && $r['engine'] === 'imagick' && $r['real']);
    $use(['gd']);
    $r = $conv($f('photo.png'), 'png', ['width' => 400]);
    $t('3 GD off, Imagick on: Imagick processes images', $r['ok'] && $r['engine'] === 'imagick' && $r['real']);
} else {
    $env = IE::environment();
    $na('1 Imagick and GD both available', 'Imagick is not available in this PHP (' . PHP_BINARY . ($env['loadable'] ? '' : ', which cannot load extensions') . ')');
    $na('3 GD unavailable, Imagick available', 'same reason');
}

// ---------------------------------------------------------------- 2. Imagick unavailable, GD available (this server: plus ffmpeg)
$use(['imagick']);
$env = IE::environment();
$t('2 no Imagick: an engine is still active', $env['active'] !== '' && $env['any'], 'active ' . $env['active'] . ', photos via ' . ($env['photo_engine'] ?: 'none'));
$t('2 no Imagick: diagnostics recommend Imagick, not an error state', !$env['imagick'] && str_contains(implode(' ', $env['recommend']), 'Imagick'));
$r = $conv($f('photo.png'), 'png', ['width' => 640]);
$t('2 resize PNG (GD)', $r['ok'] && $r['engine'] === 'gd' && $r['real'] && $r['probe']['width'] === 640 && $r['probe']['height'] === 400, ($r['engine'] ?: '-') . ' ' . ($r['probe']['width'] ?? '?') . '×' . ($r['probe']['height'] ?? '?'));
$r = $conv($f('photo.png'), 'png', ['crop' => [100, 100, 600, 300]]);
$t('2 crop PNG (GD)', $r['ok'] && $r['probe']['width'] === 600 && $r['probe']['height'] === 300);
$r = $conv($f('flat.gif'), 'png', ['width' => 320]);
$t('2 GIF → PNG thumbnail', $r['ok'] && $r['real'] && $r['probe']['width'] === 320);
$r = $conv($f('photo.png'), 'png', ['width' => 5000]);
$t('2 never upscaled', $r['ok'] && $r['probe']['width'] === 1600);
if ($jpgOk) {
    $r = $conv($f('photo.jpg'), 'jpg', ['width' => 800]);
    $t('2 JPEG resize + compression', $r['ok'] && $r['real'] && $r['probe']['width'] === 800 && $r['bytes'] < filesize($f('photo.jpg')), $r['engine'] . ', ' . $r['bytes'] . ' bytes');
} else {
    $na('2 JPEG resize', 'no engine here can write a JPEG fixture');
}

// ---------------------------------------------------------------- GD only (no Imagick, no ffmpeg)
$use(['imagick', 'ffmpeg']);
$g = IE::caps()['gd'];
$t('GD only: PNG still processed', ($r = $conv($f('photo.png'), 'png', ['width' => 300]))['ok'] && $r['engine'] === 'gd');
if (!in_array('jpg', $g['read'], true)) {
    $r = $conv($jpgOk ? $f('photo.jpg') : $f('photo.png'), 'webp');
    $t('GD only without JPEG/WebP support: clear error, nothing written', !$r['ok'] && str_contains($r['error'], 'No image library') && !is_file($r['path']), $r['error']);
    $env = IE::environment();
    $t('GD only: diagnostics say GD cannot process JPEG', $env['photo_engine'] === '' && str_contains(implode(' ', $env['recommend']), 'JPEG'));
} else {
    $t('GD only: JPEG → WebP', ($r = $conv($f('photo.jpg'), 'webp'))['ok'] && $r['real']);
}

// ---------------------------------------------------------------- ffmpeg only
if ($hasFf) {
    $use(['imagick', 'gd']);
    $r = $conv($f('photo.png'), 'png', ['width' => 500]);
    $t('GD off (ffmpeg only): images still processed', $r['ok'] && $r['engine'] === 'ffmpeg' && $r['real']);
}

// ---------------------------------------------------------------- 4. neither
$use(['imagick', 'gd', 'ffmpeg']);
$env = IE::environment();
$r = $conv($f('photo.png'), 'webp');
$t('4 no engine: active engine is none, diagnostics explain it', $env['active'] === '' && !$env['any'] && str_contains(implode(' ', $env['recommend']), 'stored and served as uploaded'));
$t('4 no engine: render fails with a clear message and writes nothing', !$r['ok'] && str_contains($r['error'], 'No image library') && !is_file($r['path']), $r['error']);
$t('4 no engine: dimensions are still read (from the header)', (IE::probe($f('photo.png'))['width'] ?? 0) === 1600);

// ---------------------------------------------------------------- 5 / 6 / 7. bad input
$use(['imagick']);
file_put_contents($f('text.jpg'), "<?php echo 'not an image'; ?>\n");
$t('5 text file named .jpg is refused', IE::probe($f('text.jpg')) === null);
$bmp = imagecreatetruecolor(20, 20);
imagebmp($bmp, $f('pic.bmp'));
$t('5 BMP is not an accepted format', IE::probe($f('pic.bmp')) === null);
file_put_contents($f('pic.tif'), "II*\0" . str_repeat("\0", 200));
$t('5 TIFF is not an accepted format', IE::probe($f('pic.tif')) === null);
file_put_contents($f('fake.png'), "\x89PNG\r\n\x1a\n" . random_bytes(300));
$t('6 random bytes behind a PNG signature are refused', IE::probe($f('fake.png')) === null);
if ($jpgOk) {
    $b = (string) file_get_contents($f('photo.jpg'));
    file_put_contents($f('cut.jpg'), substr($b, 0, (int) (strlen($b) * 0.3)));   // header intact, image data truncated
    $r = $conv($f('cut.jpg'), 'webp', ['width' => 400]);
    $t('6 truncated JPEG: handled without a crash', is_array($r) && (!$r['ok'] || $r['real']), $r['ok'] ? 'decoded what was there' : $r['error']);
}
// a 30000 × 30000 PNG header in a few hundred bytes: refused from the header, never decoded
$ihdr = pack('NN', 30000, 30000) . "\x08\x06\0\0\0";
$bomb = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . $ihdr . pack('N', crc32('IHDR' . $ihdr))
      . pack('N', 0) . 'IEND' . pack('N', crc32('IEND'));
file_put_contents($f('bomb.png'), $bomb);
$mem = memory_get_usage();
try {
    Media::storeFile($f('bomb.png'), 'bomb.png', ['keep_source' => true]);
    $t('7 decompression bomb refused', false, 'it was accepted');
} catch (\RuntimeException $e) {
    $t('7 decompression bomb refused before decoding', str_contains($e->getMessage(), 'megapixels') && memory_get_usage() - $mem < 5_000_000, $e->getMessage());
}
$big = $f('big.png');
file_put_contents($big, (string) file_get_contents($f('photo.png')) . str_repeat("\0", App\MediaSettings::maxBytes() + 1));
try {
    Media::storeFile($big, 'big.png', ['keep_source' => true]);
    $t('7 file over the size limit refused', false);
} catch (\RuntimeException $e) {
    $t('7 file over the size limit refused', str_contains($e->getMessage(), 'limit'), $e->getMessage());
}

// ---------------------------------------------------------------- 8 / 9. transparency, WebP, AVIF
$use(['imagick']);
if (IE::engineFor('png', 'webp') !== '') {
    $r = $conv($f('alpha.png'), 'webp');
    $back = $f('alpha-back.png');
    $ok = $r['ok'] && $r['real'] && IE::render($r['path'], $back, 'png')['ok'];
    $t('8 transparent PNG → WebP keeps transparency', $ok && $r['probe']['has_alpha'] === true && $alphaAt($back, 5, 5) === 127 && $alphaAt($back, 400, 300) === 0,
        'corner alpha ' . ($ok ? $alphaAt($back, 5, 5) : '?') . ', centre ' . ($ok ? $alphaAt($back, 400, 300) : '?'));
} else {
    $na('8 transparent PNG → WebP', 'no engine here writes WebP');
}
$r = $conv($f('alpha.png'), 'png', ['width' => 400]);
$t('8 transparent PNG resized keeps transparency', $r['ok'] && $alphaAt($r['path'], 2, 2) === 127 && $alphaAt($r['path'], 200, 150) === 0);
if (IE::engineFor('png', 'avif') === 'ffmpeg') {
    $r = $conv($f('alpha.png'), 'avif');
    $t('8 transparent PNG → AVIF via ffmpeg is refused (would lose transparency)', !$r['ok'] && str_contains($r['error'], 'transparency'), $r['error']);
}
if ($jpgOk && IE::engineFor('jpg', 'webp') !== '') {
    $r = $conv($f('photo.jpg'), 'webp', ['width' => 1200]);
    $t('9 JPEG → WebP (content is WebP)', $r['real'] && $r['probe']['width'] === 1200, $r['engine'] . ', ' . $r['bytes'] . ' bytes');
} else {
    $na('9 JPEG → WebP', 'not supported by the engines here');
}
if ($jpgOk && IE::engineFor('jpg', 'avif') !== '') {
    $r = $conv($f('photo.jpg'), 'avif', ['width' => 800]);
    $t('9 JPEG → AVIF (content is AVIF)', $r['real'] && $r['probe']['width'] === 800, $r['engine'] . ', ' . $r['bytes'] . ' bytes');
} else {
    $na('9 JPEG → AVIF', 'no engine here writes AVIF');
}
$use(['imagick', 'ffmpeg']);   // GD only here: no WebP writer
if (IE::engineFor('png', 'webp') === '') {
    $r = $conv($f('photo.png'), 'webp');
    $t('9 WebP impossible: refused, no file renamed to .webp', !$r['ok'] && !is_file($r['path']), $r['error']);
}

// ---------------------------------------------------------------- 10. media library end to end
$maxId = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM media');
$made = [];
$lib = static function (string $label, array $off, string $src, callable $check) use ($use, $t, $f, &$made): void {
    $use($off);
    $copy = $f('lib-' . bin2hex(random_bytes(3)) . '.' . pathinfo($src, PATHINFO_EXTENSION));
    // unique bytes so the duplicate check does not return an earlier test upload
    copy($src, $copy);
    try {
        $up = Media::storeFile($copy, 'image-test ' . $label . '.' . pathinfo($src, PATHINFO_EXTENSION), ['keep_source' => true, 'allow_duplicate' => true, 'sync' => true, 'hint' => 'image-test']);
        $made[] = $up['id'];
        $m = Media::find($up['id']);
        $d = Media::derivatives($up['id']);
        $check($up, $m, $d);
    } catch (\Throwable $e) {
        $t('10 ' . $label, false, $e->getMessage());
    }
};
$fileReal = static function (string $rel): bool {
    $p = IE::probe(Media::abs($rel));
    return $p !== null && $p['format'] === strtolower((string) pathinfo($rel, PATHINFO_EXTENSION) === 'jpeg' ? 'jpg' : (string) pathinfo($rel, PATHINFO_EXTENSION));
};
$lib('upload + optimise + responsive sizes (no Imagick)', ['imagick'], $jpgOk ? $f('photo.jpg') : $f('photo.png'), static function ($up, $m, $d) use ($t, $fileReal): void {
    $files = array_merge([(string) $m['url']], array_map(static fn ($x) => (string) $x['url'], $d));
    $t('10 upload + optimise + responsive sizes (no Imagick)', $up['status'] === 'optimized' && count($d) >= 2 && array_filter($files, static fn ($r) => !$fileReal($r)) === [],
        $up['status'] . ', delivered ' . $m['format'] . ' ' . $m['width'] . '×' . $m['height'] . ', ' . count($d) . ' sizes, every file\'s content matches its extension');
});
$lib('upload with no engine: stored as uploaded', ['imagick', 'gd', 'ffmpeg'], $f('photo.png'), static function ($up, $m, $d) use ($t): void {
    $t('10 upload with no engine: stored and served as uploaded', $up['status'] === 'stored' && $m['optimize_status'] === 'skipped' && is_file(Media::abs((string) $m['url'])) && $m['format'] === 'png',
        $up['message']);
});
$lib('GD only: PNG optimised in its own format', ['imagick', 'ffmpeg'], $f('alpha.png'), static function ($up, $m, $d) use ($t, $fileReal): void {
    $t('10 GD only: PNG optimised, sizes made, format kept honest', in_array($up['status'], ['optimized'], true) && $fileReal((string) $m['url']) && array_filter($d, static fn ($x) => !$fileReal((string) $x['url'])) === [],
        $up['status'] . ', ' . $m['format'] . ', ' . count($d) . ' sizes');
});

// ---------------------------------------------------------------- 11. optional watermark (Media Settings), off by default
$wmKeys = ['media_wm_enabled', 'media_wm_image', 'media_wm_text', 'media_wm_position', 'media_wm_opacity', 'media_wm_size', 'media_wm_min_width'];
$wmSaved = [];
foreach ($wmKeys as $k) { $wmSaved[$k] = App\Settings::raw($k); }
$wmSet = static function (array $v) use ($wmKeys): void { foreach ($wmKeys as $k) { App\Settings::set($k, (string) ($v[$k] ?? '')); } App\Settings::flush(); };
/** RGB of pixel (x, y) of a PNG written by the test. */
$rgbAt = static function (string $png, int $x, int $y): array { $g = @imagecreatefrompng($png); if (!$g) return [-1, -1, -1]; $c = imagecolorat($g, $x, $y); return [($c >> 16) & 255, ($c >> 8) & 255, $c & 255]; };
$diff = static fn (array $a, array $b): int => abs($a[0] - $b[0]) + abs($a[1] - $b[1]) + abs($a[2] - $b[2]);
$use(['imagick']);
$wmSet(['media_wm_enabled' => '0']);
$r = $conv($f('photo.png'), 'png', ['watermark' => true]);
$t('11 watermark is off by default: nothing drawn', $r['ok'] && empty($r['watermarked']));
// a logo of our own (no brand): a solid red square, set as the site logo for the test only
$logoRel = 'uploads/wm-test-' . bin2hex(random_bytes(3)) . '.png';
$lg = imagecreatetruecolor(200, 200); imagefill($lg, 0, 0, imagecolorallocate($lg, 230, 20, 20)); imagepng($lg, APP_ROOT . '/assets/' . $logoRel);
$savedLogo = App\Settings::raw('brand_logo');
App\Settings::set('brand_logo', '/assets/' . $logoRel); App\Settings::flush();
$wmSet(['media_wm_enabled' => '1', 'media_wm_image' => 'site_logo', 'media_wm_text' => '', 'media_wm_position' => 'bottom-right', 'media_wm_opacity' => '100', 'media_wm_size' => '20', 'media_wm_min_width' => '400']);
$srcHash = sha1_file($f('photo.png'));
foreach ([['imagick', ['gd', 'ffmpeg']], ['gd', ['imagick', 'ffmpeg']], ['ffmpeg', ['imagick', 'gd']]] as [$eng, $off]) {
    if (($eng === 'ffmpeg' && !$hasFf) || ($eng === 'imagick' && !$hasImagick)) { continue; }   // Imagick: tested in CI
    $use($off);
    $plain = IE::render($f('photo.png'), $f("plain-$eng.png"), 'png', [], 80);
    $r = $conv($f('photo.png'), 'png', ['watermark' => true]);
    $lay = App\Watermark::layout(1600, 1000);
    $cx = $lay['lx'] + intdiv($lay['lw'], 2); $cy = $lay['ly'] + intdiv($lay['lh'], 2);
    $in = $r['ok'] ? $rgbAt($r['path'], $cx, $cy) : [-1, -1, -1];
    $far = $r['ok'] ? $diff($rgbAt($r['path'], 100, 100), $rgbAt($f("plain-$eng.png"), 100, 100)) : 999;
    if ($eng === 'imagick' && !($in[0] > 200 && $in[1] < 60)) {                 // diagnostics for CI
        echo '    imagick ' . \Imagick::getVersion()['versionString'] . ', logo colorspace ' . (new \Imagick(APP_ROOT . '/assets/' . $logoRel))->getImageColorspace() . ', output type ' . (new \Imagick($r['path']))->getImageType() . "\n";
    }
    $t("11 logo watermark drawn by $eng in the chosen corner, rest of the image unchanged", $r['ok'] && !empty($r['watermarked']) && $in[0] > 200 && $in[1] < 60 && $far < 6,
        "logo box {$lay['lx']},{$lay['ly']} {$lay['lw']}×{$lay['lh']}; pixel there " . implode(',', $in) . "; elsewhere Δ$far");
}
$t('11 the source file is never modified', sha1_file($f('photo.png')) === $srcHash);
$use(['imagick']);
$r = $conv($f('alpha.png'), 'png', ['watermark' => true]);   // 800 px wide
$wmSet(['media_wm_enabled' => '1', 'media_wm_image' => 'site_logo', 'media_wm_min_width' => '1000', 'media_wm_size' => '20', 'media_wm_opacity' => '60', 'media_wm_position' => 'bottom-right']);
$r = $conv($f('alpha.png'), 'png', ['watermark' => true]);
$t('11 images narrower than the minimum width stay clean', $r['ok'] && empty($r['watermarked']));
foreach ([['ffmpeg', ['imagick', 'gd']], ['imagick', ['gd', 'ffmpeg']]] as [$eng, $off]) {
  if (($eng === 'ffmpeg' && (!$hasFf || App\Watermark::font() === '')) || ($eng === 'imagick' && !$hasImagick)) { continue; }
    $use($off);
    $wmSet(['media_wm_enabled' => '1', 'media_wm_image' => 'none', 'media_wm_text' => "© Test 'quote': 100%", 'media_wm_position' => 'top-left', 'media_wm_opacity' => '100', 'media_wm_size' => '30', 'media_wm_min_width' => '400']);
    IE::render($f('photo.png'), $f('plain-t.png'), 'png', [], 80);
    $r = $conv($f('photo.png'), 'png', ['watermark' => true]);
    $lay = App\Watermark::layout(1600, 1000);
    $changed = 0;
    if ($r['ok']) { for ($x = $lay['tm']; $x < $lay['tm'] + 300; $x += 3) { for ($y = $lay['ty']; $y < $lay['ty'] + $lay['fs']; $y += 3) { if ($diff($rgbAt($r['path'], $x, $y), $rgbAt($f('plain-t.png'), $x, $y)) > 60) { $changed++; } } } }
    $t("11 text watermark (quotes, colon, percent in the text) drawn by $eng", $r['ok'] && $changed > 20, $changed . ' changed sample points in the text area');
}
if (!$hasImagick) { $na('11 watermark with Imagick', 'Imagick is not available here (CI runs it)'); }
$wmSet($wmSaved + array_fill_keys($wmKeys, ''));
foreach ($wmSaved as $k => $v) { if ($v === null) { Database::execute('DELETE FROM settings WHERE setting_key = :k', [':k' => $k]); } }
$savedLogo === null ? Database::execute("DELETE FROM settings WHERE setting_key = 'brand_logo'") : App\Settings::set('brand_logo', $savedLogo);
App\Settings::flush();
@unlink(APP_ROOT . '/assets/' . $logoRel);
$t('11 watermark settings restored', App\Settings::raw('brand_logo') === $savedLogo && !App\MediaSettings::on('media_wm_enabled') === ($wmSaved['media_wm_enabled'] !== '1'));

// ---------------------------------------------------------------- cleanup
$use([]);
$ids = array_values(array_unique(array_merge($made, array_map('intval', array_column(Database::select('SELECT id FROM media WHERE id > :m AND original_name LIKE :n', [':m' => $maxId, ':n' => 'image-test %']), 'id')))));
if ($ids !== []) {
    $in = implode(',', array_map('intval', $ids));
    $paths = [];
    foreach (Database::select("SELECT url FROM media WHERE id IN ($in) UNION SELECT url FROM media_derivatives WHERE media_id IN ($in)") as $row) { $paths[] = Media::abs((string) $row['url']); }
    foreach (Database::select("SELECT * FROM media_trash WHERE media_id IN ($in)") as $row) {
        foreach ($row as $k => $v) { if (is_string($v) && preg_match('#^(storage|assets)/#', ltrim($v, '/'))) { $paths[] = APP_ROOT . '/' . ltrim($v, '/'); } }
    }
    foreach (array_unique($paths) as $p) {
        $real = realpath($p);
        if ($real !== false && (str_starts_with($real, APP_ROOT . '/assets/uploads/') || str_starts_with($real, APP_ROOT . '/storage/'))) { @unlink($real); }
    }
    foreach (['media_derivatives', 'media_jobs', 'media_log', 'media_metadata', 'media_trash', 'media_usage', 'media_category_map', 'media_gallery_items'] as $tbl) {
        Database::execute("DELETE FROM `$tbl` WHERE media_id IN ($in)");
    }
    Database::execute("DELETE FROM media WHERE id IN ($in)");
}
array_map('unlink', glob($dir . '/*') ?: []);
@rmdir($dir);
$left = (int) Database::scalar("SELECT COUNT(*) FROM media WHERE original_name LIKE 'image-test %'");
$t('cleanup: test media rows and files removed', $left === 0 && !is_dir($dir));

echo "\n$pass passed, $fail failed, $skip not tested\n";
exit($fail === 0 ? 0 : 1);
