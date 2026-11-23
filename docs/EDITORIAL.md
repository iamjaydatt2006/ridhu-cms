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

## Messages (contact form)

Admin → Engagement → **Messages** (`admin/messages.php`, `messages.js`, `src/ContactMessages.php`, permission
`messages`). Search (name, email, subject, text), All / Unread / Read with counts, 20 / 50 / 100 per page, all in SQL;
pages and links keep the search and the filter. Opening a message marks it read; Mark read / unread, Delete (one
message, by id, after a confirmation), Mark all as read, Delete read, and bulk actions on selected or all matching
messages. Message text is always escaped.

**Reply** sends an email from the CMS with `App\Mailer`: SMTP when `mail.host` is set in `config/config.php`
(ssl / tls / none, AUTH LOGIN, certificate checked), else PHP mail(). The sender's message is quoted under the reply;
Reply-To is the site's contact address. Every attempt is stored in `contact_message_replies` with its result and is
shown under the message. "Sent" is shown only when the SMTP server accepted the message; with PHP mail() the page says
that delivery cannot be confirmed; a refusal shows the server's reason. Without JavaScript every action is a form.

## Author profiles

Authors are the staff accounts (no second author list). Public part of an account (**Users → edit → Public author
profile**; the address also on **My Profile**):

* **Address** `/author/{slug}/`, made from the name (Devanagari names are transliterated), editable: lowercase letters,
  numbers and single hyphens, unique. An old address keeps working (301 to the new one, `author_slug_redirects`). The
  login name is never used as an address for new accounts.
* **Public profile**: the profile page exists, the person is listed under `/author/`, and bylines link to the page.
  Off: bylines show the name without a link and the address answers 404. Suspended accounts are never public.
* **Structured data**: on, the Person entity has the page address, photo, job title, bio, topics and profiles; off,
  only the name (a byline still needs it).
* Shown publicly: name, photo, designation, bio, topics (expertise), website and social profiles. Never: email, login
  name, role, ids.

`/author/` lists public authors (most published stories first; search with `?q=`; 24 a page). `/author/{slug}/` lists
the published stories credited to the person (the primary author or a public byline role from Settings → Newsroom
Collaboration; internal roles such as photographer do not count), newest first with `?page=N`, their published web
stories, and the authors they share bylines with. Unknown or private addresses answer 404, `?page=1` 301, a page past
the end 404. Code: `src/Authors.php`, `authors.php`, `author.php`.

## Visual Stories (homepage)

The homepage row shows published Web Stories only (`App\WebStories::viewable`: status published, publish time
reached, at least one page visible), newest first, with the story's own cover and address. News articles never appear
there; with no published story the row is not shown. Appearance → Homepage → "Web stories strip" switches it off.
