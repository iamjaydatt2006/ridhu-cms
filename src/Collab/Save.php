<?php

declare(strict_types=1);

namespace App\Collab;

use App\Database;

/**
 * Optimistic concurrency for the article editor.
 *
 * The editor form carries base_version = the version the person loaded. On save (inside a transaction, with the
 * story row locked FOR UPDATE):
 *   base == current            the save is written as the next version
 *   base <  current            someone saved in between: three-way merge (Merge::article) of base, the submitted
 *                              form and the current version. Clean → the merged result is written (kind 'merge').
 *                              Conflict → nothing is written; the submission is kept as a 'conflict' revision and
 *                              the person resolves it field by field / paragraph by paragraph.
 * A stale save therefore never replaces a newer version.
 */
final class Save
{
    /** Stand-in for an unknown base (no snapshot of that version): every difference becomes a decision. */
    private const UNKNOWN = "\u{0}unknown-base\u{0}";

    /**
     * @param array<string,string> $mine Revisions::fromForm()
     * @param array<string,string> $current Revisions::snapshot() of the locked row
     * @return array{status:string,merged?:array<string,string>,state?:array<string,mixed>}
     *         status = ok | merged | conflict
     */
    public static function check(int $id, int $baseVersion, int $currentVersion, array $mine, array $current): array
    {
        if ($baseVersion === $currentVersion) {
            return ['status' => 'ok'];
        }
        $base = $baseVersion > 0 && $baseVersion < $currentVersion ? Revisions::atVersion($id, $baseVersion) : null;
        if ($base === null) {
            $base = array_fill_keys(array_keys(Revisions::FIELDS), self::UNKNOWN);
            $base['content'] = '';     // text: one decision between both whole versions
        }
        $r = Merge::article(self::unAuto($base), self::unAuto($mine), self::unAuto($current));
        if ($r['clean']) {
            return ['status' => 'merged', 'merged' => $r['merged']];
        }
        // the unknown base must never be shown to people as a value
        foreach ($r['state']['fields'] as &$c) {
            if ($c['base'] === self::UNKNOWN) {
                $c['base'] = '';
            }
        }
        unset($c);
        return ['status' => 'conflict', 'state' => $r['state']];
    }

    /**
     * Values the CMS fills in by itself (summary from the text on save; SEO title, description and image caption
     * from the headline in the editor) are not anybody's edit: they compare as empty, so a person who typed a real
     * value never "conflicts" with a generated one. Empty fields are generated again on save / at render time.
     * @param array<string,string> $s
     * @return array<string,string>
     */
    public static function unAuto(array $s): array
    {
        $content = (string) ($s['content'] ?? '');
        $plain = [trim((string) preg_replace('/\s+/', ' ', strip_tags($content))),
                  trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8')))];
        $autoSub = array_map(static fn (string $p): string => text_trim_words($p, 200), $plain);
        $title = (string) ($s['title'] ?? '');
        if (($s['subtitle'] ?? '') !== '' && in_array($s['subtitle'], $autoSub, true)) {
            $s['subtitle'] = '';
        }
        if (($s['meta_title'] ?? '') !== '' && $title !== '' && $s['meta_title'] === text_trim_words($title, 60)) {
            $s['meta_title'] = '';
        }
        if (($s['image_caption'] ?? '') !== '' && $title !== '' && $s['image_caption'] === text_trim_words($title, 150)) {
            $s['image_caption'] = '';
        }
        $descs = array_map(static fn (string $x): string => text_trim_words($x !== '' ? $x : $title, 155), $autoSub);
        if (($s['meta_desc'] ?? '') !== '' && in_array($s['meta_desc'], $descs, true)) {
            $s['meta_desc'] = '';
        }
        return $s;
    }

    /**
     * Turn a tracked state back into the editor's values.
     * @param array<string,string> $snap
     * @param array<string,mixed> $form current form (keeps untracked keys such as status and reading time)
     * @return array{form:array<string,mixed>,extraCats:list<int>,credits:list<array{user_id:int,role:string}>,primary:int,adsOff:bool,kit:array<string,mixed>,kitCor:list<array<string,mixed>>}
     */
    public static function toForm(array $snap, array $form): array
    {
        foreach (Revisions::MERGE_FIELDS as $f) {
            if (!in_array($f, ['categories', 'authors', 'ads_off', 'kit'], true) && array_key_exists($f, $snap)) {
                $form[$f] = $f === 'category_id' || $f === 'author_id' ? (int) $snap[$f] : (string) $snap[$f];
            }
        }
        foreach (['is_breaking', 'is_featured', 'is_trending'] as $f) {
            $form[$f] = (int) ($form[$f] ?? 0);
        }
        if (($form['schema_type'] ?? '') === '') {
            $form['schema_type'] = 'NewsArticle';
        }
        [$kit, $kitCor] = Revisions::kitFromCanonical((string) ($snap['kit'] ?? ''));
        return [
            'form' => $form,
            'extraCats' => array_values(array_filter(array_map('intval', explode(',', (string) ($snap['categories'] ?? ''))))),
            'credits' => Credits::parseCanonical((string) ($snap['authors'] ?? '')),
            'primary' => (int) ($snap['author_id'] ?? 0),
            'adsOff' => ($snap['ads_off'] ?? '0') === '1',
            'kit' => $kit,
            'kitCor' => $kitCor,
        ];
    }

    /** Who saved the current version and when (conflict notices). @return array{name:string,at:string,version:int} */
    public static function lastSaver(int $id): array
    {
        $r = Revisions::latest($id);
        return ['name' => (string) ($r['user_name'] ?? '') ?: 'someone', 'at' => (string) ($r['created_at'] ?? ''), 'version' => (int) ($r['version'] ?? Revisions::version($id))];
    }

    /** Tell the team a story was updated (at most once per 30 minutes per person and story). */
    public static function announce(int $id, string $title, int $version, string $kind): void
    {
        $me = (string) (\App\Auth::user()['name'] ?? 'A colleague');
        Notify::send(Access::teamIds($id), 'updated', $id, $me . ($kind === 'merge' ? ' saved changes (merged with yours) to ' : ' updated ') . '“' . mb_strimwidth($title, 0, 90, '…') . '”',
            'Version ' . $version . '.', Notify::editUrl($id), 'updated:' . $id . ':' . intdiv(time(), 1800));
    }

    /** Record the creation of a story as its first version. */
    public static function created(int $id): void
    {
        $snap = Revisions::snapshot($id);
        $changed = array_values(array_filter(array_keys($snap), static fn (string $f): bool => $snap[$f] !== '' && $snap[$f] !== '0' && $f !== 'status'));
        $uid = \App\Auth::id() ?: null;
        Database::execute(
            "INSERT INTO article_revisions (article_id, version, kind, user_id, user_name, note, changed_fields, words_added, snapshot, created_at)
             VALUES (:a, :v, 'save', :u, :n, 'Created', :cf, :wa, :s, NOW())",
            [':a' => $id, ':v' => Revisions::version($id), ':u' => $uid, ':n' => (string) (\App\Auth::user()['name'] ?? ''),
             ':cf' => mb_substr(implode(',', $changed), 0, 600), ':wa' => text_word_count(Merge::text((string) ($snap['content'] ?? ''))),
             ':s' => (string) json_encode($snap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)]
        );
        $rid = Database::lastInsertId();
        foreach ($changed as $f) {
            Database::execute('INSERT INTO article_revision_fields (revision_id, field, old_value, new_value) VALUES (:r, :f, \'\', :nv)', [':r' => $rid, ':f' => $f, ':nv' => (string) $snap[$f]]);
        }
    }
}
