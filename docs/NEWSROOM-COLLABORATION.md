# Newsroom collaboration

Several people can work on one story: reporters write, contributors add to it, editors review, comment and approve,
and the byline credits exactly the people an editor chose. Code: `src/Collab/*`, the article editor
(`admin/article-edit.php`, `collab.js`, `includes/collab-ui.php`, `includes/collab-side.php`), `admin/collab-api.php`,
`admin/revisions.php`, `admin/assignments.php`, `admin/notifications.php`, `admin/collab-settings.php`.
Test: `php tools/collab-test.php --yes --base=URL` (multi-account scenarios over HTTP, 183 checks).

## Who may do what

The existing roles and **People → Permissions** decide. Two rights were added:

| Right | Default | Allows |
|---|---|---|
| Assignments (`assign`) | editors | assign stories (reporter, team, editor, priority, deadline, instructions) |
| Bylines & credits (`credits`) | editors | choose who is credited, in which role and order, and the primary author |

| Role | Typical rights |
|---|---|
| Reporter / author | create stories; open and edit stories they work on (primary author, credited, on the team, or assigned); submit for review; comment, reply, suggest edits |
| Editor | every story; review, request changes, approve (Verify News); assign; set bylines |
| Senior editor | an editor with **Publish directly**: also publishes, schedules and gives the second approval |
| Administrator | everything |

Every rule is checked on the server. A live story (published, scheduled, archived) changes only with the publish right;
others can still comment and suggest edits on it.

## Bylines and credits

`article_authors` lists the credited people of a story with a role and a position. Roles: Lead author, Co-author,
Contributing writer, Reporter, Photographer, Fact checker, Editor. **System → Newsroom Collaboration** sets which roles
are shown to readers (default: the first four). The primary author stays in `articles.author_id` (author page, feeds,
older code) and is always credited. A person is credited once per story (primary key). Suspended accounts cannot be
added and are never shown. Working on a story never adds a credit.

The public page, the author boxes and the NewsArticle JSON-LD use the same list (`Credits::publicFor`):

* one or two authors: "By A" / "By A and B"; three or more: "By A, B and +N contributors", which expands to everyone
  with role and designation; overlapping avatars of fixed size (no layout shift);
* one author box per credited author;
* `author` in NewsArticle: one `Person` per credited author, in byline order, each with its author page URL; one
  `article:author` meta tag each; the publisher stays one `NewsMediaOrganization`; no credited active author → the
  publisher is the author;
* author pages, author feeds and the author sitemap include stories where the person is a public co-author.

Restoring an old version keeps today's byline.

## Assignments and team

One assignment per story (`article_assignments`): reporter, editor, priority, deadline, internal instructions, status
(Assigned, In progress, Submitted for review, Changes requested, Approved, Published). The status follows the workflow;
the team's first save moves Assigned to In progress. Additional contributors and reviewers are the story's team
(`article_collaborators`): access in the CMS, no public credit. **News → Assignments** lists your stories or the whole
desk (open, overdue, by status) and creates new assignments as drafts credited to the reporter.

The list has a search (headline, reporter or editor), a count on every tab (one query, `Assignments::counts()`, with
the search applied), 10 / 20 / 50 / 100 rows per page, and an Edit link to the story's "Assignment & team" box.
"New assignment" opens the form above the list; it uses the full width (`.fields` grid, then the team picker beside
the instructions, stacked under 1100 px).

The team picker (`admin/includes/team-picker.php`, `team-picker.js`) is shared by the Assignments page and the editor:
filter people and editorial teams, one role per person (Contributor or Reviewer; the server keeps Contributor if both
arrive), "Add team" checks every active member of an editorial team as a contributor, a live count of the selection,
an empty state, and a scroll box for long lists. Without JavaScript it is a plain list of checkboxes.

## Saving safely

There is no WebSocket server (shared cPanel hosting cannot keep one running). Collaboration uses versioned saves,
a private working copy and short polling:

* `articles.version` goes up by one with every saved change. The editor sends the version it was opened with.
* The save locks the story row. Same version → written. Older version → three-way merge of the starting version,
  this person's form and the current version: edits to different fields or paragraphs combine (saved as a "merge"
  revision, the person is told whose version they were combined with); the same field or paragraph changed by both is
  a **conflict**: nothing is written, the submission is kept as a "conflict" revision, and the editor shows both sides
  (who saved the newer version, when) to choose Yours / Theirs / Keep both per field and paragraph. The choice is put in
  the form and saved like any edit, so a third save in between is merged again. A stale save never replaces a newer
  version.
* Values the CMS generates (summary from the text, SEO title and description, image caption) do not count as edits.
* Push options and live-coverage details are written only if nobody changed them since the form was opened.
* Bulk actions, SEO Analyzer fixes and tag renames that change a story also raise its version.

This is not simultaneous typing in one document (no CRDT/OT): two people editing the same paragraph at the same time
get a conflict to resolve, never a silent overwrite.

**Autosave and recovery (working copy).** Every field of the editor is autosaved, not only the text: headline,
summary, text (read from the editor of the active mode, visual or HTML source), SEO and social fields, canonical and robots, structured-data type,
featured image and its alt text, caption, credit and photographer, categories and main category, tags, byline and roles,
assignment, editorial teams, takeaways, corrections, article-experience switches, publication time and flags. Nobody
has to press Save draft to keep their work.

* **Where it goes.** `article_drafts` holds each person's private working copy of a story (one per person and story).
  It never changes the story: publishing, scheduling, notifications, sitemaps and caches only follow an explicit Save,
  Update, Publish or Schedule. A published story keeps its public version until Update ("not on the site until you
  press Update" in the status). Preview shows the working version in a new tab.
* **New stories.** The Add New page issues a draft key for the person (random part plus an HMAC, so the server knows it
  issued it); the first autosave, also one sent while the tab is hidden or closed, and the Save button all use that
  key, and the first confirmed autosave puts it in the address (`?draft=KEY`, so a reload or a later visit continues
  it). Every new story has exactly one copy (`UNIQUE user_id + draft_key`), and no story row exists until Save. Save
  (also Submit, Publish, Schedule) turns the copy into the story and moves its checkpoints there.
* **Closed keys.** When a new story's copy is saved or discarded its key is recorded in `article_draft_closed`. An
  autosave that arrives afterwards with that key (or with a key the server never issued) is refused with `410 gone`
  and writes nothing, so a saved or discarded story can never come back as an "unsaved new story". A tab still open on
  such a story stops autosaving and says so; *Retry now* starts a new copy on purpose, *Save draft* keeps the page.
* **Unsaved new stories (Add New).** A one-line panel, shown only when there is something to recover, collapsed by
  default; it opens to the list with *Continue*, *History* and *Discard* per story and *Discard all* (with 2 or more).
  Both ask first and delete the copy and its autosave checkpoints for good (`POST drafts_discard`); saved, submitted
  and published stories are never touched, and only the signed-in person's own copies can be listed or discarded.
  Copies with nothing typed are not listed (removed after 24 hours). A copy left behind by earlier versions whose
  headline became one of the person's stories after the copy was started is moved into that story's history
  (*revisions.php*, "Left over after the story was saved") instead of being listed.
* **When.** 1.5 s after the last keystroke (at most 10 s of typing without a save), 0.3 s after a choice (checkbox,
  select, picker), on leaving a field or a section, when the tab is hidden or closed (`keepalive`), and every 10 s
  whatever the server has not confirmed. One request at a time per tab, at least a second apart.
* **Order and conflicts.** Each request carries the tab id, a sequence number and the copy revision it builds on. An
  older request arriving late is ignored ("stale"). A copy saved meanwhile from another tab or device is never
  overwritten: the tab says so and offers "Keep this tab's version" (the other one is kept as a checkpoint) or "Load
  the other version". Another person's save of the story is announced (presence), and Save merges as described above.
* **This device.** Pending changes are written to IndexedDB (`ridhu-editor`; localStorage if it is unavailable) and
  removed only after the server confirmed exactly that state.
* **Status.** Saving… · All changes saved HH:MM (only after the server confirmed exactly what is in the form) · Unsaved
  changes · You are offline. Changes are stored locally and will sync when connection returns · Unable to save changes.
  Retrying... (with Retry now; back-off 2 s to 60 s) · Recovered unsaved changes · session expired (a fresh token is
  fetched after you sign in again) · read only. Plus the version and who saved it.
* **Recovery.** On opening a story the server copy and the device copy are compared by revision, not by clock: a
  device copy that builds on the latest server copy is offered first; an older one is only used if you choose it (the
  server copy is then kept as a checkpoint). Restoring puts every field back (repeated rows such as takeaways and
  corrections included) and saves it. A copy made on an older story version is merged on Save.
* **Leaving.** The browser asks only while something is not confirmed by the server.
* **Checkpoints.** `article_draft_checkpoints`: the first autosave, then one every few minutes of editing (Settings →
  Newsroom Collaboration, default 5), and one before a copy is discarded, replaced or recovered. 30 are kept per person
  and story by default (5-200); the newest is never removed. History → **Your autosaved copies** lists, compares and
  loads them (only your own).
* **API** (`collab-api.php`): `autosave` answers 200 saved / 200 stale / 409 conflict / 429 throttled / 413 too large
  (3 MB) / 403 / 419, with `article_id`, `draft_key`, `rev`, `revision_id` (checkpoint), `saved_at` and `message`;
  `draft`, `draft_discard`, `checkpoint`, `token`. Autosave needs the right to change the story.

**Presence.** Each open editor tab reports every 20 seconds (60 when the tab is hidden; back-off on errors; at most one
stored report per 4 seconds). The toolbar shows who is here: Editing (unsaved changes), Reviewing (an editor who is not
on the team), Viewing. A tab that stops reporting disappears after 75 seconds. When someone saves a newer version the
editor says so, with a link to the differences and, if you have no changes, to load it.

## Revision history

Every saved change writes `article_revisions` (version, kind, user, time, changed fields, words added and removed, full
tracked state) and one `article_revision_fields` row per changed field with the previous and new value. Tracked: title,
summary, text, slug, images and captions, categories, primary author and byline, SEO and social fields, canonical,
indexing, structured-data type, flags, video, source, type, publish date, and the article-experience data (takeaways,
corrections, switches). The first change of an older story first stores its state as a baseline.

**History** (toolbar) lists versions and unapplied conflicting saves; view one version (compared with the previous),
compare any two (fields side by side; text paragraph by paragraph with word-level changes), restore (needs the right
to change the story). Restoring writes a new version; nothing is deleted.

## Comments and suggestions

The Comments drawer (internal; served only by `collab-api.php` to people who may open the story, never on public pages):
general or paragraph comments, replies, resolve / reopen, @username mentions (with suggestions while typing), and
suggested edits ("replace these words with…"). Accepting a suggestion changes the saved text as a new version (same
locking); rejecting closes it with an optional reason. Comment text is escaped on output. Posting is limited to 20
comments and replies a minute per person.

## Approval

The workflow is the existing one (`src/Workflow.php`): Draft → Pending review → Changes requested / Approved →
Scheduled / Published → Archived. "Reject" is now called **Request changes** and requires a note. With **two
approvals** (Newsroom Collaboration settings) the first approval is recorded (`approve_step`) and the story stays in
review until a different person with the publish right approves; only administrators can publish before that.

## Notifications

`article_notifications`, one row per person and event (unique key, so repeats send nothing). Events: assigned,
mentioned, submitted for review (the assigned editor and reviewers, else everyone with Verify News), changes requested,
approved, published, a collaborator updated the story (at most once per 30 minutes per story), new comments and
replies, deadline approaching (once per assignment; 1–24 hours before, from page requests every 5 minutes and from
`tools/cron.php`). Nobody is notified about their own action; autosaves notify nobody.

Channels per person and event (**Notifications → Preferences**): in the CMS (bell in the top bar, Notifications page),
email (PHP `mail()`, sent after the response; switchable for the whole site), browser push on the person's own browsers
(the site's VAPID key and service worker; needs push enabled in Push → Settings). Defaults: everything in the CMS;
email for assignments, mentions, submissions, change requests and deadlines.

## Tables

`article_authors`, `article_assignments`, `article_collaborators`, `article_presence`, `article_drafts`, `article_draft_checkpoints`,
`article_revisions`, `article_revision_fields`, `article_comments`, `article_comment_replies`, `article_activity_logs`,
`article_notifications`, `collab_notification_prefs`, `staff_push_subscriptions`, and the column `articles.version`.
All InnoDB with foreign keys (story rows cascade; people keep history with `SET NULL`) and indexes on the story and
person columns. Created by `App\Collab\Schema::ensure()` (migration `collab_v1`, nothing dropped); existing stories are
credited to their author. Autosave v2 (`collab_autosave_v1`, `Schema::ensureAutosave()`) only adds columns to
`article_drafts`, a unique key and the checkpoint table; older new-story copies get a draft key. Migration
`202611300001_draft_closed_keys` adds `article_draft_closed` (closed draft keys of new stories, kept 90 days).
