# Pages

*Admin → Pages* manages the site's pages: the seven built-in pages and any number of your own. Editors need the
`pages` permission.

## Files

| Path | What it is |
|---|---|
| `src/Pages.php` | The model: lookup, state, list and counts, slugs, validation, saving, duplicate, delete, publish / unpublish, autosave. |
| `database/admin/pages.php` | The list and the editor (served as `admin/pages.php`), plus the JSON autosave endpoint `pages.php?action=autosave`. |
| `database/admin/pages.js` | Autosave, the copy kept on this device, the unsaved-changes warning, restore, slug from the title, counters, image preview. |
| `page.php` | The public page at `/page/{slug}`, and previews. |
| `database/migrations/202611260001_pages_cms.php` | Adds the new columns and the `page_autosaves` table. |
| `tools/a11y/pages.mjs` | The end-to-end test (below). |

## Addresses

- Your own pages are at `/page/{slug}`.
- The built-in pages (About, Contact, Advertise, Privacy policy, Terms of use, Cookie policy, Disclaimer;
  `is_system = 1`) keep their own PHP files and addresses, such as `/about-us.php`. They are always published, cannot be
  deleted, and their address cannot be changed. Their text, SEO and social fields can be edited. `/page/about-us`
  redirects (301) to `/about-us.php`.
- An address is made from the title as it is typed, until you edit it by hand. It must be unique and may hold
  letters, digits and hyphens. The site's own words (`admin`, `api`, `article`, `category`, `page`, `search`, …) and
  the built-in slugs are refused, and a taken address gets a suggestion.
- Changing the address of a public page adds a 301 redirect from the old address to the new one. Redirects that
  pointed at the old address are moved to the new one, so there are no chains.
- Deleting a public page makes its address answer 410 Gone (`gone_urls`). Publishing a page again at that address
  removes the 410 entry and any redirect from it.

## Status

| State | Stored as | Readers |
|---|---|---|
| Draft | `status = 'draft'` | Not shown (404). |
| Scheduled | `status = 'published'`, `published_at` in the future | Shown from `published_at`. |
| Published | `status = 'published'`, `published_at` now or earlier | Shown. |

In the editor, **Publish** (**Update** on a published page) stores the page as published; with a future publication
date it is scheduled. **Save draft** (**Unpublish and save as draft** on a published page) stores it as a draft.
Built-in pages have a single **Save**. In the list, **Publish** and **Unpublish** change the state without opening
the page. **Preview** shows the form's current text, saved or not, in a new tab, with a notice that only editors see
it. Previews need an editor's session and are sent with `noindex, nofollow`.

## Fields

Title (up to 160 characters), address, text (rich-text editor, [EDITOR.md](EDITOR.md)), excerpt (500), featured image
with its description, author, publication date and time, SEO title (160), meta description (255), canonical address,
"hide from search engines" (`noindex`), social title (160), social description (300) and social image. The created and
modified times are kept by the server. `App\Seo::forPage()` builds the page's title, description, canonical, robots,
Open Graph and X tags and JSON-LD from these fields. The page sitemap lists custom pages that are public, not
`noindex`, and have no canonical address pointing elsewhere.

## The list

Tabs for All, Published, Draft and Scheduled with their counts, a search (title, address, meta description, excerpt
and text), and pagination. Each row has Edit, a link to the page (or its preview), Duplicate, Publish or Unpublish,
and Delete (with a confirmation). Built-in pages come first. Duplicate creates a draft
called "Title (copy)" with its own address and no canonical address.

## Saving

- Every change is a POST with the session's CSRF token, and every field is checked on the server. A field with an
  error is marked and the form keeps everything that was typed.
- The text is sanitised by `App\Html::forStorage()` (the article allow-list). Scripts, event handlers and untrusted
  iframes are removed; YouTube, Vimeo and the other trusted embeds are kept.
- Saves run in a transaction. The page row is locked and its `version` must still be the one the editor opened.
  If someone else saved in between, nothing is overwritten: the form keeps your version and names who changed the
  page and when.
- A database error is logged, nothing is changed, and the form keeps the text.
- The editor mode (visual or HTML source) is stored in `editor_mode`. A page last edited in HTML source opens in
  HTML source with its exact stored text.
- The Save buttons are disabled after the first click, so a double click saves once.

## Autosave

- About 1.5 seconds after a change, the form is sent to `pages.php?action=autosave` (JSON, `X-CSRF` header). The
  state next to the buttons reads Unsaved changes, Saving…, Saved or Not saved.
- Autosaves are private working copies in `page_autosaves`, one per editor and page (a new page uses a random key).
  They never change the page itself, so readers only see what was saved.
- A sequence number makes the server ignore an older request that arrives after a newer one.
- When an autosave fails (offline, server error), the copy is also kept in the browser's `localStorage`, and the
  request is retried after 2, 4, 8 … up to 30 seconds. Leaving the page with unsaved changes asks first.
- On reopening, a working copy that differs from the stored page is offered with **Restore** or **Discard**.
  A copy identical to the stored page is removed. Saving the page removes its working copy.

## Migration and rollback

- **Migration**: `202611260001_pages_cms.php` runs on the next admin request (or one-click update). It only adds
  what is missing: `status`, `excerpt`, `featured_image`, `image_alt`, `seo_title`, `canonical_url`, `robots`,
  `og_title`, `og_desc`, `og_image`, `author_id`, `published_at`, `created_at`, `updated_by`, `version`,
  `editor_mode` and `is_system` on `pages`, and the `page_autosaves` table. The slug becomes `VARCHAR(160)`.
  Existing pages stay published with their text, and their modified times are kept. Running it again changes
  nothing. `App\Upgrade` now notices new migration files by their names, not only by a version change.
- **Rollback**: install the previous release, or `git revert` the Pages commit. The added columns and table are
  harmless to the previous code, which reads only `slug`, `title`, `meta_desc` and `body`. Custom pages created
  since then are not shown by the previous code but stay in the database. To remove the additions by hand, back up
  first, then drop `page_autosaves` and the added columns.

## Tests

`tools/a11y/pages.mjs` runs in real Chrome with database checks, and runs in CI (browser-flows job). It changes test
data, so it needs `--yes` and a test database, and removes what it created at the end. When the Media Library has
no images, it adds one entry for a bundled image and removes it afterwards. It covers:

- creating a page, typing in the visual editor and in HTML source, and clicks inside the source never switching
  back to the visual editor;
- HTML source kept through save, autosave, preview and reopening;
- images from the Media Library, videos (file, second format, poster, YouTube, Vimeo), editing and removing them;
- draft, publish, schedule, preview, duplicate, delete, slug changes with redirects, and 410 after deletion;
- autosave, failures, retry, restore and discard, and the unsaved-changes warning;
- search, tabs and pagination with 25 extra pages;
- the built-in pages (locked address, no delete, the 301 from `/page/…`);
- permissions, CSRF (form and autosave), scripts, event handlers and untrusted frames in the text;
- 320 px to 1920 px.

```
SITE_ROOT=/path/to/site node tools/a11y/pages.mjs http://127.0.0.1:8099 --user=… --pass=… --db=TEST_DB --mysql="mysql -h127.0.0.1 -uroot" --yes
```
