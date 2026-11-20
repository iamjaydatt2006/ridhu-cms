<?php

declare(strict_types=1);

namespace App\Analyzer;

use App\Database;
use App\Seo;

/**
 * Safe, deterministic fixes for a stored article. preview() shows the exact change; apply() makes it only
 * after the administrator confirmed it. Nothing is invented: descriptions come from the article's own
 * summary/text, dimensions from the image files, alt text only from the media library entry of the same image.
 * These changes do not alter what the story says, so its modification date (dateModified) is not touched.
 */
final class Fixes
{
    public const LABELS = ['meta-desc' => 'Use a description generated from the article', 'image-dims' => 'Add width and height to images',
                           'heading-ids' => 'Give headings unique ids', 'alt-from-library' => 'Use the alt text stored in the media library'];

    /** @return array{ok:bool,message:string,current?:string,new?:string,changes?:list<string>} */
    public static function preview(int $articleId, string $fixer): array
    {
        $a = Database::selectOne('SELECT * FROM articles WHERE id = :id', [':id' => $articleId]);
        if ($a === null) {
            return ['ok' => false, 'message' => 'Article not found.'];
        }
        switch ($fixer) {
            case 'meta-desc':
                $new = Seo::description((string) ($a['meta_desc'] ?? ''), (string) ($a['subtitle'] ?? ''), (string) $a['content']);
                if (trim((string) ($a['meta_desc'] ?? '')) !== '') {
                    return ['ok' => false, 'message' => 'The article already has its own meta description.'];
                }
                return $new === '' ? ['ok' => false, 'message' => 'There is no text to build a description from.'] : ['ok' => true, 'message' => 'The description will be stored in the article\'s SEO fields.', 'current' => '(none: generated at render time)', 'new' => $new];
            case 'image-dims':
                [$html, $changes] = self::dims((string) $a['content']);
                return $changes === [] ? ['ok' => false, 'message' => 'No image in the text is missing dimensions that can be read from a local file.'] : ['ok' => true, 'message' => count($changes) . ' image(s) will get width and height.', 'changes' => $changes];
            case 'heading-ids':
                [$html, $changes] = self::ids((string) $a['content']);
                return $changes === [] ? ['ok' => false, 'message' => 'Every heading already has a unique id.'] : ['ok' => true, 'message' => count($changes) . ' heading id(s) will be set.', 'changes' => $changes];
            case 'alt-from-library':
                $lib = \App\Media::forUrl((string) ($a['featured_image'] ?? ''));
                if (trim((string) ($a['image_alt'] ?? '')) !== '') {
                    return ['ok' => false, 'message' => 'The lead image already has alt text.'];
                }
                if ($lib === null || $lib['alt'] === '' || $lib['decorative']) {
                    return ['ok' => false, 'message' => 'The media library has no alt text for this image. Write one in the editor: describe only what the photo shows.'];
                }
                return ['ok' => true, 'message' => 'The alt text recorded for this image in the media library will be used.', 'current' => '(empty)', 'new' => $lib['alt']];
        }
        return ['ok' => false, 'message' => 'Unknown fix.'];
    }

    public static function apply(int $articleId, string $fixer, ?int $by): array
    {
        $p = self::preview($articleId, $fixer);
        if (!$p['ok']) {
            return $p;
        }
        $a = (array) Database::selectOne('SELECT * FROM articles WHERE id = :id', [':id' => $articleId]);
        $before = \App\Collab\Revisions::snapshot($articleId);   // a fix is a new version (revision history, merges)
        switch ($fixer) {
            case 'meta-desc':
                Database::execute('UPDATE articles SET meta_desc = :v WHERE id = :id', [':v' => $p['new'], ':id' => $articleId]);
                break;
            // The stored text is already sanitised and these fixers only add integer sizes or escaped slug ids,
            // so it is not run through HTML Purifier again (that would also add file-name alts the preview never showed).
            case 'image-dims':
                Database::execute('UPDATE articles SET content = :v WHERE id = :id', [':v' => self::dims((string) $a['content'])[0], ':id' => $articleId]);
                break;
            case 'heading-ids':
                Database::execute('UPDATE articles SET content = :v WHERE id = :id', [':v' => self::ids((string) $a['content'])[0], ':id' => $articleId]);
                break;
            case 'alt-from-library':
                Database::execute('UPDATE articles SET image_alt = :v WHERE id = :id', [':v' => $p['new'], ':id' => $articleId]);
                break;
        }
        \App\Collab\Revisions::commit($articleId, $before, 'bulk', null, 'SEO Analyzer fix: ' . (self::LABELS[$fixer] ?? $fixer), $by);
        \App\SitemapStore::dirtyArticle($articleId);
        \App\Cache::forget('home_data_v1');
        \App\SeoLog::add('info', 'analyzer', 'Analyzer fix “' . (self::LABELS[$fixer] ?? $fixer) . '” applied to article #' . $articleId, ['by' => $by]);
        return ['ok' => true, 'message' => 'Applied: ' . (self::LABELS[$fixer] ?? $fixer) . '.'];
    }

    /** @return array{0:string,1:list<string>} */
    private static function dims(string $html): array
    {
        $changes = [];
        $out = (string) preg_replace_callback('#<img\b[^>]*>#i', static function ($m) use (&$changes) {
            $tag = $m[0];
            if (preg_match('/\swidth\s*=/i', $tag) && preg_match('/\sheight\s*=/i', $tag)) { return $tag; }
            if (!preg_match('/\ssrc\s*=\s*"([^"]+)"/i', $tag, $s)) { return $tag; }
            $dims = seo_img_dims(html_entity_decode($s[1]));
            if ($dims === null) { return $tag; }
            $changes[] = basename((string) parse_url($s[1], PHP_URL_PATH)) . ': ' . $dims[0] . '×' . $dims[1];
            $tag = (string) preg_replace('/\s(width|height)\s*=\s*"[^"]*"/i', '', $tag);
            return (string) preg_replace('#\s*/?>$#', ' width="' . $dims[0] . '" height="' . $dims[1] . '">', $tag);
        }, $html);
        return [$out, $changes];
    }

    /** @return array{0:string,1:list<string>} */
    private static function ids(string $html): array
    {
        $used = [];
        $changes = [];
        $out = (string) preg_replace_callback('#<h([2-6])(\s[^>]*)?>(.*?)</h\1>#is', static function ($m) use (&$used, &$changes) {
            $attrs = $m[2] ?? '';
            if (preg_match('/\sid\s*=\s*"([^"]+)"/i', $attrs, $idm) && !isset($used[$idm[1]])) {
                $used[$idm[1]] = true;
                return $m[0];
            }
            $text = Seo::plain($m[3]);
            if ($text === '') { return $m[0]; }
            $id = slugify($text) ?: 'section';
            $base = $id;
            $n = 2;
            while (isset($used[$id])) { $id = $base . '-' . $n++; }
            $used[$id] = true;
            $changes[] = 'h' . $m[1] . ' “' . mb_strimwidth($text, 0, 50, '…') . '” → #' . $id;
            $attrs = (string) preg_replace('/\sid\s*=\s*"[^"]*"/i', '', $attrs);
            return '<h' . $m[1] . $attrs . ' id="' . e($id) . '">' . $m[3] . '</h' . $m[1] . '>';
        }, $html);
        return [$out, $changes];
    }
}
