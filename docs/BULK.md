# Bulk selection and bulk actions

Admin lists have a checkbox column. When at least one row is ticked, a toolbar shows how many records are selected and
the actions that apply to them.

Code: `src/Bulk/` (`Resource`, one resource class per section, `Jobs`, `Export`, `Registry`), `database/admin/bulk-api.php`,
`database/admin/bulk.js`, `database/admin/includes/bulk.php`. Tests: `tools/bulk-test.php`.

## Selecting

- **Rows:** tick them one by one. Shift-click ticks every row between two clicks.
- **Whole page:** the header checkbox ticks every row on the current page. On phones the table header is hidden, so the
  same control appears above the list.
- **All matching:** *Select all N matching* (offered once the whole page is ticked) selects every record that matches the
  current search and filters, on all pages. The server resolves this from the same filters as the list. Unticking a row
  afterwards excludes it.
- **Keeping the selection:** the selection is kept per section in the browser tab (sessionStorage). It survives
  pagination, sorting, column changes and switching filters. The toolbar says how many selected records are on other
  pages or outside the current filters.
- **When filters change:** an "all matching" selection belonged to the old filters, so it is cleared with a note. Rows
  ticked one by one stay selected.
- **Deleted records:** ids that no longer exist, or that you can no longer see, are dropped from the selection when the
  page loads, with a note.
- **Clear selection** empties it.

## Actions per section

| Section | Actions |
|---|---|
| All News | Publish, Unpublish, Move to Draft, Schedule (one time, optionally spaced by N minutes), Move to Trash, Restore, Delete Permanently, Change Category, Change Author, Add Tags, Remove Tags, Feature, Unfeature, Enable / Disable Comments, Export (CSV) |
| Comments | Approve, Reject, Mark as Spam, Move to Pending, Dismiss Reports, Delete, Restore, Delete Permanently (administrators), Export |
| Categories | Activate, Deactivate, Show in / Hide from Menu, Delete (empty categories only), Export |
| Tags | Merge Into…, Delete, Export |
| People & Reporters | Activate, Suspend, Change Role, Export (administrators only; your own account is never included) |
| Ads | Activate, Deactivate, Delete, Export |
| Messages | Mark as Read / Unread, Delete, Export |

The Media Library keeps its own bulk actions (`media-bulk.php`). It already handles trash with usage checks, folders,
categories, background optimisation and ZIP download. Pages have no bulk actions: there is a fixed set of them, and
they can only be edited.

Only actions that fit the selection are shown. Each record carries state tokens such as `published featured
comments-open`, and an action is offered when at least one selected record has a token it applies to. If an action fits
only some of the selection, its button shows how many it applies to. Stories in the Trash only offer Restore, Delete
Permanently and Export.

## Trash for stories

Stories now go to the Trash first. This applies to bulk *Move to Trash* and to the trash button on each row; `trash` is a
workflow status in `App\Workflow`.

- **Leaving the site:** a story in the Trash disappears from the site and from *All*. It appears under the *Trash* tab.
- **Restoring:** *Restore* brings it back as a draft.
- **Deleting permanently:** this is offered only for stories in the Trash. You must type `DELETE` to confirm. Addresses
  that were public answer "410 Gone".
- **Who may trash a story:**
  - contributors may trash their own unpublished stories;
  - stories that are published, scheduled or archived need the *Publish directly* right.

## Confirmation, progress and reports

- **Confirmation:** destructive actions ask for confirmation first. Permanent deletion of stories, comments, categories,
  tags, ads and messages requires typing `DELETE`.
- **Input:** actions that need input (category, author, tags, role, schedule time) open a dialog that validates it. The
  server validates it again.
- **Progress:** the job runs on the server in batches and the dialog shows progress. *Stop* cancels the records not
  processed yet; what is already done stays done.
- **Report:** at the end the dialog shows done, failed and skipped counts. Every failed or skipped record is listed with
  its reason (for example "the chosen author is not an active staff member" or "kept: it still has replies"). Records
  are never skipped silently.
- **Retry:** *Retry N failed* starts a new job with exactly the failed records, using the same action and input.
- **After the job:** failed and skipped records stay selected; successful ones leave the selection. The page reloads when
  the dialog is closed.

## Server side

- **Endpoint:** `bulk-api.php` takes POST only and checks the CSRF token (header `X-CSRF`, or `_csrf` for the CSV
  download).
  - **Section access** follows the existing permissions: articles for every staff role, comments needs `comments`,
  categories `categories`, tags `tags`, ads `ads`, messages `messages`, users administrators only.
  - **Actions** are listed per user. For example, Publish, Schedule, Feature and Change Author need the publish right.
  - **Errors:** an unknown action, unknown section, invalid id or invalid input is refused before anything changes.
- **Per-record checks:** every record is checked again when it is processed.
  - Contributors only reach their own stories: loading and "all matching" both apply this filter.
  - Status changes go through `Workflow::apply()`, so they follow the same rules, history and side effects as the editor.
  - Comment moderation goes through `Comments::moderate()` and tag changes through `Tags`. There is no second
    implementation of any of them.
- **Jobs:** a job is stored in `bulk_jobs`, with one row per record in `bulk_job_items`.
  - The primary key is (job, record), so a record is processed at most once per job, even if it was selected twice.
  - A MySQL `GET_LOCK` per job keeps a second request from running the same job; the test runs three processes at once.
  - Each record is changed in its own transaction together with its item status. A failure rolls back only that record.
    An interrupted run leaves the record pending, so the next run processes it.
  - Comment moderation, which has its own transactions, is claimed before it runs. If the process dies during that
    record, it is reported as interrupted instead of being guessed.
- **Batches:** each `run` request processes records for at most about 5 seconds. "All matching" is resolved in keyset
  pages of 2,000 ids, and records are loaded 50 at a time. No query contains more than a few hundred ids. A job holds at
  most 20,000 records.
- **Publishing in bulk:**
  - It sends no push notifications, so hundreds of stories do not become hundreds of notifications.
  - It submits the published URLs to IndexNow in one request at the end.
- **Logging:** every finished job is written to the audit trail (`seo_log`, event `bulk`) with its counts and the first
  failures. CSV exports are logged too. Job records older than 30 days are removed by cron.
- **CSV export:** it is streamed in batches and starts with a UTF-8 BOM. Cells starting with `=`, `+`, `-`, `@`, a tab or
  a carriage return get a leading apostrophe, so a spreadsheet does not run them as formulas. It contains only records
  the user may see.

## Comments per story

*Disable Comments* sets `articles.comments_closed`. The story keeps its existing comments. The comment form and reply
buttons are replaced by "Comments are closed for this story", and the server refuses new comments. The site-wide switch
in Comment settings is unchanged.

## Adding bulk actions to another list

1. Write a `Resource` subclass with `actions()`, `filterSql()`, `load()`, `states()`, `title()` and `apply()`, plus the
   optional `prepare()`, `finish()` and `exportRow()`. Register it in `Registry`.
2. In the page:
   - load the resource and the row states with `$bulk = bulk_resource('key')` and `$states = bulk_states($bulk, $ids)`;
   - add `bulk_check_all()` to the header and `bulk_check($bulk, $id, $states, $label)` to each row, both in a
     `bulk-cell` column;
   - add `bulk_toolbar($bulk, $filters, $total)` once.
