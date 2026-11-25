<?php defined('APP_ROOT') || exit; ?>
<footer class="cms-foot"><?= e(cms_name()) ?> · managing <?= e(site_name()) ?></footer>
</main><!-- /.content -->
</div><!-- /.main -->
</div><!-- /.app -->
<?php if (!empty($adminRichText)): $vend = static fn (string $f): string => e(base_url('assets/vendor/' . $f)) . '?v=' . filemtime(APP_ROOT . '/assets/vendor/' . $f); ?>
<script src="<?= $vend('dompurify/purify.min.js') ?>"></script>
<script src="<?= $vend('jodit/jodit.min.js') ?>"></script>
<script src="<?= $vend('codemirror6/ridhu-codemirror.min.js') ?>"></script>
<script src="<?= $vend('js-beautify/beautify-html.min.js') ?>"></script>
<script>
window.RIDHU_EDITOR = <?= json_encode([
    'csrf'       => csrf_token(),
    'upload'     => 'media-upload.php',
    // what media-upload.php accepts (Media Settings), so the editor can refuse a wrong file before sending it
    'accept'     => 'image/jpeg,image/png,image/gif,image/webp' . (App\MediaSettings::on('media_allow_avif') ? ',image/avif' : '') . (App\MediaSettings::on('media_allow_svg') ? ',image/svg+xml' : '')
        . (App\MediaSettings::on('media_allow_video') ? ',video/mp4,video/webm,video/ogg' : ''),
    'maxBytes'   => App\MediaSettings::maxBytes(),
    'elements'   => App\Html::ALLOWED_ELEMENTS,
    'media'      => App\Html::MEDIA_ELEMENTS,
    'attributes' => App\Html::ALLOWED_ATTRIBUTES,
    'css'        => App\Html::ALLOWED_CSS,
    'frames'     => App\Html::IFRAME_HOSTS,
    'wpm'        => 200,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) ?>;
</script>
<script src="editor.js?v=<?= filemtime(dirname(__DIR__) . '/editor.js') ?>"></script>
<?php endif; ?>
<script src="admin.js?v=<?= filemtime(dirname(__DIR__) . '/admin.js') ?>"></script>
</body>
</html>
