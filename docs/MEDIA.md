# Media library

Admin → Assets: **Media Library**, **Image Gallery**, **Media Trash**, **Media Settings** (admins).
Code: `src/Media.php`, `src/ImageEngine.php`, `src/MediaTrash.php`, `src/MediaJobs.php`, `src/MediaUsage.php`,
`src/MediaGalleries.php`, `src/MediaSettings.php`, `src/SvgSanitizer.php`. Schema: `Upgrade::mediaV2()` (flag `media_v2`).

## Upload and optimisation

1. The browser uploads one file per request (`admin/media-api.php?action=upload`) so the queue shows real progress and each
   file can be cancelled. Size and type are checked in the browser and again on the server.
2. The server reads the bytes: `finfo` and the image decoder must agree on the type; JPEG, PNG, GIF, WebP, AVIF (setting),
   SVG (setting, cleaned by `SvgSanitizer`), MP4/WebM and PDF (settings). Size and megapixel limits apply. The same bytes
   uploaded twice (SHA-1) are not stored again.
3. The original is stored as uploaded in `assets/uploads/media/YYYY/MM/` and registered. EXIF orientation, camera fields,
   Artist and Copyright are read (GPS is never stored). EXIF rights values stay "unverified".
4. An `optimize` job writes the delivered copy (WebP by default, scaled to the largest delivered width, never upscaled,
   orientation applied, metadata stripped), **verifies it** (decodable, expected format and size) and writes the responsive
   sizes (thumb/small/medium/large). Only then does the original move to the Trash. If the WebP copy would be larger than
   the original, the original is delivered. If anything fails, the original stays in place and the error is recorded.
5. Back ends: Imagick → GD → ffmpeg (CLI, no shell), each only for formats it can really read and write
   (Media Settings shows what this server has). Without any encoder, files are stored and delivered as uploaded.

Editors (featured image, the article editor, error pages, web stories) use the same path synchronously, so the URL they receive is final.

6. **Integrity.** A file cut off during the transfer keeps a valid header, so `ImageEngine::integrity()` also checks the
   end of the file (JPEG end-of-image marker, PNG `IEND`, GIF trailer, WebP RIFF size, AVIF `ftyp`) and decodes JPEG and
   PNG files up to 12 megapixels with GD, treating "premature end" warnings as damage. Damaged files are refused before
   anything is stored.
7. **Format copies** (`Media::makeFormats()`, setting *Also make AVIF and JPEG / PNG copies*, on by default): after the
   optimised copy, a full-size AVIF (only when the server can encode AVIF and the result is smaller than the delivered
   file; quality setting `media_avif_quality`, 60) and a fallback in JPEG, or PNG for transparent images. Each file is
   read back and checked before it is recorded (`media_derivatives` kinds `avif` and `fallback`). They are never put in
   `srcset` (one format per `srcset`). The pages still deliver WebP with responsive sizes; the copies are available in the
   library (Media item → Sizes) for software that needs them.

## Featured image field (article editor)

`featured-image.js` with `media-api.php` actions `featured_upload`, `featured_process`, `featured_meta` and
`featured_info`. Each stage shown is a real operation:

| Stage | What happens |
|---|---|
| Preparing | in the browser: extension, size limit (the server's real limit, `MediaSettings::maxBytes()`), the picture decodes |
| Uploading | `XMLHttpRequest` upload progress: percent, bytes sent of total; Cancel aborts the request |
| Processing | the server reads the real type from the bytes, checks integrity and stores the file |
| Optimising | 16:9 centre crop, resize (never up), WebP, responsive sizes, AVIF and JPEG copies |
| Saving | alt text, caption, credit, photographer and description are written to the library item |
| Completed | the field holds the new address; the story keeps it when it is saved |

Retry starts again at the stage that failed (a stored file is not uploaded again). Drag and drop, the Media Library
picker and a typed address also work. The preview shows the dimensions, the uploaded and delivered sizes, the saving,
the copies and the status, also after a reload. The story form cannot be submitted while an upload is running.
Errors are specific: unsupported type, too large (with the limit), damaged file, interrupted connection, no permission,
storage not writable, optimisation failed (the upload stays usable).

## Library page (media.php, media.js)

- **Layout:** spacing comes from the containers (`--ml-pad` 20 px, 12 px on phones; one grid gap `--ml-gap`). The grid is
  `repeat(auto-fill, minmax(min(100%, var(--ml-min)), 1fr))`; S / M / L set the minimum card width (136 / 180 / 260 px),
  Compact narrows the gap and hides the details lines. Every card has the same height (the badge line is reserved).
- **Thumbnails:** the shared `.media-thumb` component (admin.css), also used by the dashboard, picker, galleries, Trash
  and image-field previews. Transparent files get a checkerboard; the toolbar switches it between light and dark
  (for white logos), remembered in the browser.
- **Selection:** `.is-selected` draws a ring and a tint only; no size, border width, padding or position changes. The
  selection is kept when switching grid / list, S / M / L or density on the same page of results (sessionStorage);
  filters, another page or a bulk action start fresh. Shift-click selects a range; the count is announced.
- **Filters:** active filters are listed as removable chips with the number of matching files; Reset clears them.
- **Upload:** drag and drop or choose, several files at once, real progress, type and size checks before sending,
  cancel, retry (failed or cancelled, valid files), duplicate detection. When the queue is done, the results are
  replaced in place (no reload); the selection is kept.
- **List view:** thumbnail, filename, alt text, dimensions, size, format and optimisation, usage, uploader, date and
  actions; on tablets and phones each file becomes one compact row.

## Image engines and diagnostics

`App\ImageEngine` is the only code that decodes or encodes images. Engines, in order of preference: **Imagick**, then
**GD**, then **ffmpeg** (command line, no shell). For every job the first engine that can really read the source format
and write the target format is used; formats are checked before converting, and an output is renamed into place only
after its bytes were verified to be the expected format and size. The upload pipeline picks the output from these
capabilities: WebP when wanted and possible, otherwise the original format, otherwise the file is stored and delivered as
uploaded (status *skipped*, with the reason). Uploads never stop working because an engine is missing.

**Admin → System → Health → Image processing** reports the PHP that serves the request (version, SAPI, binary, whether it
can load extensions), the Imagick extension, ImageMagick, GD (with the formats it reads and writes), ffmpeg, the active
engine, and WebP / AVIF output. Missing Imagick is a warning when another engine works and an error only when nothing can
process images. Install commands for the detected system are shown, never run. *Media Settings* shows the same summary.

Common findings:

- **Imagick “Not available” on a static PHP build.** If PHP has no extension folder (shown as “cannot load extensions”),
  no extension can be added to that binary; use a packaged PHP (e.g. PHP-FPM) with `php-imagick`, or rely on the fallback.
- **GD without JPEG / WebP.** Some GD builds read and write only PNG and GIF. Photos are then processed by ffmpeg when it is
  installed; otherwise they are stored as uploaded.
- After installing a library, restart PHP and press *System → Cache → Detect again*.

Safety: the type is read from the bytes (`getimagesize` + `finfo` must agree; PNG header CRC checked), size and megapixel
limits are applied from the header before anything is decoded (decompression bombs are refused), Imagick runs with memory,
map and pixel-area limits and with the decoder fixed to the verified format, and temporary files are removed on failure.

`php tools/image-test.php` runs real conversions with engines switched off one by one (CI runs it with Imagick installed).

### ffmpeg inside the CMS

Web story videos need `ffmpeg` and `ffprobe`; images use them as a third engine. When the server has none (most shared
hosting), Media Settings → **Install ffmpeg** downloads the static Linux build pinned in `App\FfmpegInstaller`
(ffmpeg-static release b6.1.1: FFmpeg 7.0.2 by John Van Sickle, GPL; x86_64 and arm64), checks the SHA-256 of each
file, runs `-version`, and installs both into `storage/bin/` (about 160 MB). A system copy in /usr/bin or /usr/local/bin
is always preferred. `storage/bin` is denied to the web, ignored by Git, kept by deployments and not part of backups.
It needs Linux, PHP `proc_open` and `curl`, and a host that allows running programs from the account; the page says
which of these is missing. **Remove** deletes the CMS copy.

## Trash and retention

`storage/media-trash/` (not web-accessible). Two kinds: replaced originals and deleted library files. Default retention
24 h (Media Settings). `MediaTrash::cleanup()` runs from `tools/cron.php` and, without cron, after page responses.
Before deleting it checks again: anything that links to the file keeps it (the expiry is extended and the reason logged),
and an original is never deleted when the delivered file it belongs to is missing.

## Protection

`MediaUsage::scan()` searches articles (images, content), live updates, web stories, pages, ads, profile photos,
team members, TV schedule, site settings and galleries for the exact paths of an asset (delivered file, kept original,
every size). Files used by published content, public galleries, profiles or settings cannot be trashed, deleted,
converted or replaced. The image editor's "Save as new" never touches the original.

## Jobs

`media_jobs`: pending → processing → completed / failed, up to 3 attempts with 1, 2, 4 min back-off; stuck jobs return to
the queue after 15 min. Run by cron, by the library page while an upload batch is optimising, by
Media Settings → "Run queued jobs now", and in small batches after page responses.

## Galleries

Public galleries: `/gallery/{slug}` (ImageGallery structured data with per-image credit, creator, copyright and licence
when recorded) and `[gallery id=N]` on its own line in an article. Private and draft galleries are admin-only.

## Known limits

- ffmpeg does not convert embedded colour profiles (Imagick does); wide-gamut photos may shift slightly when only ffmpeg is available.
- Transparent images cannot be written as JPEG/AVIF by ffmpeg (WebP and PNG keep transparency).
- Animated GIF/WebP are kept as uploaded.
- No AI metadata suggestions are offered: no AI service is configured, and rights data is never guessed.
