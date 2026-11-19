# Comments

Threaded reader comments on article pages, moderated in Admin → Comments, configured in
Admin → Settings → Comments.

## Data

The existing `comments` table was extended in place by `App\Upgrade` (flag `comments_v2`). No rows
are moved or deleted; existing comments become top-level comments.

| Column | Meaning |
|---|---|
| `parent_id` | `NULL` for a top-level comment, else the comment being answered |
| `root_id` | top-level comment of the thread (a top-level comment points to itself) |
| `depth` | 0 for top-level, parent + 1 for a reply; capped by the *Deepest reply level* setting |
| `status` | `pending`, `approved`, `rejected`, `spam`, `deleted` (old `trash` rows count as deleted) |
| `owner_hash` | SHA-256 of the author's staff id or guest cookie; decides who may edit or delete |
| `fingerprint` | duplicate check (same person, story, parent and text within 24 hours) |
| `edited_at`, `updated_at`, `deleted_at` | timestamps |

New tables: `comment_likes` (one row per comment and person, primary key prevents double likes),
`comment_reports` (unique per comment and reporter), `comment_log` (every moderation action).

Rules enforced on the server:

- A reply's parent must exist, belong to the same story and be approved. Parents never change after
  insert, so cycles are impossible.
- Deleting a comment that has replies keeps it as a placeholder ("This comment has been removed.");
  its text and author are never sent to the browser. Permanent deletion is refused while replies exist.
- A reply is shown only when every comment above it is visible (recursive CTE in `Comments::VIS`).
- Email and IP address are never selected by public queries.

## Requests

`comment-action.php` answers JSON. Reads: `a=page` (threads, sorted and paged), `a=replies` (more
replies of one thread). Writes need POST and the session CSRF token: `submit`, `like`, `report`,
`edit`, `delete`. The comment form also works without JavaScript (posts to the article page).

Loading uses a fixed number of queries per request: one page of threads, the first replies of
every thread on the page (window function), reply counts, and thread totals.

## Spam and abuse

Honeypot field, minimum time between page load and post, per-person and per-IP rate limits,
duplicate detection, link limit (over the limit = held, far over = spam), blocked words (= spam),
mostly-capitals and repeated-character checks (= held). Comments from signed-in staff skip
moderation. A comment with *N* open reports is hidden for review (setting, default 5).

## Structured data

Approved comments that are on the page are added to the `NewsArticle` node as nested `Comment`
objects (`@id` = page URL + `#comment-ID`, `parentItem`, `author` as `Person`, ISO 8601 dates,
`interactionStatistic` only when the comment has likes). `commentCount` equals the visible total.
The page is never marked as `DiscussionForumPosting`: it is publisher-authored news.
Removed comments are left out; their visible replies move up one level in the markup.
Valid schema.org does not guarantee a Google rich result.
