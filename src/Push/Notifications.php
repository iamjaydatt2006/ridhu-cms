<?php

declare(strict_types=1);

namespace App\Push;

use App\Auth;
use App\Database;

/**
 * Notification records: create, edit, schedule, approve, cancel, retry, duplicate, list and analytics.
 *
 * Lifecycle (status):
 *   draft ─┬─> scheduled ──(time reached, Sender)──> queued ──> sending ──> sent | partial | failed
 *          └─> queued                                  ▲
 *   pending_approval ──(approve)──> queued / scheduled ┘        any not-yet-finished state ──> cancelled
 * "sent" means every push service accepted the message for delivery; it does not mean a reader saw it. The browser
 * reports "shown" (the service worker displayed it) and "clicked" receipts separately, when it can.
 */
final class Notifications
{
    public const STATUSES = [
        'draft' => 'Draft', 'pending_approval' => 'Waiting for approval', 'scheduled' => 'Scheduled', 'queued' => 'Queued',
        'sending' => 'Sending', 'sent' => 'Sent', 'partial' => 'Partly sent', 'failed' => 'Failed', 'cancelled' => 'Cancelled',
    ];
    public const EDITABLE = ['draft', 'pending_approval', 'scheduled'];
    public const SOURCES = ['manual' => 'Composer', 'article' => 'Article', 'live' => 'Live blog', 'test' => 'Test'];

    // ------------------------------------------------------------------ audience

    /** @return array{devices:list<string>,browsers:list<string>,groups:list<int>,test:bool} */
    public static function audience(array $in): array
    {
        $pick = static fn ($v, array $allowed): array => array_values(array_intersect(array_map('strval', (array) $v), array_keys($allowed)));
        $groups = array_values(array_filter(array_map('intval', (array) ($in['groups'] ?? []))));
        return [
            'devices'  => $pick($in['devices'] ?? [], Subscribers::DEVICES),
            'browsers' => $pick($in['browsers'] ?? [], Subscribers::BROWSERS),
            'groups'   => $groups,
            'test'     => !empty($in['test']),
        ];
    }

    /** SQL condition (on push_subscriptions s) for an audience: always active subscriptions only. */
    public static function audienceSql(array $aud): array
    {
        $w = ["s.status = 'active'"];
        $p = [];
        if (!empty($aud['test'])) {
            $w[] = 's.is_test = 1';
        }
        foreach (['devices' => 'device', 'browsers' => 'browser'] as $k => $col) {
            if (!empty($aud[$k])) {
                $ph = [];
                foreach (array_values($aud[$k]) as $i => $v) {
                    $ph[] = ":{$col}{$i}";
                    $p[":{$col}{$i}"] = $v;
                }
                $w[] = "s.$col IN (" . implode(',', $ph) . ')';
            }
        }
        if (!empty($aud['groups'])) {
            $w[] = 'EXISTS (SELECT 1 FROM push_group_members m WHERE m.subscription_id = s.id AND m.group_id IN (' . implode(',', array_map('intval', $aud['groups'])) . '))';
        }
        return [implode(' AND ', $w), $p];
    }

    public static function audienceCount(array $aud): int
    {
        [$w, $p] = self::audienceSql($aud);
        return (int) Database::scalar("SELECT COUNT(*) FROM push_subscriptions s WHERE $w", $p);
    }

    public static function audienceLabel(array $aud): string
    {
        $parts = [];
        if (!empty($aud['test'])) { $parts[] = 'test devices'; }
        if (!empty($aud['devices'])) { $parts[] = implode(' / ', array_map(static fn ($d) => Subscribers::DEVICES[$d] ?? $d, $aud['devices'])); }
        if (!empty($aud['browsers'])) { $parts[] = implode(' / ', array_map(static fn ($b) => Subscribers::BROWSERS[$b] ?? $b, $aud['browsers'])); }
        if (!empty($aud['groups'])) {
            $names = Database::select('SELECT name FROM push_groups WHERE id IN (' . implode(',', array_map('intval', $aud['groups'])) . ') ORDER BY name');
            $parts[] = 'groups: ' . implode(', ', array_column($names, 'name'));
        }
        return $parts === [] ? 'All subscribers' : implode(' · ', $parts);
    }

    // ------------------------------------------------------------------ records

    /**
     * Store a notification.
     * @param string $mode draft | now | schedule | approval
     * @param array{source?:string,article_id?:int,template_id?:int,dedupe_key?:string,created_by?:?int} $extra
     * @return int id (0 when the dedupe key already exists)
     */
    public static function create(array $spec, array $aud, string $mode, ?string $scheduledAt = null, array $extra = []): int
    {
        $status = self::statusFor($mode, $scheduledAt);
        $params = self::columns($spec, $aud) + [
            ':src' => $extra['source'] ?? 'manual', ':st' => $status, ':sch' => $status === 'scheduled' || ($status === 'pending_approval' && $scheduledAt) ? $scheduledAt : null,
            ':art' => $extra['article_id'] ?? null, ':tpl' => $extra['template_id'] ?? null, ':dk' => $extra['dedupe_key'] ?? null,
            ':by' => array_key_exists('created_by', $extra) ? $extra['created_by'] : (Auth::id() ?: null),
        ];
        try {
            $n = Database::execute(
            'INSERT INTO push_notifications (source, status, title, body, icon, badge, image, url, actions, options, audience, template_id, article_id, dedupe_key, scheduled_at, created_by, created_at, updated_at)
             VALUES (:src, :st, :t, :b, :ic, :bg, :im, :u, :a, :o, :aud, :tpl, :art, :dk, :sch, :by, NOW(), NOW())',
            $params
            );
        } catch (\PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return 0;                                          // the dedupe key exists: already created once
            }
            throw $e;
        }
        return $n === 1 ? (int) Database::pdo()->lastInsertId() : 0;
    }

    private static function statusFor(string $mode, ?string $at): string
    {
        return match ($mode) {
            'now' => 'queued',
            'schedule' => $at !== null && strtotime($at) > time() ? 'scheduled' : 'queued',
            'approval' => 'pending_approval',
            default => 'draft',
        };
    }

    private static function columns(array $spec, array $aud): array
    {
        $j = static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return [
            ':t' => $spec['title'], ':b' => $spec['body'], ':ic' => $spec['icon'] ?: null, ':bg' => $spec['badge'] ?: null, ':im' => $spec['image'] ?: null,
            ':u' => $spec['url'] ?: null, ':a' => $j($spec['actions']), ':o' => $j($spec['options']), ':aud' => $j($aud),
        ];
    }

    /** Edit a notification that has not started sending. */
    public static function update(int $id, array $spec, array $aud, string $mode, ?string $scheduledAt = null): bool
    {
        $status = self::statusFor($mode, $scheduledAt);
        $cur = self::find($id);
        if ($cur === null || !in_array($cur['status'], self::EDITABLE, true)) {
            return false;
        }
        return Database::execute(
            "UPDATE push_notifications SET title = :t, body = :b, icon = :ic, badge = :bg, image = :im, url = :u, actions = :a, options = :o, audience = :aud,
                    status = :st, scheduled_at = :sch, updated_at = NOW() WHERE id = :id AND status IN ('draft', 'pending_approval', 'scheduled')",
            self::columns($spec, $aud) + [':st' => $status, ':sch' => $status === 'scheduled' ? $scheduledAt : null, ':id' => $id]
        ) === 1;
    }

    public static function find(int $id): ?array
    {
        $r = Database::selectOne('SELECT n.*, u.name AS author FROM push_notifications n LEFT JOIN users u ON u.id = n.created_by WHERE n.id = :i', [':i' => $id]);
        return $r ? self::hydrate($r) : null;
    }

    public static function hydrate(array $r): array
    {
        $blank = Payload::blank();
        $r['id'] = (int) $r['id'];
        $r['actions'] = json_decode((string) ($r['actions'] ?? ''), true) ?: [];
        $r['options'] = array_merge($blank['options'], json_decode((string) ($r['options'] ?? ''), true) ?: []);
        $r['audience'] = self::audience(json_decode((string) ($r['audience'] ?? ''), true) ?: []);
        foreach (['icon', 'badge', 'image', 'url'] as $k) {
            $r[$k] = (string) ($r[$k] ?? '');
        }
        foreach (['total', 'delivered', 'failed', 'expired', 'shown', 'clicks'] as $k) {
            $r[$k] = (int) ($r[$k] ?? 0);
        }
        return $r;
    }

    public static function spec(array $n): array
    {
        return ['title' => $n['title'], 'body' => $n['body'], 'icon' => $n['icon'], 'badge' => $n['badge'], 'image' => $n['image'], 'url' => $n['url'], 'actions' => $n['actions'], 'options' => $n['options']];
    }

    public static function cancel(int $id): bool
    {
        $n = Database::execute("UPDATE push_notifications SET status = 'cancelled', locked_until = NULL, updated_at = NOW()
            WHERE id = :i AND status IN ('draft', 'pending_approval', 'scheduled', 'queued', 'sending')", [':i' => $id]);
        if ($n === 1) {
            Database::execute("UPDATE push_deliveries SET status = 'skipped' WHERE notification_id = :i AND status = 'pending'", [':i' => $id]);
            self::recount($id);
        }
        return $n === 1;
    }

    public static function approve(int $id): bool
    {
        return Database::execute(
            "UPDATE push_notifications SET status = IF(scheduled_at IS NOT NULL AND scheduled_at > NOW(), 'scheduled', 'queued'), approved_by = :u, updated_at = NOW()
              WHERE id = :i AND status = 'pending_approval'",
            [':i' => $id, ':u' => Auth::id() ?: null]
        ) === 1;
    }

    /** Send again to the subscriptions whose delivery failed for a temporary reason. */
    public static function retryFailed(int $id): int
    {
        $n = Database::execute(
            "UPDATE push_deliveries d JOIN push_subscriptions s ON s.id = d.subscription_id AND s.status = 'active'
                SET d.status = 'pending', d.attempts = 0, d.next_attempt_at = NULL, d.error = NULL
              WHERE d.notification_id = :i AND d.status = 'failed'",
            [':i' => $id]
        );
        if ($n > 0) {
            Database::execute("UPDATE push_notifications SET status = 'sending', updated_at = NOW() WHERE id = :i AND status IN ('partial', 'failed', 'sent')", [':i' => $id]);
        }
        return $n;
    }

    public static function duplicate(int $id): int
    {
        $n = self::find($id);
        if ($n === null) {
            return 0;
        }
        return self::create(self::spec($n), $n['audience'], 'draft', null, ['source' => 'manual', 'template_id' => $n['template_id'] ? (int) $n['template_id'] : null]);
    }

    public static function delete(int $id): bool
    {
        return Database::execute("DELETE FROM push_notifications WHERE id = :i AND status IN ('draft', 'cancelled')", [':i' => $id]) === 1;
    }

    /** Counters from the delivery rows (the only source of truth). */
    public static function recount(int $id): array
    {
        $c = Database::selectOne("SELECT COUNT(*) total, SUM(status = 'sent') delivered, SUM(status = 'failed') failed, SUM(status = 'expired') expired,
                SUM(status = 'pending') pending, SUM(shown_at IS NOT NULL) shown, SUM(clicked_at IS NOT NULL) clicks
              FROM push_deliveries WHERE notification_id = :i", [':i' => $id]) ?? [];
        $c = array_map('intval', $c);
        Database::execute('UPDATE push_notifications SET total = :t, delivered = :d, failed = :f, expired = :e, shown = :s, clicks = :c WHERE id = :i',
            [':t' => $c['total'], ':d' => $c['delivered'], ':f' => $c['failed'], ':e' => $c['expired'], ':s' => $c['shown'], ':c' => $c['clicks'], ':i' => $id]);
        return $c;
    }

    // ------------------------------------------------------------------ lists and analytics

    private static function where(array $f): array
    {
        $w = ["n.source <> 'test'"];
        $p = [];
        if (!empty($f['include_tests'])) { $w = ['1 = 1']; }
        if (isset(self::STATUSES[$f['status'] ?? ''])) { $w[] = 'n.status = :st'; $p[':st'] = $f['status']; }
        if (isset(self::SOURCES[$f['source'] ?? ''])) { $w[0] = '1 = 1'; $w[] = 'n.source = :src'; $p[':src'] = $f['source']; }
        if (!empty($f['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $f['from'])) { $w[] = 'COALESCE(n.sent_at, n.scheduled_at, n.created_at) >= :from'; $p[':from'] = $f['from'] . ' 00:00:00'; }
        if (!empty($f['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $f['to'])) { $w[] = 'COALESCE(n.sent_at, n.scheduled_at, n.created_at) <= :to'; $p[':to'] = $f['to'] . ' 23:59:59'; }
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') { $w[] = '(n.title LIKE :q OR n.body LIKE :q2)'; $p[':q'] = $p[':q2'] = '%' . addcslashes($q, '%_\\') . '%'; }
        return [implode(' AND ', $w), $p];
    }

    public static function count(array $f): int
    {
        [$w, $p] = self::where($f);
        return (int) Database::scalar("SELECT COUNT(*) FROM push_notifications n WHERE $w", $p);
    }

    public static function search(array $f, int $limit, int $offset): array
    {
        [$w, $p] = self::where($f);
        return array_map([self::class, 'hydrate'], Database::select(
            "SELECT n.*, u.name AS author FROM push_notifications n LEFT JOIN users u ON u.id = n.created_by WHERE $w
              ORDER BY COALESCE(n.sent_at, n.scheduled_at, n.created_at) DESC, n.id DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset), $p));
    }

    /** Totals over a filtered set. */
    public static function totals(array $f): array
    {
        [$w, $p] = self::where($f);
        $r = Database::selectOne("SELECT COUNT(*) notifications, SUM(n.status IN ('sent', 'partial')) sent, COALESCE(SUM(n.total), 0) recipients, COALESCE(SUM(n.delivered), 0) delivered,
                COALESCE(SUM(n.failed), 0) failed, COALESCE(SUM(n.expired), 0) expired, COALESCE(SUM(n.shown), 0) shown, COALESCE(SUM(n.clicks), 0) clicks
              FROM push_notifications n WHERE $w", $p) ?? [];
        return array_map('intval', $r);
    }

    /** Delivery outcome by push-service answer for one notification. */
    public static function breakdown(int $id): array
    {
        return Database::select('SELECT d.status, d.http_code, COUNT(*) n, MAX(d.error) error FROM push_deliveries d WHERE d.notification_id = :i GROUP BY d.status, d.http_code ORDER BY n DESC', [':i' => $id]);
    }

    /** By browser and device, for one notification. */
    public static function byAudience(int $id): array
    {
        return Database::select("SELECT s.browser, s.device, COUNT(*) total, SUM(d.status = 'sent') delivered, SUM(d.clicked_at IS NOT NULL) clicks
              FROM push_deliveries d JOIN push_subscriptions s ON s.id = d.subscription_id WHERE d.notification_id = :i GROUP BY s.browser, s.device ORDER BY total DESC", [':i' => $id]);
    }

    public static function pendingApproval(int $limit = 10): array
    {
        return array_map([self::class, 'hydrate'], Database::select("SELECT n.*, NULL AS author FROM push_notifications n WHERE n.status = 'pending_approval' ORDER BY n.created_at LIMIT " . max(1, $limit)));
    }

    // ------------------------------------------------------------------ articles

    /**
     * Create the automatic notification for a published article (once: dedupe key "article:<id>" and
     * articles.push_sent_at). $trigger: publish | schedule | approve. Returns the notification id or null.
     */
    public static function forArticle(int $articleId, string $trigger = 'publish'): ?int
    {
        if (!Config::enabled()) {
            return null;
        }
        Schema::ready();
        $a = Database::selectOne(
            "SELECT a.id, a.slug, a.title, a.subtitle, a.featured_image, a.is_breaking, a.status, a.published_at, a.push_sent_at, a.push_option, a.push_title, a.push_body,
                    c.name AS category_name, u.name AS author_name
               FROM articles a LEFT JOIN categories c ON c.id = a.category_id LEFT JOIN users u ON u.id = a.author_id WHERE a.id = :i",
            [':i' => $articleId]
        );
        if ($a === null || $a['status'] !== 'published' || $a['push_sent_at'] !== null) {
            return null;
        }
        $mode = Config::mode();
        $opt = (string) ($a['push_option'] ?? 'default');
        $breaking = (int) $a['is_breaking'] === 1;
        if ($opt === 'skip' || ($opt !== 'send' && ($mode === 'off' || ($mode === 'breaking' && !$breaking)))) {
            return null;
        }
        if (strtotime((string) $a['published_at']) > time() + 60) {                 // still in the future
            return null;
        }
        if ($opt !== 'send' && !$breaking && strtotime((string) $a['published_at']) < time() - 6 * 3600) {   // re-publishing an old story
            return null;
        }
        // claim the story first: two requests can never both create it
        if (Database::execute('UPDATE articles SET push_sent_at = NOW() WHERE id = :i AND push_sent_at IS NULL', [':i' => $articleId]) !== 1) {
            return null;
        }
        $kind = $breaking ? 'breaking' : ($trigger === 'schedule' ? 'scheduled' : 'article');
        $tpl = Templates::forKind($kind) ?? Templates::forKind('article');
        $spec = $tpl ? Templates::spec($tpl) : array_merge(Payload::blank(), ['title' => '{category_name}', 'body' => '{article_title}', 'url' => '{article_url}']);
        if (trim((string) $a['push_title']) !== '') { $spec['title'] = (string) $a['push_title']; }
        if (trim((string) $a['push_body']) !== '') { $spec['body'] = (string) $a['push_body']; }
        if (!Config::bool('push_article_image') && $spec['image'] === '{article_image}') { $spec['image'] = ''; }
        $spec = Payload::render($spec, Payload::articleContext($a));
        if ($spec['title'] === '') { $spec['title'] = site_name(); }
        if ($spec['body'] === '') { $spec['body'] = (string) $a['title']; }
        if ($spec['url'] === '') { $spec['url'] = article_url((string) $a['slug']); }
        if ($spec['options']['tag'] === '' || $spec['options']['tag'] === 'breaking') {
            $spec['options']['tag'] = ($breaking ? 'breaking-' : 'story-') . $articleId;
        }
        $id = self::create($spec, self::audience([]), Config::bool('push_require_approval') ? 'approval' : 'now', null,
            ['source' => 'article', 'article_id' => $articleId, 'template_id' => $tpl['id'] ?? null, 'dedupe_key' => 'article:' . $articleId, 'created_by' => Auth::id() ?: null]);
        if ($id > 0 && !Config::bool('push_require_approval')) {
            Sender::kick();
        }
        return $id ?: null;
    }

    /** The notification of an article, if any (for the editor). */
    public static function ofArticle(int $articleId): ?array
    {
        $r = Database::selectOne('SELECT n.*, NULL AS author FROM push_notifications n WHERE n.article_id = :a AND n.source <> \'live\' ORDER BY n.id DESC LIMIT 1', [':a' => $articleId]);
        return $r ? self::hydrate($r) : null;
    }

    /** Delete old history and delivery logs (Settings → retention). Called once a day from cron. */
    public static function cleanup(): array
    {
        $logs = Config::int('push_retention_logs', 7, 3650);
        $subs = Config::int('push_retention_subs', 7, 3650);
        $notes = Config::int('push_retention_notifications', 30, 3650);
        $out = [];
        $out['deliveries'] = Database::execute('DELETE FROM push_deliveries WHERE created_at < NOW() - INTERVAL ' . $logs . ' DAY LIMIT 50000');
        $out['notifications'] = Database::execute("DELETE FROM push_notifications WHERE created_at < NOW() - INTERVAL $notes DAY AND status IN ('sent', 'partial', 'failed', 'cancelled', 'draft') LIMIT 5000");
        $out['subscriptions'] = Database::execute("DELETE FROM push_subscriptions WHERE status IN ('unsubscribed', 'expired', 'invalid')
              AND COALESCE(unsubscribed_at, last_sent_at, created_at) < NOW() - INTERVAL $subs DAY LIMIT 50000");
        return $out;
    }
}
