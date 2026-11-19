<?php

declare(strict_types=1);

namespace App;

/**
 * Image galleries (media_galleries + media_gallery_items) and the library's folders and categories.
 * Public galleries have a page at /gallery/{slug} and can be placed in an article with the shortcode
 * [gallery id=12] on its own line. Private and draft galleries are visible in the admin only.
 */
final class MediaGalleries
{
    public const STATUSES = ['public' => 'Public', 'private' => 'Private', 'draft' => 'Draft'];
    public const LAYOUTS = ['grid' => 'Grid', 'masonry' => 'Masonry', 'carousel' => 'Carousel'];

    public static function all(): array
    {
        return Database::select('SELECT g.*, (SELECT COUNT(*) FROM media_gallery_items i WHERE i.gallery_id = g.id) AS items,
                                         COALESCE(c.url, (SELECT m.url FROM media_gallery_items i JOIN media m ON m.id = i.media_id WHERE i.gallery_id = g.id ORDER BY i.position LIMIT 1)) AS cover_url
                                   FROM media_galleries g LEFT JOIN media c ON c.id = g.cover_media_id ORDER BY g.updated_at DESC, g.id DESC');
    }

    public static function find(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM media_galleries WHERE id = :id', [':id' => $id]);
    }

    public static function findBySlug(string $slug): ?array
    {
        return Database::selectOne('SELECT * FROM media_galleries WHERE slug = :s', [':s' => $slug]);
    }

    /** Items in order, with the library text (an item caption overrides the image caption). */
    public static function items(int $galleryId, bool $publicOnly = false): array
    {
        return Database::select("SELECT m.id, m.url, m.width, m.height, m.alt_text, m.title, m.caption AS media_caption, m.credit, m.decorative, m.visibility, m.status,
                                        i.caption, i.position FROM media_gallery_items i JOIN media m ON m.id = i.media_id
                                  WHERE i.gallery_id = :g" . ($publicOnly ? " AND m.status = 'active' AND m.visibility = 'public'" : '') . ' ORDER BY i.position, m.id', [':g' => $galleryId]);
    }

    /** @return array{0:int,1:list<string>} id, errors */
    public static function save(array $d, int $id, ?int $by): array
    {
        $title = trim(mb_substr(strip_tags((string) ($d['title'] ?? '')), 0, 200));
        $errors = [];
        if ($title === '') {
            $errors[] = 'Enter a title.';
        }
        $slug = slugify(trim((string) ($d['slug'] ?? '')) ?: $title) ?: 'gallery';
        $slug = mb_substr($slug, 0, 200);
        $base = $slug;
        $n = 2;
        while ((int) Database::scalar('SELECT COUNT(*) FROM media_galleries WHERE slug = :s AND id <> :id', [':s' => $slug, ':id' => $id]) > 0) {
            $slug = $base . '-' . $n++;
        }
        $status = isset(self::STATUSES[$d['status'] ?? '']) ? (string) $d['status'] : MediaSettings::get('media_gallery_status');
        $layout = isset(self::LAYOUTS[$d['layout'] ?? '']) ? (string) $d['layout'] : MediaSettings::get('media_gallery_layout');
        $cover = (int) ($d['cover_media_id'] ?? 0) ?: null;
        if ($cover !== null && Media::find($cover) === null) {
            $cover = null;
        }
        if ($errors !== []) {
            return [$id, $errors];
        }
        $p = [':t' => $title, ':s' => $slug, ':d' => trim(mb_substr(strip_tags((string) ($d['description'] ?? '')), 0, 5000)) ?: null, ':c' => $cover, ':st' => $status, ':l' => $layout];
        if ($id > 0) {
            Database::execute('UPDATE media_galleries SET title = :t, slug = :s, description = :d, cover_media_id = :c, status = :st, layout = :l, updated_at = NOW() WHERE id = :id', $p + [':id' => $id]);
        } else {
            Database::execute('INSERT INTO media_galleries (title, slug, description, cover_media_id, status, layout, created_by, created_at, updated_at) VALUES (:t, :s, :d, :c, :st, :l, :by, NOW(), NOW())', $p + [':by' => $by]);
            $id = Database::lastInsertId();
        }
        // items: ordered media ids with optional captions
        if (isset($d['items']) && is_array($d['items'])) {
            $pdo = Database::pdo();
            $pdo->beginTransaction();
            try {
                Database::execute('DELETE FROM media_gallery_items WHERE gallery_id = :g', [':g' => $id]);
                $pos = 0;
                foreach ($d['items'] as $mid) {
                    $mid = (int) $mid;
                    if ($mid <= 0) { continue; }
                    $cap = trim(mb_substr(strip_tags((string) ($d['captions'][$mid] ?? '')), 0, 500));
                    Database::execute("INSERT IGNORE INTO media_gallery_items (gallery_id, media_id, position, caption) SELECT :g, id, :p, :c FROM media WHERE id = :m AND type = 'image' AND status = 'active'",
                        [':g' => $id, ':p' => $pos++, ':c' => $cap !== '' ? $cap : null, ':m' => $mid]);
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
        }
        foreach (array_column(self::items($id), 'id') as $mid) {
            MediaJobs::enqueue('usage', (int) $mid);                 // public galleries protect their images
        }
        SitemapStore::dirty(['image']);
        return [$id, []];
    }

    public static function delete(int $id): void
    {
        $items = array_column(self::items($id), 'id');
        Database::execute('DELETE FROM media_galleries WHERE id = :id', [':id' => $id]);
        foreach ($items as $mid) {
            MediaJobs::enqueue('usage', (int) $mid);
        }
    }

    public static function url(array $g): string
    {
        return base_url('gallery/' . rawurlencode((string) $g['slug']));
    }

    /**
     * Responsive markup for a public gallery (used on /gallery/{slug} and for [gallery id=N] in articles).
     * The first image is not lazy-loaded when $eager (it may be the largest image in view).
     */
    public static function render(array $g, bool $eager = false, bool $heading = false): string
    {
        $items = self::items((int) $g['id'], true);
        if ($items === []) {
            return '';
        }
        $layout = isset(self::LAYOUTS[$g['layout'] ?? '']) ? (string) $g['layout'] : 'grid';
        $h = '<figure class="mg mg-' . e($layout) . '" data-gallery="' . (int) $g['id'] . '">';
        if ($heading) {
            $h .= '<figcaption class="mg-head"><a href="' . e(self::url($g)) . '">' . e((string) $g['title']) . '</a> <span>' . count($items) . ' photos</span></figcaption>';
        }
        $h .= '<ul class="mg-list" role="list"' . ($layout === 'carousel' ? ' tabindex="0" aria-label="' . e((string) $g['title']) . ': photos, scroll sideways"' : '') . '>';
        foreach ($items as $i => $it) {
            $alt = (int) $it['decorative'] === 1 ? '' : (string) ($it['alt_text'] ?: '');
            $cap = trim((string) ($it['caption'] ?: $it['media_caption'] ?: ''));
            $src = '/' . ltrim((string) $it['url'], '/');
            $h .= '<li class="mg-item"><figure><img src="' . e($src) . '"' . img_srcset($src, $layout === 'carousel' ? '(max-width:760px) 100vw, 760px' : '(max-width:576px) 50vw, (max-width:992px) 33vw, 300px')
                . ' alt="' . e($alt) . '"' . ((int) $it['width'] > 0 ? ' width="' . (int) $it['width'] . '" height="' . (int) $it['height'] . '"' : '')
                . ($eager && $i === 0 ? ' fetchpriority="high"' : ' loading="lazy"') . ' decoding="async">';
            if ($cap !== '' || !empty($it['credit'])) {
                $h .= '<figcaption>' . e($cap) . (!empty($it['credit']) ? ' <small class="mg-credit">' . e((string) $it['credit']) . '</small>' : '') . '</figcaption>';
            }
            $h .= '</figure></li>';
        }
        return $h . '</ul></figure>';
    }

    /** Replace [gallery id=N] paragraphs in cleaned article HTML with the gallery (public galleries only). */
    public static function embed(string $html): string
    {
        if (!str_contains($html, '[gallery')) {
            return $html;
        }
        return (string) preg_replace_callback('#(?:<p>\s*)?\[gallery\s+id\s*=\s*["\']?(\d+)["\']?\s*\](?:\s*</p>)?#i', static function (array $m): string {
            $g = self::find((int) $m[1]);
            return $g !== null && $g['status'] === 'public' ? self::render($g, false, true) : '';
        }, $html);
    }

    // ------------------------------------------------------------------ folders and categories

    public static function folders(): array
    {
        return Database::select('SELECT f.*, (SELECT COUNT(*) FROM media m WHERE m.folder_id = f.id AND m.status = \'active\') AS n FROM media_folders f ORDER BY f.name');
    }

    public static function categories(): array
    {
        return Database::select('SELECT c.*, (SELECT COUNT(*) FROM media_category_map x JOIN media m ON m.id = x.media_id WHERE x.category_id = c.id AND m.status = \'active\') AS n FROM media_categories c ORDER BY c.name');
    }

    /** Add a folder or category by name; returns its id (existing one when the name is taken). */
    public static function addTerm(string $table, string $name): int
    {
        if (!in_array($table, ['media_folders', 'media_categories'], true)) {
            return 0;
        }
        $name = trim(mb_substr(strip_tags($name), 0, 120));
        if ($name === '') {
            return 0;
        }
        $slug = slugify($name) ?: 'item-' . substr(sha1($name), 0, 6);
        $id = (int) Database::scalar("SELECT id FROM `$table` WHERE slug = :s", [':s' => $slug]);
        if ($id > 0) {
            return $id;
        }
        Database::execute("INSERT INTO `$table` (name, slug, created_at) VALUES (:n, :s, NOW())", [':n' => $name, ':s' => $slug]);
        return Database::lastInsertId();
    }

    public static function renameTerm(string $table, int $id, string $name): void
    {
        if (in_array($table, ['media_folders', 'media_categories'], true) && ($name = trim(mb_substr(strip_tags($name), 0, 120))) !== '') {
            Database::execute("UPDATE `$table` SET name = :n WHERE id = :id", [':n' => $name, ':id' => $id]);
        }
    }

    /** Files keep existing; they just leave the folder / category. */
    public static function deleteTerm(string $table, int $id): void
    {
        if (in_array($table, ['media_folders', 'media_categories'], true)) {
            Database::execute("DELETE FROM `$table` WHERE id = :id", [':id' => $id]);
        }
    }
}
