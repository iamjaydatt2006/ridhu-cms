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

Editors (featured image, CKEditor, error pages, web stories) use the same path synchronously, so the URL they receive is final.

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
