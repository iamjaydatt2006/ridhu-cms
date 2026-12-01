<?php

declare(strict_types=1);

namespace App;

/**
 * The media library: files under /assets/uploads, records in `media` (+ media_metadata, media_derivatives,
 * folders, categories, usage, jobs, log; see Upgrade::mediaV2 and docs/MEDIA.md).
 *
 * Upload → validate the bytes (finfo + decoder must agree, size and megapixel limits, SVG cleaned) →
 * store the original as uploaded → record it → optimise (now, or as a background job):
 * write an optimised copy (WebP by default, scaled to the largest delivered width, orientation applied,
 * metadata stripped), verify it, write the responsive sizes, and only then move the original to the
 * Trash, where it is kept for the retention period (24 h by default) before the cleanup job deletes it.
 * When optimisation is impossible or fails, the original stays in place and is delivered as it is.
 */
final class Media
{
    /** Legacy responsive copies (name-480.webp, name-800.webp) next to pre-v2 uploads. */
    public const VARIANT_WIDTHS = [480, 800];

    public const ROOT = 'assets/uploads/media';
    public const TRASH = 'storage/media-trash';
    public const PRIVATE = 'storage/media-private';

    public const KIND_LABELS = ['thumb' => 'Thumbnail', 'small' => 'Small', 'medium' => 'Medium', 'large' => 'Large', 'optimized' => 'Original (optimised)',
                                'avif' => 'AVIF copy', 'fallback' => 'JPEG / PNG fallback'];
    /** Full-size copies in other formats (makeFormats); kept when the responsive sizes are rewritten. */
    public const FORMAT_KINDS = ['avif', 'fallback'];

    private const OTHER = ['video/mp4' => ['mp4', 'video', 'media_allow_video'], 'video/webm' => ['webm', 'video', 'media_allow_video'],
                           'video/ogg' => ['ogv', 'video', 'media_allow_video'], 'application/ogg' => ['ogv', 'video', 'media_allow_video'],
                           'application/pdf' => ['pdf', 'doc', 'media_allow_docs']];

    // ================================================================== reading

    /** Active public images, newest first (the editor's picker). */
    public static function all(int $limit = 200): array
    {
        return Database::select(
            "SELECT id, url, type, alt_text, title, width, height, size_kb, created_at, decorative, has_alpha FROM media
              WHERE status = 'active' AND visibility = 'public' AND type = 'image' ORDER BY id DESC LIMIT " . max(1, min(1000, $limit))
        );
    }

    public static function find(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM media WHERE id = :id', [':id' => $id]);
    }

    /** Asset with its rights metadata, uploader name, folder and categories. */
    public static function detail(int $id): ?array
    {
        $m = Database::selectOne(
            'SELECT m.*, u.name AS uploader, f.name AS folder_name, md.creator, md.copyright_holder, md.copyright_notice, md.license_type,
                    md.license_url, md.usage_rights, md.attribution_required, md.attribution_text, md.rights_status, md.exif
               FROM media m LEFT JOIN users u ON u.id = m.uploaded_by LEFT JOIN media_folders f ON f.id = m.folder_id
               LEFT JOIN media_metadata md ON md.media_id = m.id WHERE m.id = :id',
            [':id' => $id]
        );
        if ($m === null) {
            return null;
        }
        $m['categories'] = array_map('intval', array_column(Database::select('SELECT category_id FROM media_category_map WHERE media_id = :id', [':id' => $id]), 'category_id'));
        $m['derivatives'] = self::derivatives($id);
        return $m;
    }

    /** @return array<string,array> kind => row */
    public static function derivatives(int $id): array
    {
        $out = [];
        foreach (Database::select('SELECT * FROM media_derivatives WHERE media_id = :id ORDER BY width', [':id' => $id]) as $d) {
            $out[(string) $d['kind']] = $d;
        }
        return $out;
    }

    /**
     * Filtered, sorted page of the library.
     * @param array{q?:string,format?:string,type?:string,orient?:string,size?:string,from?:string,to?:string,by?:int,usage?:string,opt?:string,folder?:int,cat?:int,status?:string,visibility?:string} $f
     * @return array{0:list<array>,1:int}
     */
    /** Number of files matching the library filters (one COUNT query). */
    public static function count(array $f): int
    {
        [$where, $p] = self::filterSql($f);
        return (int) Database::scalar("SELECT COUNT(*) FROM media m WHERE $where", $p);
    }

    /**
     * One page of the library. $withTotal = false skips the COUNT when the caller already has it (media.php counts
     * first to compute the page).
     * @return array{0:list<array<string,mixed>>,1:int}
     */
    public static function search(array $f, int $limit, int $offset, string $sort = 'new', bool $withTotal = true): array
    {
        [$where, $p] = self::filterSql($f);
        $order = match ($sort) {
            'old' => 'm.id ASC', 'name' => 'm.filename ASC, m.id DESC', 'name_desc' => 'm.filename DESC, m.id DESC',
            'size' => 'm.bytes DESC, m.id DESC', 'size_asc' => 'm.bytes ASC, m.id DESC', 'width' => 'm.width DESC, m.id DESC',
            'format' => 'm.format ASC, m.id DESC', 'alt' => 'm.alt_text ASC, m.id DESC', 'by' => 'u.name ASC, m.id DESC', default => 'm.id DESC',
        };
        $total = $withTotal ? (int) Database::scalar("SELECT COUNT(*) FROM media m WHERE $where", $p) : -1;
        $rows = Database::select(
            "SELECT m.*, u.name AS uploader FROM media m LEFT JOIN users u ON u.id = m.uploaded_by WHERE $where ORDER BY $order LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $p
        );
        return [$rows, $total];
    }

    /** WHERE clause and parameters for the library filters. @return array{0:string,1:array<string,mixed>} */
    private static function filterSql(array $f): array
    {
        $w = ['m.status = :st'];
        $p = [':st' => ($f['status'] ?? '') === 'trashed' ? 'trashed' : 'active'];
        if (($q = trim((string) ($f['q'] ?? ''))) !== '') {
            $w[] = '(m.filename LIKE :q1 OR m.title LIKE :q2 OR m.alt_text LIKE :q3 OR m.original_name LIKE :q4 OR m.caption LIKE :q5)';
            foreach ([1, 2, 3, 4, 5] as $i) { $p[":q$i"] = '%' . addcslashes($q, '%_\\') . '%'; }
        }
        if (($v = (string) ($f['format'] ?? '')) !== '' && preg_match('/^[a-z0-9]{2,5}$/', $v)) { $w[] = 'm.format = :fmt'; $p[':fmt'] = $v; }
        if (in_array($v = (string) ($f['type'] ?? ''), ['image', 'video', 'audio', 'doc'], true)) { $w[] = 'm.type = :type'; $p[':type'] = $v; }
        if (in_array($v = (string) ($f['visibility'] ?? ''), ['public', 'private'], true)) { $w[] = 'm.visibility = :vis'; $p[':vis'] = $v; }
        $w[] = match ((string) ($f['orient'] ?? '')) {
            'landscape' => 'm.width > m.height', 'portrait' => 'm.width < m.height', 'square' => 'm.width = m.height AND m.width > 0', default => '1=1',
        };
        $w[] = match ((string) ($f['size'] ?? '')) {
            'small' => 'm.width < 800', 'medium' => 'm.width BETWEEN 800 AND 1599', 'large' => 'm.width >= 1600', default => '1=1',
        };
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($f[$k] ?? ''))) { $w[] = "DATE(m.created_at) $op :$k"; $p[":$k"] = $f[$k]; }
        }
        if (($v = (int) ($f['by'] ?? 0)) > 0) { $w[] = 'm.uploaded_by = :by'; $p[':by'] = $v; }
        if (($v = (int) ($f['folder'] ?? 0)) > 0) { $w[] = 'm.folder_id = :fo'; $p[':fo'] = $v; }
        if (($f['folder'] ?? '') === 'none') { $w[] = 'm.folder_id IS NULL'; }
        if (($v = (int) ($f['cat'] ?? 0)) > 0) { $w[] = 'EXISTS (SELECT 1 FROM media_category_map c WHERE c.media_id = m.id AND c.category_id = :cat)'; $p[':cat'] = $v; }
        if (in_array($v = (string) ($f['opt'] ?? ''), ['none', 'pending', 'processing', 'done', 'failed', 'skipped'], true)) { $w[] = 'm.optimize_status = :opt'; $p[':opt'] = $v; }
        $w[] = match ((string) ($f['usage'] ?? '')) {
            'used'   => 'EXISTS (SELECT 1 FROM media_usage u WHERE u.media_id = m.id)',
            'unused' => 'NOT EXISTS (SELECT 1 FROM media_usage u WHERE u.media_id = m.id)',
            'noalt'  => "(m.type = 'image' AND m.decorative = 0 AND (m.alt_text IS NULL OR m.alt_text = ''))",
            default  => '1=1',
        };
        return [implode(' AND ', $w), $p];
    }

    /** Library totals for the dashboard and the library header (real file sizes). */
    public static function stats(): array
    {
        $r = Database::selectOne("SELECT COUNT(*) n, COALESCE(SUM(COALESCE(bytes, size_kb * 1024)), 0) b,
                                         SUM(type = 'image') img, SUM(optimize_status = 'done') opt, SUM(optimize_status IN ('pending','processing')) pend,
                                         SUM(optimize_status = 'failed') failed, SUM(type = 'image' AND decorative = 0 AND (alt_text IS NULL OR alt_text = '')) noalt
                                    FROM media WHERE status = 'active'") ?? [];
        $d = (int) Database::scalar("SELECT COALESCE(SUM(d.bytes), 0) FROM media_derivatives d JOIN media m ON m.id = d.media_id WHERE m.status = 'active' AND d.kind <> 'optimized'");
        $t = Database::selectOne("SELECT COUNT(*) n, COALESCE(SUM(bytes), 0) b FROM media_trash WHERE status = 'trashed'") ?? [];
        $saved = (int) Database::scalar("SELECT COALESCE(SUM(original_bytes - bytes), 0) FROM media WHERE status = 'active' AND optimize_status = 'done' AND original_bytes > bytes");
        return ['files' => (int) ($r['n'] ?? 0), 'bytes' => (int) ($r['b'] ?? 0), 'derivative_bytes' => $d, 'images' => (int) ($r['img'] ?? 0),
                'optimized' => (int) ($r['opt'] ?? 0), 'pending' => (int) ($r['pend'] ?? 0), 'failed' => (int) ($r['failed'] ?? 0), 'no_alt' => (int) ($r['noalt'] ?? 0),
                'trash_files' => (int) ($t['n'] ?? 0), 'trash_bytes' => (int) ($t['b'] ?? 0), 'saved_bytes' => $saved];
    }

    /**
     * Library text and rights for an image address used on the site (article lead images, galleries),
     * so the same alt text, caption, credit and licence appear everywhere. Null for non-library images.
     * @return array{alt:string,caption:string,credit:string,creator:string,copyright:string,license_url:string,decorative:bool,width:int,height:int}|null
     */
    public static function forUrl(string $url): ?array
    {
        $path = ltrim((string) parse_url($url, PHP_URL_PATH), '/');
        if (!str_starts_with($path, 'assets/uploads/')) {
            return null;
        }
        if (!array_key_exists($path, self::$urlMemo)) {
            self::prime([$path]);
        }
        return self::$urlMemo[$path];
    }

    /** @var array<string,?array> library text by site path (forUrl, prime) */
    private static array $urlMemo = [];

    /**
     * Load the library text of many image addresses with one query (a list that calls forUrl() for each row, like the
     * SEO audit, would otherwise run one query per row).
     * @param list<string> $urls
     */
    public static function prime(array $urls): void
    {
        $paths = [];
        foreach ($urls as $u) {
            $p = ltrim((string) parse_url((string) $u, PHP_URL_PATH), '/');
            if (str_starts_with($p, 'assets/uploads/') && !array_key_exists($p, self::$urlMemo)) { $paths[$p] = true; }
        }
        foreach (array_chunk(array_keys($paths), 500) as $chunk) {
            foreach ($chunk as $p) { self::$urlMemo[$p] = null; }          // not in the library unless found below
            $in = []; $params = [];
            foreach ($chunk as $i => $p) { $in[] = ':u' . $i; $params[':u' . $i] = $p; }
            try {
                $rows = Database::select("SELECT m.url, m.alt_text, m.caption, m.credit, m.decorative, m.width, m.height, md.creator, md.copyright_notice, md.copyright_holder, md.license_url
                                            FROM media m LEFT JOIN media_metadata md ON md.media_id = m.id WHERE m.url IN (" . implode(',', $in) . ") AND m.status = 'active' ORDER BY m.id", $params);
            } catch (\Throwable) {
                $rows = [];
            }
            foreach ($rows as $r) {
                if (self::$urlMemo[(string) $r['url']] !== null) { continue; }    // the first (oldest) entry, as LIMIT 1 did
                self::$urlMemo[(string) $r['url']] = [
                    'alt' => trim((string) $r['alt_text']), 'caption' => trim((string) $r['caption']), 'credit' => trim((string) $r['credit']),
                    'creator' => trim((string) $r['creator']), 'copyright' => trim((string) ($r['copyright_notice'] ?: ($r['copyright_holder'] ? '© ' . $r['copyright_holder'] : ''))),
                    'license_url' => trim((string) $r['license_url']), 'decorative' => (int) $r['decorative'] === 1, 'width' => (int) $r['width'], 'height' => (int) $r['height'],
                ];
            }
        }
    }

    /** URL to show an asset (or one of its sizes) in the admin. Private files go through media-file.php. */
    public static function adminSrc(array $m, string $kind = ''): string
    {
        if (($m['visibility'] ?? 'public') === 'private' || ($m['status'] ?? 'active') === 'trashed') {
            return 'media-file.php?id=' . (int) $m['id'] . ($kind !== '' ? '&size=' . rawurlencode($kind) : '');
        }
        if ($kind !== '') {
            $d = Database::scalar('SELECT url FROM media_derivatives WHERE media_id = :id AND kind = :k', [':id' => (int) $m['id'], ':k' => $kind]);
            if (is_string($d) && $d !== '') {
                return base_url($d);
            }
        }
        return base_url((string) $m['url']);
    }

    public static function abs(string $rel): string
    {
        return APP_ROOT . '/' . ltrim($rel, '/');
    }

    public static function humanBytes(int $b): string
    {
        return $b >= 1073741824 ? round($b / 1073741824, 2) . ' GB' : ($b >= 1048576 ? round($b / 1048576, 1) . ' MB' : ($b >= 1024 ? round($b / 1024) . ' KB' : $b . ' B'));
    }

    // ================================================================== upload

    /**
     * Store one uploaded file ($_FILES entry). The single upload path for the library, the editors and
     * the article editor. With 'sync' => true (the default, used by the editors) the image is optimised before
     * this returns, so the URL handed back is the final one. The library upload passes false and the
     * optimisation runs as a background job.
     *
     * @param array{ratio?:?float,max_w?:int,by?:?int,hint?:string,alt?:string,caption?:string,credit?:string,title?:string,article_id?:?int,sync?:bool,folder?:?int,allow_duplicate?:bool} $opt
     * @return array{id:int,url:string,width:int,height:int,duplicate:bool,status:string,message:string}
     * @throws \RuntimeException with a message for the user
     */
    public static function storeUpload(array $file, array $opt = []): array
    {
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_OK) {
            throw new \RuntimeException(match ($err) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is larger than the server allows (' . self::humanBytes(MediaSettings::serverLimitBytes()) . ').',
                UPLOAD_ERR_PARTIAL => 'The upload was interrupted. Please try again.',
                UPLOAD_ERR_NO_FILE => 'No file was received.',
                default => 'The server could not receive the file (error ' . $err . ').',
            });
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new \RuntimeException('Invalid upload.');
        }
        return self::storeFile($tmp, (string) ($file['name'] ?? ''), $opt + ['uploaded' => true]);
    }

    /**
     * Validate and register a file that is already on the server (an upload, an imported file, an edited copy).
     * @param array<string,mixed> $opt see storeUpload; 'uploaded' => move_uploaded_file, 'keep_source' => copy instead of move
     */
    public static function storeFile(string $src, string $origName, array $opt = []): array
    {
        $max = MediaSettings::maxBytes();
        $size = (int) @filesize($src);
        if ($size <= 0) {
            throw new \RuntimeException('The file is empty.');
        }
        if ($size > $max) {
            throw new \RuntimeException('The file is ' . self::humanBytes($size) . '; the limit is ' . self::humanBytes($max) . '.');
        }
        $probe = ImageEngine::probe($src);
        $mime = function_exists('finfo_open') ? (string) finfo_file(finfo_open(FILEINFO_MIME_TYPE), $src) : '';
        $type = 'image';
        $svg = null;
        if ($probe !== null && $probe['format'] === 'svg') {
            if (!MediaSettings::on('media_allow_svg')) {
                throw new \RuntimeException('SVG uploads are switched off (Media Settings).');
            }
            $svg = SvgSanitizer::clean((string) file_get_contents($src));
            $probe['width'] = $probe['width'] ?: 0;
        } elseif ($probe !== null) {
            if ($probe['format'] === 'avif' && !MediaSettings::on('media_allow_avif')) {
                throw new \RuntimeException('AVIF uploads are switched off (Media Settings).');
            }
            if ($probe['width'] * $probe['height'] > MediaSettings::int('media_max_megapixels') * 1_000_000) {
                throw new \RuntimeException('The image is ' . round($probe['width'] * $probe['height'] / 1e6, 1) . ' megapixels; the limit is ' . MediaSettings::int('media_max_megapixels') . '.');
            }
            if ($probe['width'] <= 0 || $probe['height'] <= 0) {
                throw new \RuntimeException('The image has no readable dimensions; the file may be damaged.');
            }
            // a file cut off during the transfer keeps a valid header: check that it is complete before storing it
            $broken = ImageEngine::integrity($src, (string) $probe['format'], (int) $probe['width'], (int) $probe['height']);
            if ($broken !== null) {
                throw new \RuntimeException('This image is damaged or incomplete: ' . $broken . '. Export it again from the camera or editor and upload the new file.');
            }
        } elseif (isset(self::OTHER[$mime]) && MediaSettings::on(self::OTHER[$mime][2])) {
            if ($mime === 'application/pdf' && (string) file_get_contents($src, false, null, 0, 5) !== '%PDF-') {
                throw new \RuntimeException('This is not a valid PDF file.');
            }
            $type = self::OTHER[$mime][1];
            $probe = ['format' => self::OTHER[$mime][0], 'mime' => $mime, 'width' => 0, 'height' => 0, 'orientation' => 1, 'animated' => false,
                      'has_alpha' => null, 'color_profile' => null, 'exif' => []];
        } else {
            $allowed = 'JPG, PNG, GIF, WebP' . (MediaSettings::on('media_allow_avif') ? ', AVIF' : '') . (MediaSettings::on('media_allow_svg') ? ', SVG' : '')
                . (MediaSettings::on('media_allow_video') ? ', MP4, WebM, Ogg' : '') . (MediaSettings::on('media_allow_docs') ? ', PDF' : '');
            throw new \RuntimeException('This file type is not accepted (detected: ' . ($mime ?: 'unknown') . '). Allowed: ' . $allowed . '.');
        }

        $sha1 = sha1_file($src) ?: null;
        if ($sha1 !== null && empty($opt['allow_duplicate'])) {
            $dup = Database::selectOne("SELECT id, url, width, height, status FROM media WHERE sha1 = :h ORDER BY status = 'active' DESC, id LIMIT 1", [':h' => $sha1]);
            if ($dup !== null && $dup['status'] === 'active') {
                return ['id' => (int) $dup['id'], 'url' => '/' . ltrim((string) $dup['url'], '/'), 'width' => (int) $dup['width'], 'height' => (int) $dup['height'],
                        'duplicate' => true, 'status' => 'duplicate', 'message' => 'This file is already in the library (#' . (int) $dup['id'] . '). The existing copy is used.'];
            }
        }

        $rel = self::ROOT . '/' . date('Y/m');
        $dir = self::abs($rel);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            throw new \RuntimeException('Could not create the uploads folder (is /assets/uploads writable?).');
        }
        $stem = self::fileBase((string) (($opt['hint'] ?? '') ?: pathinfo($origName, PATHINFO_FILENAME)));
        $name = self::uniqueName($dir, $stem, $probe['format']);
        $dest = $dir . '/' . $name;
        $ok = $svg !== null ? file_put_contents($dest, $svg) !== false
            : (!empty($opt['uploaded']) ? move_uploaded_file($src, $dest) : (!empty($opt['keep_source']) ? copy($src, $dest) : rename($src, $dest)));
        if (!$ok) {
            throw new \RuntimeException('Could not save the file (is /assets/uploads writable?).');
        }
        @chmod($dest, 0644);
        $bytes = (int) filesize($dest);
        [$w, $h] = [(int) $probe['width'], (int) $probe['height']];
        if (in_array((int) $probe['orientation'], [5, 6, 7, 8], true)) {
            [$w, $h] = [$h, $w];                                   // dimensions as displayed
        }
        $raster = $type === 'image' && $svg === null;
        $canOpt = $raster && !$probe['animated'] && MediaSettings::on('media_auto_optimize');
        $exif = $probe['exif'];
        $id = self::create([
            'url' => $rel . '/' . $name, 'type' => $type, 'alt_text' => trim((string) ($opt['alt'] ?? '')),
            'caption' => trim((string) ($opt['caption'] ?? '')) ?: null,
            'credit' => trim((string) ($opt['credit'] ?? '')) ?: (MediaSettings::get('media_default_credit') ?: null),
            'title' => trim((string) ($opt['title'] ?? '')) ?: self::titleFrom($origName !== '' ? pathinfo($origName, PATHINFO_FILENAME) : $stem),
            'width' => $w, 'height' => $h, 'size_kb' => (int) round($bytes / 1024), 'bytes' => $bytes, 'uploaded_by' => $opt['by'] ?? null,
            'sha1' => $sha1, 'original_name' => mb_substr($origName, 0, 255), 'mime' => $probe['mime'], 'format' => $probe['format'],
            'filename' => $name, 'article_id' => $opt['article_id'] ?? null, 'folder_id' => $opt['folder'] ?? null,
            'original_format' => $probe['format'], 'original_width' => $w, 'original_height' => $h, 'original_bytes' => $bytes,
            'orientation' => (int) $probe['orientation'], 'color_profile' => $probe['color_profile'], 'has_alpha' => $probe['has_alpha'],
            'animated' => $probe['animated'] ? 1 : 0, 'optimize_status' => $canOpt ? 'pending' : ($raster ? 'skipped' : 'none'),
            'optimize_error' => $raster && $probe['animated'] ? 'Animated image: kept as uploaded so the animation is not lost.' : ($svg !== null ? 'SVG: vector file, cleaned and stored as is.' : null),
        ]);
        Database::execute('INSERT INTO media_metadata (media_id, creator, copyright_notice, license_type, exif, rights_status, updated_at) VALUES (:id, :c, :n, :l, :x, :s, NOW())', [
            ':id' => $id, ':c' => isset($exif['Artist']) ? mb_substr($exif['Artist'], 0, 160) : null,
            ':n' => isset($exif['Copyright']) ? mb_substr($exif['Copyright'], 0, 255) : null,
            ':l' => MediaSettings::get('media_default_license') ?: null, ':x' => $exif !== [] ? json_encode($exif, JSON_UNESCAPED_UNICODE) : null,
            // values read from the file's own EXIF are recorded but stay "unknown" until an editor confirms them
            ':s' => 'unknown',
        ]);
        self::log($id, 'upload', 'Uploaded ' . $name . ' (' . strtoupper($probe['format']) . ', ' . ($w ? "{$w}×{$h}, " : '') . self::humanBytes($bytes) . ')', ['original_name' => $origName], 'info', $opt['by'] ?? null);
        SitemapStore::dirty(['image']);

        $status = $canOpt ? 'pending' : 'stored';
        $message = 'Uploaded.';
        if ($canOpt && !empty($opt['preoptimized'])) {     // the image editor's output is already encoded
            Database::execute("UPDATE media SET optimize_status = 'done', optimized_at = NOW(), optimize_error = NULL WHERE id = :id", [':id' => $id]);
            self::registerOptimized($id, $rel . '/' . $name, $w, $h, $bytes, (string) $probe['format']);
            self::makeDerivatives($id, $dest);
            $canOpt = false;
            $status = 'optimized';
        }
        if ($canOpt) {
            $jobOpt = array_filter(['ratio' => $opt['ratio'] ?? null, 'max_w' => $opt['max_w'] ?? null], static fn ($v): bool => $v !== null);
            if (($opt['sync'] ?? true) === true) {
                $r = self::process($id, $jobOpt);
                $status = !empty($r['skipped']) ? 'stored' : ($r['ok'] ? 'optimized' : 'failed');
                $message = $r['message'];
                if ($r['ok']) {
                    MediaJobs::enqueue('usage', $id);
                }
            } else {
                MediaJobs::enqueue('optimize', $id, $jobOpt, (string) ($opt['batch'] ?? ''), $opt['by'] ?? null);
                $message = 'Uploaded. Optimisation is queued.';
            }
        }
        $m = (array) self::find($id);
        return ['id' => $id, 'url' => '/' . ltrim((string) $m['url'], '/'), 'width' => (int) $m['width'], 'height' => (int) $m['height'],
                'duplicate' => false, 'status' => $status, 'message' => $message];
    }

    public static function create(array $d): int
    {
        $cols = ['url', 'type', 'alt_text', 'caption', 'width', 'height', 'size_kb', 'uploaded_by', 'sha1', 'original_name', 'title', 'description',
                 'credit', 'source', 'mime', 'article_id', 'filename', 'format', 'bytes', 'folder_id', 'original_format', 'original_width', 'original_height',
                 'original_bytes', 'orientation', 'color_profile', 'has_alpha', 'animated', 'optimize_status', 'optimize_error', 'parent_id', 'visibility', 'decorative'];
        $use = array_values(array_filter($cols, static fn (string $c): bool => array_key_exists($c, $d)));
        $params = [];
        foreach ($use as $c) {
            $v = $d[$c];
            $params[':' . $c] = is_bool($v) ? (int) $v : $v;
        }
        $params[':url'] = ltrim((string) $d['url'], '/');
        $params[':alt_text'] = (string) ($d['alt_text'] ?? '');
        if (!in_array('alt_text', $use, true)) { $use[] = 'alt_text'; }
        Database::execute(
            'INSERT INTO media (' . implode(', ', array_map(static fn ($c) => "`$c`", $use)) . ', created_at, updated_at) VALUES ('
            . implode(', ', array_map(static fn ($c) => ':' . $c, $use)) . ', NOW(), NOW())',
            $params
        );
        return Database::lastInsertId();
    }

    /** Descriptive, URL-safe file stem: lowercase ASCII words joined by hyphens, max 60 chars. */
    public static function fileBase(string $text): string
    {
        $b = slugify($text);
        $b = (string) preg_replace('/^(img|image|dsc|pxl|photo|screenshot|whatsapp-image|up)[-_]?\d+[-_]?/i', '', $b);   // camera junk such as IMG_1234, DSC-0042
        $b = trim(mb_substr($b, 0, 60), '-');
        return $b !== '' && !preg_match('/^\d+$/', $b) ? $b : 'image';
    }

    /** "Mumbai rain 2025" from "mumbai_rain-2025 (1)". Camera names give an empty title. */
    public static function titleFrom(string $name): string
    {
        $t = trim((string) preg_replace('/\s+/', ' ', str_replace(['-', '_', '.'], ' ', (string) preg_replace('/\(\d+\)$/', '', $name))));
        if ($t === '' || preg_match('/^(img|dsc|pxl|image|photo|screenshot|whatsapp image)?[\s\d]*$/i', $t)) {
            return '';
        }
        return mb_substr(mb_strtoupper(mb_substr($t, 0, 1)) . mb_substr($t, 1), 0, 200);
    }

    /** "<stem>.<ext>" that collides with no file in $dir, including the .webp copy and sizes it may get. */
    private static function uniqueName(string $dir, string $stem, string $ext): string
    {
        $n = 1;
        $try = $stem;
        while (glob($dir . '/' . $try . '.*') !== [] || glob($dir . '/' . $try . '-[0-9]*.webp') !== []) {
            $try = $stem . '-' . (++$n);
        }
        return "$try.$ext";
    }

    // ================================================================== processing

    /**
     * Optimise one asset: delivered copy + responsive sizes, then move the original to the Trash.
     * @param array{ratio?:float,max_w?:int} $opt
     * @return array{ok:bool,message:string}
     */
    public static function process(int $id, array $opt = []): array
    {
        $m = self::find($id);
        if ($m === null || $m['status'] !== 'active') {
            return ['ok' => false, 'message' => 'The file is not in the library (or is in the Trash).'];
        }
        $set = static function (array $cols) use ($id): void {
            $sql = [];
            $p = [':id' => $id];
            foreach ($cols as $k => $v) { $sql[] = "`$k` = :$k"; $p[":$k"] = $v; }
            Database::execute('UPDATE media SET ' . implode(', ', $sql) . ', updated_at = NOW() WHERE id = :id', $p);
        };
        if ($m['type'] !== 'image' || in_array($m['format'], ['svg'], true) || (int) $m['animated'] === 1) {
            $set(['optimize_status' => 'skipped']);
            return ['ok' => true, 'message' => 'Nothing to optimise for this file type.'];
        }
        $srcRel = (string) $m['url'];
        $src = self::abs($srcRel);
        if (!is_file($src)) {
            $set(['optimize_status' => 'failed', 'optimize_error' => 'The file is missing on disk.']);
            self::log($id, 'optimize', 'Optimisation failed: the file is missing on disk.', [], 'error');
            return ['ok' => false, 'message' => 'The file is missing on disk.'];
        }
        // Claim the file: two optimisations of one image must never run at once (the featured-image upload optimises
        // directly while its queued job may be picked up by a background run). One conditional UPDATE decides; a claim
        // left by a process that died is taken over after 15 minutes.
        $claimed = Database::execute("UPDATE media SET optimize_status = 'processing', updated_at = NOW()
                                       WHERE id = :id AND (optimize_status <> 'processing' OR updated_at < NOW() - INTERVAL 15 MINUTE)", [':id' => $id]);
        if ($claimed !== 1) {
            return ['ok' => true, 'skipped' => true, 'message' => 'This image is already being optimised.'];
        }
        $probe = ImageEngine::probe($src);
        if ($probe === null) {
            $set(['optimize_status' => 'failed', 'optimize_error' => 'The file could not be read as an image.']);
            return ['ok' => false, 'message' => 'The file could not be read as an image.'];
        }
        // the best output this server can really produce: WebP when wanted and possible, else the original format
        $fmt = (string) $probe['format'];
        $toWebp = ImageEngine::engineFor($fmt, 'webp') !== '';
        $target = (MediaSettings::on('media_auto_webp') && $toWebp) ? 'webp' : (ImageEngine::engineFor($fmt, $fmt) !== '' ? $fmt : ($toWebp ? 'webp' : ''));
        if ($target === '') {
            $why = 'No image library on this server can process ' . strtoupper($fmt) . ' files (' . ImageEngine::describe() . '). The original is stored and delivered as uploaded.';
            $set(['optimize_status' => 'skipped', 'optimize_error' => $why]);
            self::log($id, 'optimize', $why, [], 'warning');
            return ['ok' => true, 'skipped' => true, 'message' => $why];
        }
        $ops = ['max_width' => min((int) ($opt['max_w'] ?? PHP_INT_MAX), MediaSettings::int('media_max_width'))];
        [$dw, $dh] = ImageEngine::plan($probe['width'], $probe['height'], $probe['orientation'], []);
        if (!empty($opt['ratio']) && (float) $opt['ratio'] > 0) {             // centre crop (featured images)
            $r = (float) $opt['ratio'];
            [$cw, $ch] = $dw / $dh > $r ? [(int) round($dh * $r), $dh] : [$dw, (int) round($dw / $r)];
            $ops['crop'] = [(int) max(0, round(($dw - $cw) / 2)), (int) max(0, round(($dh - $ch) / 2)), $cw, $ch];
        }
        $stem = (string) preg_replace('/\.[a-z0-9]+$/i', '', basename($srcRel));
        $dirRel = dirname($srcRel);
        $outRel = $dirRel . '/' . $stem . '.' . $target;
        $samePath = $outRel === $srcRel;
        $outAbs = self::abs($samePath ? $dirRel . '/' . $stem . '.opt.' . $target : $outRel);
        if (!$samePath && is_file($outAbs)) {
            $outRel = $dirRel . '/' . $stem . '-o.' . $target;          // never overwrite an unrelated file
            $outAbs = self::abs($outRel);
        }
        $q = MediaSettings::int('media_webp_quality');
        $res = ImageEngine::render($src, $outAbs, $target, $ops + ['watermark' => true], $q);
        if (!$res['ok']) {
            $set(['optimize_status' => 'failed', 'optimize_error' => mb_substr($res['error'], 0, 500), 'engine' => $res['engine'] ?: null]);
            self::log($id, 'optimize', 'Optimisation failed, the original is kept and delivered: ' . $res['error'], ['engine' => $res['engine']], 'error');
            return ['ok' => false, 'message' => 'Optimisation failed, the original is kept: ' . $res['error']];
        }
        $origBytes = (int) filesize($src);
        $changed = isset($ops['crop']) || $res['width'] !== $dw || $probe['orientation'] !== 1 || !empty($res['watermarked']);   // a watermarked copy is never replaced by the original
        if (!$changed && $res['bytes'] >= $origBytes) {
            @unlink($outAbs);                                       // the original is already the smaller file
            $set(['optimize_status' => 'done', 'optimize_error' => 'The original (' . self::humanBytes($origBytes) . ') is smaller than the ' . strtoupper($target) . ' copy (' . self::humanBytes($res['bytes']) . '), so it is delivered as it is.',
                  'optimized_at' => date('Y-m-d H:i:s'), 'engine' => $res['engine']]);
            self::makeDerivatives($id, $src);
            try { self::makeFormats($id); } catch (\Throwable $e) { self::log($id, 'formats', 'Format copies failed: ' . $e->getMessage(), [], 'warning'); }
            self::log($id, 'optimize', 'Kept the original: it is smaller than the optimised copy.', ['engine' => $res['engine']]);
            return ['ok' => true, 'message' => 'The original is already well compressed; it is delivered as it is. Responsive sizes were created.'];
        }

        // the optimised file is verified: make the sizes from the original, then switch the record over
        self::makeDerivatives($id, $src, $outAbs);
        $keepPublic = false;
        $trashNote = '';
        if ($samePath) {
            $tr = MediaTrash::trashOriginal($m, $src, $outRel);       // moves the original out of the way first
            if ($tr === null) {
                @unlink($outAbs);
                $set(['optimize_status' => 'failed', 'optimize_error' => 'Could not move the original to the Trash; nothing was changed.']);
                return ['ok' => false, 'message' => 'Could not move the original to the Trash; nothing was changed.'];
            }
            rename($outAbs, self::abs($outRel));
        } elseif (MediaSettings::on('media_keep_originals')) {
            $uses = MediaUsage::scanPaths([ltrim($srcRel, '/')]);
            if ($uses !== []) {
                $keepPublic = true;                                 // something links to the original address: leave it there
                $trashNote = ' The original stays at its address because it is linked from ' . MediaUsage::summary($uses) . '.';
            } elseif (MediaTrash::trashOriginal($m, $src, $outRel) === null) {
                $keepPublic = true;
                $trashNote = ' The original could not be moved to the Trash and stays in place.';
            }
        } else {
            $keepPublic = true;
        }
        $bytes = (int) filesize(self::abs($outRel));
        $set([
            'url' => $outRel, 'filename' => basename($outRel), 'format' => $target, 'mime' => ImageEngine::MIME[$target], 'width' => $res['width'], 'height' => $res['height'],
            'bytes' => $bytes, 'size_kb' => (int) round($bytes / 1024), 'optimize_status' => 'done', 'optimize_error' => null,
            'optimized_at' => date('Y-m-d H:i:s'), 'engine' => $res['engine'], 'original_url' => $keepPublic ? $srcRel : null,
        ]);
        self::registerOptimized($id, $outRel, $res['width'], $res['height'], $bytes, $target);
        try { self::makeFormats($id); } catch (\Throwable $e) { self::log($id, 'formats', 'Format copies failed: ' . $e->getMessage(), [], 'warning'); }
        $pct = $origBytes > 0 ? (int) round((1 - $bytes / $origBytes) * 100) : 0;
        self::log($id, 'optimize', 'Optimised with ' . $res['engine'] . ': ' . self::humanBytes($origBytes) . ' → ' . self::humanBytes($bytes) . " ($pct% smaller), {$res['width']}×{$res['height']} " . strtoupper($target) . '.' . $trashNote,
            ['engine' => $res['engine'], 'quality' => $q]);
        SitemapStore::dirty(['image']);
        return ['ok' => true, 'message' => 'Optimised: ' . self::humanBytes($origBytes) . ' → ' . self::humanBytes($bytes) . ($pct > 0 ? " ($pct% smaller)" : '') . '.' . $trashNote];
    }

    private static function registerOptimized(int $id, string $url, int $w, int $h, int $bytes, string $fmt): void
    {
        Database::execute('INSERT INTO media_derivatives (media_id, kind, url, width, height, bytes, format, created_at) VALUES (:m, \'optimized\', :u, :w, :h, :b, :f, NOW())
                           ON DUPLICATE KEY UPDATE url = VALUES(url), width = VALUES(width), height = VALUES(height), bytes = VALUES(bytes), format = VALUES(format), created_at = NOW()',
            [':m' => $id, ':u' => $url, ':w' => $w, ':h' => $h, ':b' => $bytes, ':f' => $fmt]);
    }

    /**
     * (Re)write the responsive sizes of an asset from the best available source. Sizes at or above the
     * delivered width are not made (no upscaling). Replaced files are deleted only when nothing links to them.
     * @return array{made:int,failed:int,errors:list<string>}
     */
    public static function makeDerivatives(int $id, ?string $source = null, ?string $delivered = null): array
    {
        $m = self::find($id);
        $out = ['made' => 0, 'failed' => 0, 'errors' => []];
        if ($m === null || $m['type'] !== 'image' || $m['format'] === 'svg' || (int) $m['animated'] === 1) {
            return $out;
        }
        if ($source === null) {
            $source = self::bestSource($m);
        }
        if ($source === null || !is_file($source)) {
            $out['errors'][] = 'No source file found.';
            $out['failed']++;
            return $out;
        }
        $p = ImageEngine::probe($source);
        if ($p === null) {
            $out['errors'][] = 'The source could not be read.';
            $out['failed']++;
            return $out;
        }
        $fullW = $delivered !== null ? (int) ((ImageEngine::probe($delivered)['width'] ?? 0)) : (int) $m['width'];
        // an engine must be able to read this source and write the size format (WebP first, else the source's own format)
        $fmt = ImageEngine::engineFor($p['format'], 'webp') !== '' ? 'webp' : (ImageEngine::engineFor($p['format'], $p['format']) !== '' ? $p['format'] : '');
        if ($fmt === '') {
            $out['errors'][] = 'No image library on this server can make responsive sizes of ' . strtoupper($p['format']) . ' files; the full-size image is used.';
            return $out;
        }
        $stem = (string) preg_replace('/\.[a-z0-9]+$/i', '', basename($delivered ?? (string) $m['url']));
        $stem = (string) preg_replace('/\.opt$/', '', $stem);
        $dirRel = dirname((string) $m['url']);
        $old = self::derivatives($id);
        $wanted = array_filter(MediaSettings::sizes(), static fn (int $w): bool => $w < $fullW - 40);
        $made = [];
        foreach ($wanted as $kind => $w) {
            $rel = $dirRel . '/' . $stem . '-' . $w . '.' . $fmt;
            $r = ImageEngine::render($source, self::abs($rel), $fmt, ['width' => $w, 'watermark' => true], MediaSettings::int('media_webp_quality'));
            if (!$r['ok']) {
                $out['failed']++;
                $out['errors'][] = self::KIND_LABELS[$kind] . ': ' . $r['error'];
                continue;
            }
            Database::execute('INSERT INTO media_derivatives (media_id, kind, url, width, height, bytes, format, created_at) VALUES (:m, :k, :u, :w, :h, :b, :f, NOW())
                               ON DUPLICATE KEY UPDATE url = VALUES(url), width = VALUES(width), height = VALUES(height), bytes = VALUES(bytes), format = VALUES(format), created_at = NOW()',
                [':m' => $id, ':k' => $kind, ':u' => $rel, ':w' => $r['width'], ':h' => $r['height'], ':b' => $r['bytes'], ':f' => $fmt]);
            $made[$kind] = $rel;
            $out['made']++;
        }
        foreach ($old as $kind => $d) {
            $newRel = $made[$kind] ?? null;
            if ($kind === 'optimized' || in_array($kind, self::FORMAT_KINDS, true) || $newRel === (string) $d['url'] || (isset($wanted[$kind]) && $newRel === null)) {
                continue;                                           // unchanged, rewritten in place, or the new one failed (keep the old)
            }
            if (MediaUsage::scanPaths([(string) $d['url']]) === []) {
                @unlink(self::abs((string) $d['url']));             // replaced or no longer wanted, and nothing links to it
            }
            if (!isset($wanted[$kind])) {
                Database::execute('DELETE FROM media_derivatives WHERE id = :id', [':id' => (int) $d['id']]);
            }
        }
        if ($out['failed'] > 0) {
            self::log($id, 'derivatives', 'Some sizes could not be made: ' . implode(' ', $out['errors']), [], 'warning');
        }
        return $out;
    }

    /**
     * Full-size copies of an optimised image in other formats, from the best source (the original when kept):
     * AVIF (only when this server can encode it and the copy is smaller than the delivered file) and a fallback for
     * software that cannot show WebP / AVIF: JPEG, or PNG when the image has transparency. Each file is read back and
     * checked (format, dimensions) before it is recorded; a failed copy never affects the delivered image.
     * @return array{made:list<array{kind:string,format:string,url:string,bytes:int,width:int,height:int}>,skipped:list<string>,errors:list<string>}
     */
    public static function makeFormats(int $id): array
    {
        $out = ['made' => [], 'skipped' => [], 'errors' => []];
        $m = self::find($id);
        if ($m === null || $m['type'] !== 'image' || in_array($m['format'], ['svg', 'gif'], true) || (int) $m['animated'] === 1 || !MediaSettings::on('media_extra_formats')) {
            return $out;
        }
        $source = self::bestSource($m);
        $p = $source !== null ? ImageEngine::probe($source) : null;
        if ($p === null) {
            $out['errors'][] = 'No readable source file.';
            return $out;
        }
        $w = (int) $m['width'];
        $delivered = (string) $m['format'];
        $deliveredBytes = (int) $m['bytes'];
        $stem = (string) preg_replace('/\.(opt\.)?[a-z0-9]+$/i', '', basename((string) $m['url']));
        $dirRel = dirname((string) $m['url']);
        $alpha = (bool) ($p['has_alpha'] ?? false);
        $plan = [];
        if ($delivered !== 'avif') {
            if (ImageEngine::engineFor($p['format'], 'avif') !== '') {
                $plan['avif'] = ['avif', MediaSettings::int('media_avif_quality')];
            } else {
                $out['skipped'][] = 'AVIF: no image library on this server can encode AVIF (' . ImageEngine::describe() . ').';
            }
        }
        if (in_array($delivered, ['webp', 'avif'], true)) {
            $fb = $alpha ? 'png' : 'jpg';
            if (ImageEngine::engineFor($p['format'], $fb) !== '') {
                $plan['fallback'] = [$fb, MediaSettings::int('media_webp_quality')];
            } else {
                $out['skipped'][] = strtoupper($fb) . ': this server cannot write it.';
            }
        }
        // the same crop as the delivered file: rendered from the delivered file when the original had a different shape
        $srcAbs = $source;
        if ($p['width'] > 0 && $w > 0 && abs($p['width'] / max(1, $p['height']) - $w / max(1, (int) $m['height'])) > 0.01) {
            $srcAbs = self::abs((string) $m['url']);
        }
        foreach ($plan as $kind => [$fmt, $q]) {
            $rel = $dirRel . '/' . $stem . ($kind === 'fallback' ? '-fallback' : '') . '.' . $fmt;
            if ($rel === (string) $m['url']) {
                $rel = $dirRel . '/' . $stem . '-' . $kind . '.' . $fmt;
            }
            $abs = self::abs($rel);
            $r = ImageEngine::render($srcAbs, $abs, $fmt, ['width' => $w, 'watermark' => true], $q);
            if (!$r['ok']) {
                $out['errors'][] = self::KIND_LABELS[$kind] . ': ' . $r['error'];
                continue;
            }
            $chk = ImageEngine::probe($abs);
            if ($chk === null || $chk['format'] !== $fmt || abs((int) $chk['width'] - $w) > 2 || ImageEngine::integrity($abs, $fmt, (int) $chk['width'], (int) $chk['height']) !== null) {
                @unlink($abs);
                $out['errors'][] = self::KIND_LABELS[$kind] . ': the written file did not verify.';
                continue;
            }
            $bytes = (int) filesize($abs);
            if ($kind === 'avif' && $deliveredBytes > 0 && $bytes >= $deliveredBytes) {
                @unlink($abs);
                $out['skipped'][] = 'AVIF: not smaller than the ' . strtoupper($delivered) . ' file (' . self::humanBytes($bytes) . ' vs ' . self::humanBytes($deliveredBytes) . '), so it was not kept.';
                Database::execute('DELETE FROM media_derivatives WHERE media_id = :m AND kind = :k', [':m' => $id, ':k' => $kind]);
                continue;
            }
            Database::execute('INSERT INTO media_derivatives (media_id, kind, url, width, height, bytes, format, created_at) VALUES (:m, :k, :u, :w, :h, :b, :f, NOW())
                               ON DUPLICATE KEY UPDATE url = VALUES(url), width = VALUES(width), height = VALUES(height), bytes = VALUES(bytes), format = VALUES(format), created_at = NOW()',
                [':m' => $id, ':k' => $kind, ':u' => $rel, ':w' => $r['width'], ':h' => $r['height'], ':b' => $bytes, ':f' => $fmt]);
            $out['made'][] = ['kind' => $kind, 'format' => $fmt, 'url' => '/' . $rel, 'bytes' => $bytes, 'width' => (int) $r['width'], 'height' => (int) $r['height']];
        }
        if ($out['errors'] !== []) {
            self::log($id, 'formats', 'Some format copies could not be made: ' . implode(' ', $out['errors']), [], 'warning');
        }
        return $out;
    }

    /** Highest-quality file for re-processing: the kept original (public or in the Trash), else the delivered file. */
    public static function bestSource(array $m): ?string
    {
        if (!empty($m['original_url']) && is_file(self::abs((string) $m['original_url']))) {
            return self::abs((string) $m['original_url']);
        }
        $t = Database::selectOne("SELECT path FROM media_trash WHERE media_id = :id AND kind = 'original' AND status = 'trashed' ORDER BY id DESC LIMIT 1", [':id' => (int) $m['id']]);
        if ($t !== null && is_file(self::abs((string) $t['path']))) {
            return self::abs((string) $t['path']);
        }
        $f = self::abs((string) $m['url']);
        return is_file($f) ? $f : null;
    }

    /**
     * Change the delivered format (WebP, AVIF, JPEG, PNG). This changes the file address, so it is refused
     * for files that anything uses; the editor's "Save as new" covers that case.
     */
    public static function convert(int $id, string $fmt): array
    {
        $m = self::find($id);
        if ($m === null || $m['status'] !== 'active' || $m['type'] !== 'image' || $m['format'] === 'svg') {
            return ['ok' => false, 'message' => 'Only library images can be converted.'];
        }
        if (!in_array($fmt, ['webp', 'avif', 'jpg', 'png'], true)) {
            return ['ok' => false, 'message' => 'Unknown format.'];
        }
        if ($m['format'] === $fmt) {
            return ['ok' => true, 'message' => 'Already ' . strtoupper($fmt) . '.'];
        }
        $uses = MediaUsage::scan($m);
        if ($uses !== []) {
            return ['ok' => false, 'message' => 'Not converted: used by ' . MediaUsage::summary($uses) . ', and converting changes the file address. Use “Save as new” in the image editor instead.'];
        }
        $src = self::bestSource($m);
        if ($src === null) {
            return ['ok' => false, 'message' => 'The file is missing on disk.'];
        }
        $stem = (string) preg_replace('/\.[a-z0-9]+$/i', '', basename((string) $m['url']));
        $rel = dirname((string) $m['url']) . '/' . $stem . '.' . $fmt;
        if (is_file(self::abs($rel))) {
            $rel = dirname((string) $m['url']) . '/' . $stem . '-' . $fmt . '.' . $fmt;
        }
        $r = ImageEngine::render($src, self::abs($rel), $fmt, ['max_width' => MediaSettings::int('media_max_width'), 'watermark' => true], MediaSettings::int('media_webp_quality'));
        if (!$r['ok']) {
            self::log($id, 'convert', 'Conversion to ' . strtoupper($fmt) . ' failed: ' . $r['error'], [], 'error');
            return ['ok' => false, 'message' => $r['error']];
        }
        $oldRel = (string) $m['url'];
        if ($oldRel !== ($m['original_url'] ?? '') && MediaTrash::trashOriginal($m, self::abs($oldRel), $rel, 'Replaced by the ' . strtoupper($fmt) . ' conversion') === null) {
            @unlink(self::abs($rel));
            return ['ok' => false, 'message' => 'Could not move the previous file to the Trash; nothing was changed.'];
        }
        Database::execute('UPDATE media SET url = :u, filename = :n, format = :f, mime = :mi, width = :w, height = :h, bytes = :b, size_kb = :kb, engine = :e, updated_at = NOW() WHERE id = :id', [
            ':u' => $rel, ':n' => basename($rel), ':f' => $fmt, ':mi' => ImageEngine::MIME[$fmt], ':w' => $r['width'], ':h' => $r['height'],
            ':b' => $r['bytes'], ':kb' => (int) round($r['bytes'] / 1024), ':e' => $r['engine'], ':id' => $id,
        ]);
        self::registerOptimized($id, $rel, $r['width'], $r['height'], $r['bytes'], $fmt);
        self::log($id, 'convert', 'Converted to ' . strtoupper($fmt) . ' (' . self::humanBytes($r['bytes']) . ').');
        return ['ok' => true, 'message' => 'Converted to ' . strtoupper($fmt) . '.'];
    }

    /**
     * Image editor output. 'new' always creates a separate library file (with the same text and rights);
     * 'replace' is allowed only when nothing uses the image, and keeps the previous file in the Trash.
     * @return array{ok:bool,message:string,id?:int}
     */
    public static function saveEdit(int $id, array $ops, string $mode, ?int $by): array
    {
        $m = self::detail($id);
        if ($m === null || $m['status'] !== 'active' || $m['type'] !== 'image' || $m['format'] === 'svg' || (int) $m['animated'] === 1) {
            return ['ok' => false, 'message' => 'This file cannot be edited.'];
        }
        $src = self::bestSource($m);
        if ($src === null) {
            return ['ok' => false, 'message' => 'The file is missing on disk.'];
        }
        $p = ImageEngine::probe($src);
        // the editor works on the delivered image; scale its crop into the source's coordinates
        if ($p !== null && !empty($ops['crop'])) {
            [$sw] = ImageEngine::plan($p['width'], $p['height'], $p['orientation'], ['rotate' => (int) ($ops['rotate'] ?? 0)]);
            [$vw] = ImageEngine::plan((int) $m['width'], (int) $m['height'], 1, ['rotate' => (int) ($ops['rotate'] ?? 0)]);
            $f = $vw > 0 ? $sw / $vw : 1;
            if (abs($f - 1) > 0.001) {
                $ops['crop'] = array_map(static fn ($v): int => (int) round((int) $v * $f), $ops['crop']);
            }
        }
        $inFmt = (string) ($p['format'] ?? $m['format']);
        $fmt = ImageEngine::engineFor($inFmt, 'webp') !== '' ? 'webp' : (ImageEngine::engineFor($inFmt, $inFmt) !== '' ? $inFmt : '');
        if ($fmt === '') {
            return ['ok' => false, 'message' => 'No image library on this server can edit ' . strtoupper($inFmt) . ' files (' . ImageEngine::describe() . ').'];
        }
        $tmpDir = APP_ROOT . '/storage/cache';
        $tmp = $tmpDir . '/edit-' . bin2hex(random_bytes(6)) . '.' . $fmt;
        $r = ImageEngine::render($src, $tmp, $fmt, $ops, MediaSettings::int('media_webp_quality'));
        if (!$r['ok']) {
            return ['ok' => false, 'message' => $r['error']];
        }
        if ($mode === 'replace') {
            $uses = MediaUsage::scan($m);
            if ($uses !== []) {
                @unlink($tmp);
                return ['ok' => false, 'message' => 'Not replaced: used by ' . MediaUsage::summary($uses) . '. Save the edit as a new file instead.'];
            }
            $stem = (string) preg_replace('/(-edited-\d+)?\.[a-z0-9]+$/i', '', basename((string) $m['url']));
            $dirRel = dirname((string) $m['url']);
            $n = 1;
            do { $rel = $dirRel . '/' . $stem . '-edited-' . $n++ . '.' . $fmt; } while (is_file(self::abs($rel)));
            if (!@rename($tmp, self::abs($rel))) {
                @unlink($tmp);
                return ['ok' => false, 'message' => 'Could not save the edited file.'];
            }
            if (MediaTrash::trashOriginal($m, self::abs((string) $m['url']), $rel, 'Replaced in the image editor') === null) {
                @unlink(self::abs($rel));
                return ['ok' => false, 'message' => 'Could not move the previous file to the Trash; nothing was changed.'];
            }
            Database::execute('UPDATE media SET url = :u, filename = :n, format = :f, mime = :mi, width = :w, height = :h, bytes = :b, size_kb = :kb, original_url = NULL, updated_at = NOW() WHERE id = :id', [
                ':u' => $rel, ':n' => basename($rel), ':f' => $fmt, ':mi' => ImageEngine::MIME[$fmt], ':w' => $r['width'], ':h' => $r['height'],
                ':b' => $r['bytes'], ':kb' => (int) round($r['bytes'] / 1024), ':id' => $id,
            ]);
            self::registerOptimized($id, $rel, $r['width'], $r['height'], $r['bytes'], $fmt);
            self::makeDerivatives($id, self::abs($rel));
            self::log($id, 'edit', "Edited and replaced ({$r['width']}×{$r['height']}). The previous file is in the Trash.", ['ops' => $ops], 'info', $by);
            return ['ok' => true, 'message' => 'Image replaced. The previous version is in the Trash.', 'id' => $id];
        }
        try {
            $new = self::storeFile($tmp, (string) ($m['original_name'] ?: $m['filename']), [
                'by' => $by, 'hint' => (string) preg_replace('/\.[a-z0-9]+$/i', '', (string) $m['filename']) . '-edit', 'alt' => (string) $m['alt_text'],
                'caption' => (string) ($m['caption'] ?? ''), 'credit' => (string) ($m['credit'] ?? ''), 'title' => trim((string) $m['title'] . ' (edited)'),
                'folder' => $m['folder_id'] !== null ? (int) $m['folder_id'] : null, 'preoptimized' => true, 'allow_duplicate' => true,
            ]);
        } catch (\RuntimeException $e) {
            @unlink($tmp);
            return ['ok' => false, 'message' => $e->getMessage()];
        }
        Database::execute('UPDATE media SET parent_id = :p, source = :s, description = :d, decorative = :dec WHERE id = :id',
            [':p' => $id, ':s' => $m['source'], ':d' => $m['description'], ':dec' => (int) $m['decorative'], ':id' => $new['id']]);
        Database::execute('UPDATE media_metadata SET creator = :c, copyright_holder = :h, copyright_notice = :n, license_type = :l, license_url = :lu, usage_rights = :ur,
                                  attribution_required = :ar, attribution_text = :at, rights_status = :rs WHERE media_id = :id', [
            ':c' => $m['creator'], ':h' => $m['copyright_holder'], ':n' => $m['copyright_notice'], ':l' => $m['license_type'], ':lu' => $m['license_url'],
            ':ur' => $m['usage_rights'], ':ar' => $m['attribution_required'], ':at' => $m['attribution_text'], ':rs' => $m['rights_status'] ?? 'unknown', ':id' => $new['id'],
        ]);
        foreach ($m['categories'] as $c) {
            Database::execute('INSERT IGNORE INTO media_category_map (media_id, category_id) VALUES (:m, :c)', [':m' => $new['id'], ':c' => $c]);
        }
        self::log($new['id'], 'edit', 'Created from #' . $id . " in the image editor ({$r['width']}×{$r['height']}).", ['ops' => $ops], 'info', $by);
        return ['ok' => true, 'message' => 'Saved as a new file (#' . $new['id'] . '). The original is unchanged.', 'id' => (int) $new['id']];
    }

    // ================================================================== metadata

    /** Text fields. Empty values are stored as NULL (alt text as ''). Decorative images keep alt="". */
    public static function updateMeta(int $id, array $d): bool
    {
        if (self::find($id) === null) {
            return false;
        }
        $t = static fn (string $k, int $max): ?string => ($v = trim(mb_substr(strip_tags((string) ($d[$k] ?? '')), 0, $max))) !== '' ? $v : null;
        $set = ['alt_text = :alt', 'title = :title', 'caption = :cap', 'description = :descr'];
        $p = [':alt' => (string) $t('alt_text', 255), ':title' => $t('title', 255), ':cap' => $t('caption', 500), ':descr' => $t('description', 2000), ':id' => $id];
        if (array_key_exists('credit', $d)) { $set[] = 'credit = :credit'; $p[':credit'] = $t('credit', 160); }
        if (array_key_exists('source', $d)) {
            $src = (string) $t('source', 255);
            $set[] = 'source = :src';
            $p[':src'] = $src !== '' && safe_http_url($src) !== '' ? $src : null;
        }
        if (array_key_exists('decorative', $d)) {
            $set[] = 'decorative = :dec';
            $p[':dec'] = !empty($d['decorative']) ? 1 : 0;
            if (!empty($d['decorative'])) { $p[':alt'] = ''; }
        }
        Database::execute('UPDATE media SET ' . implode(', ', $set) . ', updated_at = NOW() WHERE id = :id', $p);
        SitemapStore::dirty(['image']);
        return true;
    }

    /** The photographer (media_metadata.creator); empty clears it. */
    public static function setCreator(int $id, string $name): void
    {
        $name = trim(mb_substr(strip_tags($name), 0, 160));
        Database::execute('INSERT INTO media_metadata (media_id, creator, rights_status, updated_at) VALUES (:id, :c, \'unknown\', NOW())
                           ON DUPLICATE KEY UPDATE creator = VALUES(creator), updated_at = NOW()', [':id' => $id, ':c' => $name !== '' ? $name : null]);
    }

    /** Copyright and licence fields. Nothing is guessed: empty fields stay unknown. */
    public static function saveRights(int $id, array $d): void
    {
        $t = static fn (string $k, int $max): ?string => ($v = trim(mb_substr(strip_tags((string) ($d[$k] ?? '')), 0, $max))) !== '' ? $v : null;
        $lic = (string) ($d['license_type'] ?? '');
        $lurl = (string) $t('license_url', 255);
        $att = (string) ($d['attribution_required'] ?? '');
        $status = in_array((string) ($d['rights_status'] ?? ''), ['unknown', 'entered', 'verified'], true) ? (string) $d['rights_status'] : 'entered';
        Database::execute('INSERT IGNORE INTO media_metadata (media_id) VALUES (:id)', [':id' => $id]);
        Database::execute('UPDATE media_metadata SET creator = :c, copyright_holder = :h, copyright_notice = :n, license_type = :l, license_url = :lu, usage_rights = :ur,
                                  attribution_required = :ar, attribution_text = :at, rights_status = :rs, updated_at = NOW() WHERE media_id = :id', [
            ':c' => $t('creator', 160), ':h' => $t('copyright_holder', 160), ':n' => $t('copyright_notice', 255),
            ':l' => isset(MediaSettings::LICENSES[$lic]) && $lic !== '' ? $lic : null, ':lu' => $lurl !== '' && safe_http_url($lurl) !== '' ? $lurl : null,
            ':ur' => $t('usage_rights', 2000), ':ar' => $att === '1' ? 1 : ($att === '0' ? 0 : null), ':at' => $t('attribution_text', 255), ':rs' => $status, ':id' => $id,
        ]);
    }

    /** @param list<int> $cats */
    public static function setCategories(int $id, array $cats, bool $replace = true): void
    {
        if ($replace) {
            Database::execute('DELETE FROM media_category_map WHERE media_id = :id', [':id' => $id]);
        }
        foreach (array_unique(array_map('intval', $cats)) as $c) {
            if ($c > 0) {
                Database::execute('INSERT IGNORE INTO media_category_map (media_id, category_id) SELECT :m, id FROM media_categories WHERE id = :c', [':m' => $id, ':c' => $c]);
            }
        }
    }

    public static function setFolder(int $id, ?int $folder): void
    {
        Database::execute('UPDATE media SET folder_id = (SELECT id FROM media_folders WHERE id = :f), updated_at = NOW() WHERE id = :id', [':f' => $folder, ':id' => $id]);
    }

    /** Re-read dimensions, format and EXIF from the file (job "metadata"). */
    public static function refreshTechnical(int $id): array
    {
        $m = self::find($id);
        if ($m === null) {
            return ['ok' => false, 'message' => 'Not found.'];
        }
        $p = ImageEngine::probe(self::abs((string) $m['url']));
        if ($p === null) {
            return ['ok' => false, 'message' => 'The file could not be read.'];
        }
        [$w, $h] = in_array((int) $p['orientation'], [5, 6, 7, 8], true) ? [$p['height'], $p['width']] : [$p['width'], $p['height']];
        $b = (int) filesize(self::abs((string) $m['url']));
        Database::execute('UPDATE media SET width = :w, height = :h, format = :f, mime = :mi, bytes = :b, size_kb = :kb, has_alpha = :a, color_profile = COALESCE(color_profile, :cp), updated_at = NOW() WHERE id = :id',
            [':w' => $w, ':h' => $h, ':f' => $p['format'], ':mi' => $p['mime'], ':b' => $b, ':kb' => (int) round($b / 1024), ':a' => $p['has_alpha'] === null ? null : (int) $p['has_alpha'], ':cp' => $p['color_profile'], ':id' => $id]);
        return ['ok' => true, 'message' => 'Technical details refreshed.'];
    }

    /**
     * Register image files in /assets/uploads that are not in the library yet (uploads made before v2,
     * banners, error-page images). Files are not moved or changed; responsive sizes are queued.
     * @return array{added:int,skipped:int}
     */
    public static function importExisting(?int $by): array
    {
        $root = APP_ROOT . '/assets/uploads';
        $known = array_flip(array_map(static fn ($u) => ltrim((string) $u, '/'), array_merge(
            array_column(Database::select('SELECT url FROM media'), 'url'),
            array_column(Database::select('SELECT url FROM media_derivatives'), 'url'),
            array_column(Database::select("SELECT original_url AS url FROM media WHERE original_url IS NOT NULL"), 'url')
        )));
        $added = $skipped = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            $rel = 'assets/uploads/' . ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($root))), '/');
            if (!$f->isFile() || isset($known[$rel]) || !preg_match('/\.(jpe?g|png|gif|webp|avif)$/i', $rel)
                    || preg_match('/-(?:\d{2,4})\.webp$|\.opt\.|\/\.tmp-|-poster\.jpg$/i', $rel)) {
                $skipped++;
                continue;
            }
            $p = ImageEngine::probe($f->getPathname());
            if ($p === null) {
                $skipped++;
                continue;
            }
            $b = (int) $f->getSize();
            [$w, $h] = in_array((int) $p['orientation'], [5, 6, 7, 8], true) ? [$p['height'], $p['width']] : [$p['width'], $p['height']];
            $id = self::create([
                'url' => $rel, 'type' => 'image', 'alt_text' => '', 'title' => self::titleFrom(pathinfo($rel, PATHINFO_FILENAME)), 'width' => $w, 'height' => $h,
                'size_kb' => (int) round($b / 1024), 'bytes' => $b, 'uploaded_by' => null, 'sha1' => sha1_file($f->getPathname()) ?: null,
                'original_name' => basename($rel), 'mime' => $p['mime'], 'format' => $p['format'], 'filename' => basename($rel),
                'original_format' => $p['format'], 'original_width' => $w, 'original_height' => $h, 'original_bytes' => $b,
                'orientation' => $p['orientation'], 'color_profile' => $p['color_profile'], 'has_alpha' => $p['has_alpha'], 'animated' => $p['animated'] ? 1 : 0,
                // imported files keep their address: they are only given responsive sizes, never re-encoded in place
                'optimize_status' => 'skipped', 'optimize_error' => 'Imported from the uploads folder; the file is delivered as it is.',
            ]);
            Database::execute('INSERT IGNORE INTO media_metadata (media_id, exif) VALUES (:id, :x)', [':id' => $id, ':x' => $p['exif'] !== [] ? json_encode($p['exif'], JSON_UNESCAPED_UNICODE) : null]);
            if (!$p['animated']) {
                MediaJobs::enqueue('derivatives', $id, [], 'import', $by);
            }
            MediaJobs::enqueue('usage', $id, [], 'import', $by);
            $added++;
        }
        if ($added > 0) {
            self::log(null, 'import', "Registered $added existing file(s) from /assets/uploads.", [], 'info', $by);
            SitemapStore::dirty(['image']);
        }
        return ['added' => $added, 'skipped' => $skipped];
    }

    // ================================================================== legacy helpers (pre-v2 files)

    /** Writes the 480/800 copies of a legacy WebP upload with GD, when GD can (srcset fallback). */
    public static function makeVariants(string $path): void
    {
        if (!preg_match('/\.webp$/i', $path) || !is_file($path) || !ImageEngine::canWrite('webp')) {
            return;
        }
        $info = @getimagesize($path);
        if (!$info) {
            return;
        }
        foreach (self::VARIANT_WIDTHS as $vw) {
            $out = (string) preg_replace('/\.webp$/i', '-' . $vw . '.webp', $path);
            if ((int) $info[0] > $vw + 40 && !is_file($out)) {
                ImageEngine::render($path, $out, 'webp', ['width' => $vw], 78);
            }
        }
    }

    // ================================================================== log

    public static function log(?int $mediaId, string $action, string $message, array $context = [], string $level = 'info', ?int $userId = null): void
    {
        try {
            Database::execute('INSERT INTO media_log (media_id, user_id, action, level, message, context, created_at) VALUES (:m, :u, :a, :l, :msg, :c, NOW())', [
                ':m' => $mediaId, ':u' => $userId ?? Auth::id(), ':a' => mb_substr($action, 0, 40), ':l' => $level,
                ':msg' => mb_substr($message, 0, 500), ':c' => $context !== [] ? json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            ]);
        } catch (\Throwable) {
            // logging must never break an upload
        }
    }
}
