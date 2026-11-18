# Editorial workflow

Stories move through these statuses (`src/Workflow.php`):

| Status | Visible to readers | Meaning |
|---|---|---|
| Draft | no | Being written. New stories start here. |
| Pending review | no | Sent by the writer; waiting for an editor. |
| Approved | no | Checked by an editor; ready to schedule or publish. |
| Scheduled | at the publish time | Goes live automatically at the chosen date and time. |
| Published | yes | Live on the site. |
| Archived | no | Taken off the site, kept in the admin. |
| Rejected | no | Returned to the writer with the editor's note. |
| Trash | no | Deleted from the list (existing behaviour). |

## Actions and rights

| Action | From | Needs |
|---|---|---|
| Save draft | any (live stories: *Publish directly* only) | access to the story |
| Submit for review | draft, rejected, pending, approved | access to the story |
| Approve | pending | *Verify News* |
| Reject (reason required) | pending, approved, scheduled | *Verify News* |
| Schedule (future time required) | draft, pending, approved, rejected, scheduled | *Publish directly* |
| Publish | draft, pending, approved, rejected, scheduled | *Publish directly* |
| Unpublish | published, scheduled | *Publish directly* |
| Archive | published | *Publish directly* |
| Restore to draft | archived, trash, rejected | *Publish directly* |

Admins hold every right; the others are set per role in **People → Permissions**. Reporters and authors only open their own stories. The **Save / Update** button keeps the current status (an edit to a published story stays published). Every action is recorded in `article_events` and shown under *History* in the editor.

Nothing becomes public without a person who holds *Publish directly* choosing Publish or Schedule.

## Scheduling and time zones

Dates are entered and shown in the site time zone (`app.timezone` in `config/config.php`, e.g. `Asia/Kolkata`). PHP and the MySQL session use the same offset, so `NOW()` and `date()` agree.

Scheduled stories are published by `Workflow::publishDue()`, which claims each row with a conditional `UPDATE`, so a story is published once even if two runs overlap. It runs:

- on page requests, at most once a minute (`storage/cache/schedule.tick`);
- from cron, for exact times: `* * * * * php /path/to/site/tools/cron.php`.

## Preview

*Preview* opens the story as readers would see it, with the unsaved form values, without saving. The preview is kept in the session and visible only to the signed-in user (editors, or the story's author). It is sent with `noindex`.

## HTML in stories

Story HTML is sanitised by HTML Purifier before it is stored and again when it is shown (`App\Html::forStorage()` and `App\Html::clean()`).

Allowed elements: `p br h2 h3 h4 h5 h6 strong b em i u s ul ol li blockquote figure figcaption img a table thead tbody tfoot tr th td caption hr pre code sub sup div span` (`h1` becomes `h2`).

Allowed attributes: `href src alt title width height class id colspan rowspan scope target rel loading decoding`, and `style` reduced to `text-align`, `width` and `height` (editor alignment and image size). URLs may use `http`, `https`, `mailto` and `tel` only.

Removed: scripts, event handlers, `javascript:` and `data:` URLs, iframes from untrusted hosts, `object`, `embed`, forms, `meta`, `style`/`link` tags, SVG and MathML. Media from YouTube, Vimeo, Dailymotion, Spotify, X, Instagram, TikTok and Facebook is embedded through the editor's *Insert media* / *Embed code* and rebuilt from the URL on the server.

The HTML source mode warns, while you type, about anything the filter will remove. After saving, the confirmation lists what was removed.

Tests: `php tools/sanitizer-test.php`. Re-clean stored content after changing the allow-list: `php tools/resanitize.php` (dry run), then `--apply`.
