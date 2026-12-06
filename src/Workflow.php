<?php

declare(strict_types=1);

namespace App;

/**
 * Editorial workflow for articles.
 *
 *   draft ──submit──▶ pending ──approve──▶ approved ──publish──▶ published ──archive──▶ archived
 *   (with two-step approval, Admin → Newsroom Collaboration: the first approval is recorded as approve_step and the
 *    story stays pending until a second person with the publish right approves; only administrators skip it)
 *     ▲                 │  ▲                  │  └──schedule──▶ scheduled ──(time)──▶ published
 *     │                 └──reject (reason)──▶ rejected                      │
 *     └──────────── restore / unpublish ◀───────────────────────────────────┘
 *   any status ──trash──▶ trash ──restore──▶ draft      (trash ──delete permanently──▶ gone)
 *
 * Who may do what:
 *  - anyone who can open the article: save draft, submit for review
 *  - "verify" right (editors by default): approve, reject
 *  - "publish" right: publish, schedule, unpublish, archive, restore
 * Admins hold every right. Nothing is ever published without someone who holds the
 * publish right choosing Publish or Schedule; scheduled stories go live on time through
 * publishDue(), which runs on page requests (throttled) and from tools/cron.php.
 */
final class Workflow
{
    public const STATUSES = [
        'draft'     => 'Draft',
        'pending'   => 'Pending review',
        'approved'  => 'Approved',
        'scheduled' => 'Scheduled',
        'published' => 'Published',
        'archived'  => 'Archived',
        'rejected'  => 'Changes requested',
        'trash'     => 'Trash',
    ];

    /** action => [allowed from-statuses ('*' = any), to-status, required right ('' = none), label] */
    public const ACTIONS = [
        'save_draft' => [['*'], 'draft', '', 'Save draft'],
        'submit'     => [['draft', 'rejected', 'pending', 'approved'], 'pending', '', 'Submit for review'],
        'approve'    => [['pending'], 'approved', 'verify', 'Approve'],
        'reject'     => [['pending', 'approved', 'scheduled'], 'rejected', 'verify', 'Request changes'],
        'schedule'   => [['draft', 'pending', 'approved', 'rejected', 'scheduled'], 'scheduled', 'publish', 'Schedule'],
        'publish'    => [['draft', 'pending', 'approved', 'rejected', 'scheduled', 'published'], 'published', 'publish', 'Publish'],
        'unpublish'  => [['published', 'scheduled'], 'draft', 'publish', 'Unpublish'],
        'archive'    => [['published'], 'archived', 'publish', 'Archive'],
        'restore'    => [['archived', 'trash', 'rejected'], 'draft', 'publish', 'Restore to draft'],
        // Trash: the story leaves the site but can be restored (Restore to draft) or deleted for good from the Trash.
        // Contributors may trash their own unpublished stories; anything live needs the publish right (see allowed()).
        'trash'      => [['draft', 'pending', 'approved', 'scheduled', 'published', 'archived', 'rejected'], 'trash', '', 'Move to Trash'],
    ];

    /**
     * Bulk mode (App\Bulk): stories published in a batch are collected here instead of pinging IndexNow one by one,
     * and no push notification is sent for them (hundreds of stories must not become hundreds of notifications).
     * The bulk job submits the collected URLs to IndexNow in one request when it finishes.
     */
    public static bool $batch = false;
    /** @var list<int> */
    public static array $batchPublished = [];

    /** Actions this user may run on an article in $status. */
    public static function allowed(string $status, bool $isOwner = true): array
    {
        $out = [];
        foreach (self::ACTIONS as $action => [$from, , $right]) {
            if (!in_array('*', $from, true) && !in_array($status, $from, true)) {
                continue;
            }
            if ($right !== '' && !Auth::can($right)) {
                continue;
            }
            // Contributors work on their own stories only, and cannot pull a live story back to draft.
            if ($right === '' && !$isOwner && !Auth::can('verify')) {
                continue;
            }
            if (in_array($action, ['save_draft', 'trash'], true) && in_array($status, ['published', 'scheduled', 'archived'], true) && !Auth::can('publish')) {
                continue;
            }
            // two-step approval (Newsroom Collaboration settings): only administrators skip the approvals
            if (in_array($action, ['publish', 'schedule'], true) && in_array($status, ['draft', 'pending', 'rejected'], true)
                && Collab\Config::approvalSteps() === 2 && !Auth::isAdmin()) {
                continue;
            }
            $out[] = $action;
        }
        return $out;
    }

    public static function can(string $action, string $status, bool $isOwner = true): bool
    {
        return in_array($action, self::allowed($status, $isOwner), true);
    }

    /**
     * Move an article through the workflow. Validates the transition and the user's
     * rights, writes the status and the audit event, and runs publish side effects.
     * @param array{note?:string,published_at?:string} $ctx
     * @return string the new status
     * @throws \RuntimeException with a message safe to show the editor
     */
    public static function apply(int $id, string $action, array $ctx = []): string
    {
        $row = Database::selectOne('SELECT id, status, author_id, published_at FROM articles WHERE id = :id', [':id' => $id]);
        if ($row === null) {
            throw new \RuntimeException('Article not found.');
        }
        $from    = (string) $row['status'];
        // the story's team (credited people, collaborators, assigned reporter / editor) counts as its owner
        $isOwner = (int) $row['author_id'] === (int) Auth::id() || Collab\Access::isMember($id);
        if (!isset(self::ACTIONS[$action])) {
            throw new \RuntimeException('Unknown action.');
        }
        if (!self::can($action, $from, $isOwner)) {
            throw new \RuntimeException('You are not allowed to ' . strtolower(self::ACTIONS[$action][3]) . ' a story that is ' . strtolower(self::STATUSES[$from] ?? $from) . '.');
        }
        $to   = self::ACTIONS[$action][1];
        $note = trim(mb_substr((string) ($ctx['note'] ?? ''), 0, 2000));
        $set  = ['status = :s'];
        $p    = [':s' => $to, ':id' => $id];

        switch ($action) {
            case 'reject':
                if ($note === '') {
                    throw new \RuntimeException('Please give a reason for rejecting the story.');
                }
                $set[] = 'review_note = :note'; $set[] = 'reviewed_by = :rb'; $set[] = 'reviewed_at = NOW()';
                $p[':note'] = $note; $p[':rb'] = Auth::id();
                break;
            case 'approve':
                if (!Collab\Hooks::approvalCompletes($id)) {
                    // first of two approvals: recorded, the story stays in review until someone with the publish right approves
                    self::log($id, 'approve_step', $from, $from, $note);
                    Collab\Hooks::workflow($id, 'approve_step', $from, $from, $note);
                    return $from;
                }
                $set[] = 'review_note = NULL'; $set[] = 'reviewed_by = :rb'; $set[] = 'reviewed_at = NOW()';
                $p[':rb'] = Auth::id();
                break;
            case 'submit':
                $set[] = 'submitted_at = NOW()';
                break;
            case 'schedule':
                $when = self::parseLocal((string) ($ctx['published_at'] ?? ''));
                if ($when === null || $when <= time() + 30) {
                    throw new \RuntimeException('Choose a publish date and time in the future to schedule the story.');
                }
                $set[] = 'published_at = :pa';
                $p[':pa'] = date('Y-m-d H:i:s', $when);
                break;
            case 'publish':
                // Keep the first publication time; a future date given with Publish becomes "now".
                $set[] = 'published_at = CASE WHEN published_at IS NULL OR published_at > NOW() THEN NOW() ELSE published_at END';
                $set[] = 'modified_at = GREATEST(COALESCE(modified_at, NOW()), COALESCE(published_at, NOW()))';
                break;
        }
        StoryInvalidation::around($id, static function () use ($set, $p): void {
            Database::execute('UPDATE articles SET ' . implode(', ', $set) . ' WHERE id = :id', $p);
        });
        SitemapStore::dirtyArticle($id);
        self::log($id, $action, $from, $to, $note);
        Collab\Hooks::workflow($id, $action, $from, $to, $note);   // assignment status, team notifications

        if ($to === 'published' && $from !== 'published') {
            if (self::$batch) {
                self::$batchPublished[] = $id;
            } else {
                IndexNow::notifyArticle($id);
                WebPush::maybeNotifyArticle($id);
            }
        }
        return $to;
    }

    /** Record a workflow event (who, what, from → to, note). */
    public static function log(int $articleId, string $action, string $from, string $to, string $note = ''): void
    {
        try {
            Database::execute(
                'INSERT INTO article_events (article_id, user_id, action, from_status, to_status, note, created_at)
                 VALUES (:a, :u, :ac, :f, :t, :n, NOW())',
                [':a' => $articleId, ':u' => Auth::id() ?: null, ':ac' => $action, ':f' => $from, ':t' => $to, ':n' => $note !== '' ? $note : null]
            );
        } catch (\Throwable) {
            // The audit trail must never block publishing.
        }
    }

    /** @return list<array<string,mixed>> newest first */
    public static function history(int $articleId, int $limit = 20): array
    {
        return Database::select(
            'SELECT e.action, e.from_status, e.to_status, e.note, e.created_at, u.name AS user_name
               FROM article_events e LEFT JOIN users u ON u.id = e.user_id
              WHERE e.article_id = :a ORDER BY e.created_at DESC, e.id DESC LIMIT ' . max(1, $limit),
            [':a' => $articleId]
        );
    }

    /**
     * Publish every scheduled story whose time has come. Safe to run concurrently:
     * each row is claimed with a conditional UPDATE, so a story is published once.
     * @return list<int> ids published by this call
     */
    public static function publishDue(): array
    {
        $due = Database::select("SELECT id FROM articles WHERE status = 'scheduled' AND published_at <= NOW() ORDER BY published_at ASC, id ASC LIMIT 50");
        $done = [];
        foreach ($due as $r) {
            $id = (int) $r['id'];
            $n = 0;
            StoryInvalidation::around($id, static function () use ($id, &$n): void {
                $n = Database::execute(
                    "UPDATE articles SET status = 'published', modified_at = GREATEST(COALESCE(modified_at, published_at), published_at)
                      WHERE id = :id AND status = 'scheduled' AND published_at <= NOW()",
                    [':id' => $id]
                );
            });
            if ($n > 0) {
                $done[] = $id;
                // The story is published (the UPDATE above); what follows are side effects. One of them failing (a
                // notification service down, a full disk) is recorded and must neither stop the other side effects nor
                // leave the remaining due stories unpublished until the next tick.
                foreach ([
                    'sitemap' => static fn () => SitemapStore::dirtyArticle($id),
                    'log' => static fn () => self::log($id, 'auto_publish', 'scheduled', 'published', 'Published on schedule'),
                    'newsroom' => static fn () => Collab\Hooks::workflow($id, 'auto_publish', 'scheduled', 'published'),
                    'indexnow' => static fn () => IndexNow::notifyArticle($id),
                    'push' => static fn () => WebPush::maybeNotifyArticle($id, 'schedule'),
                ] as $what => $fn) {
                    try {
                        $fn();
                    } catch (\Throwable $e) {
                        AppErrors::event('cron', 'warning', 'Story #' . $id . ' is published, but its "' . $what . '" follow-up failed: ' . $e->getMessage(), ['story' => $id]);
                    }
                }
            }
        }
        if ($done !== []) {
            SeoLog::add('success', 'schedule', count($done) . ' scheduled stor' . (count($done) === 1 ? 'y' : 'ies') . ' published', ['ids' => $done]);
        }
        return $done;
    }

    /** Run publishDue() at most once a minute per server (exclusive lock + file mtime), on any request. */
    public static function tick(): void
    {
        $lock = APP_ROOT . '/storage/cache/schedule.tick';
        $last = is_file($lock) ? (int) @filemtime($lock) : 0;
        if (time() - $last < 60) {
            return;
        }
        $fh = @fopen($lock . '.lock', 'c');
        if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) {
            if (is_resource($fh)) {
                fclose($fh);
            }
            return;
        }
        try {
            clearstatcache(true, $lock);
            $last = is_file($lock) ? (int) @filemtime($lock) : 0;
            if (time() - $last < 60) {
                return;
            }
            @touch($lock);
            self::publishDue();
            Collab\Hooks::tick();               // assignment deadline reminders (every five minutes at most)
            LiveBlogs::publishDue();
            WebStories::publishDue();
            // Fallback when cron is not active: run small batches after the response so visitors never wait.
            // When cron is healthy (ran within 180s), skip visitor fallback to keep PHP workers free.
            $cronLast = max(
                (int) strtotime((string) (Settings::raw('seo_cron_last') ?? '')),
                (int) strtotime((string) (Settings::raw('push_cron_last') ?? ''))
            );
            $cronHealthy = $cronLast > time() - 180;
            if (PHP_SAPI !== 'cli' && !$cronHealthy) {
                try {
                    if (Push\Sender::due()) {
                        Push\Sender::kick(8.0);
                    }
                } catch (\Throwable) {
                }
                if (MediaTrash::due() || (int) Database::scalar("SELECT COUNT(*) FROM media_jobs WHERE status = 'pending' AND available_at <= NOW()") > 0) {
                    register_shutdown_function(static function (): void {
                        try {
                            if (session_status() === PHP_SESSION_ACTIVE) {
                                session_write_close();
                            }
                            if (function_exists('fastcgi_finish_request')) {
                                fastcgi_finish_request();
                            } elseif (function_exists('litespeed_finish_request')) {
                                litespeed_finish_request();
                            }
                            MediaJobs::run(2, 4.0);
                            if (MediaTrash::due()) {
                                MediaTrash::cleanup(20);
                            }
                        } catch (\Throwable) {
                            // never surface scheduler errors to a visitor
                        }
                    });
                }
            }
        } catch (\Throwable) {
            // never break a page because of the scheduler
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /** Parse a datetime-local value in the site timezone; null when invalid. */
    public static function parseLocal(string $v): ?int
    {
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        $d = \DateTime::createFromFormat('Y-m-d\TH:i:s', $v) ?: \DateTime::createFromFormat('Y-m-d\TH:i', $v) ?: \DateTime::createFromFormat('Y-m-d H:i:s', $v);
        return $d instanceof \DateTime ? $d->getTimestamp() : null;
    }

    /** Status badge HTML for admin lists. */
    public static function pill(string $status): string
    {
        $cls = match ($status) {
            'published' => 'p-pub',
            'pending'   => 'p-pend',
            'approved'  => 'p-ok',
            'scheduled' => 'p-sched',
            'rejected'  => 'p-rej',
            default     => 'p-draft',
        };
        return '<span class="pill ' . $cls . '">' . htmlspecialchars(self::STATUSES[$status] ?? ucfirst($status), ENT_QUOTES, 'UTF-8') . '</span>';
    }
}
