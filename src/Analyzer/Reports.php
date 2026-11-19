<?php

declare(strict_types=1);

namespace App\Analyzer;

use App\Database;

/** Saved analyzer reports (table seo_reports): scores and check results only, never a copy of the page. */
final class Reports
{
    public static function save(array $r, ?int $userId): int
    {
        $checks = array_map(static fn ($c) => ['id' => $c['id'], 'cat' => $c['cat'], 'title' => $c['title'], 'status' => $c['status'], 'priority' => $c['priority'],
                                               'found' => $c['found'], 'fix' => $c['fix']], $r['checks']);
        Database::execute('INSERT INTO seo_reports (kind, target, article_id, keyword, score, ai_score, categories, counts, issues, version, user_id, created_at)
                           VALUES (:k, :t, :a, :kw, :s, :ai, :c, :n, :i, :v, :u, NOW())', [
            ':k' => mb_substr((string) $r['kind'], 0, 10), ':t' => mb_substr((string) $r['target'], 0, 500), ':a' => $r['article_id'] ?: null,
            ':kw' => mb_substr((string) $r['keyword'], 0, 160) ?: null, ':s' => $r['score'], ':ai' => $r['ai_score'],
            ':c' => json_encode(array_map(static fn ($c) => ['score' => $c['score'], 'pass' => $c['pass'], 'warn' => $c['warn'], 'fail' => $c['fail'], 'na' => $c['na']], $r['categories'])),
            ':n' => json_encode($r['counts']), ':i' => json_encode($checks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ':v' => (string) $r['version'], ':u' => $userId,
        ]);
        return Database::lastInsertId();
    }

    public static function find(int $id): ?array
    {
        $r = Database::selectOne('SELECT r.*, u.name AS user_name FROM seo_reports r LEFT JOIN users u ON u.id = r.user_id WHERE r.id = :id', [':id' => $id]);
        if ($r === null) {
            return null;
        }
        $r['categories'] = json_decode((string) $r['categories'], true) ?: [];
        $r['counts'] = json_decode((string) $r['counts'], true) ?: [];
        $r['issues'] = json_decode((string) $r['issues'], true) ?: [];
        return $r;
    }

    /** @return array{0:list<array>,1:int} */
    public static function page(string $q, int $limit, int $offset): array
    {
        $w = $q !== '' ? 'WHERE r.target LIKE :q OR r.keyword LIKE :q2' : '';
        $p = $q !== '' ? [':q' => '%' . addcslashes($q, '%_\\') . '%', ':q2' => '%' . addcslashes($q, '%_\\') . '%'] : [];
        return [Database::select("SELECT r.id, r.kind, r.target, r.article_id, r.keyword, r.score, r.ai_score, r.counts, r.version, r.created_at, u.name AS user_name
                                    FROM seo_reports r LEFT JOIN users u ON u.id = r.user_id $w ORDER BY r.id DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset), $p),
                (int) Database::scalar("SELECT COUNT(*) FROM seo_reports r $w", $p)];
    }

    /** Earlier reports of the same page or article (score history). */
    public static function history(array $r, int $limit = 20): array
    {
        return $r['article_id']
            ? Database::select('SELECT id, score, ai_score, created_at, kind FROM seo_reports WHERE article_id = :a ORDER BY id DESC LIMIT ' . $limit, [':a' => (int) $r['article_id']])
            : Database::select('SELECT id, score, ai_score, created_at, kind FROM seo_reports WHERE target = :t ORDER BY id DESC LIMIT ' . $limit, [':t' => (string) $r['target']]);
    }

    /** What changed between two reports: checks fixed, new problems, changed findings. */
    public static function compare(array $old, array $new): array
    {
        $o = [];
        foreach ($old['issues'] as $c) { $o[$c['id']] = $c; }
        $fixed = $worse = $same = [];
        foreach ($new['issues'] as $c) {
            $prev = $o[$c['id']]['status'] ?? null;
            $rank = ['pass' => 0, 'na' => 0, 'warn' => 1, 'fail' => 2];
            if ($prev === null || $prev === $c['status']) { if ($c['status'] !== 'pass' && $c['status'] !== 'na') { $same[] = $c; } continue; }
            if ($rank[$c['status']] < $rank[$prev]) { $fixed[] = $c + ['before' => $prev]; } else { $worse[] = $c + ['before' => $prev]; }
        }
        return ['fixed' => $fixed, 'worse' => $worse, 'open' => $same, 'delta' => ($new['score'] ?? 0) - ($old['score'] ?? 0)];
    }

    public static function delete(int $id): void
    {
        Database::execute('DELETE FROM seo_reports WHERE id = :id', [':id' => $id]);
    }

    /** Plain PDF of a report (A4, built-in Helvetica; characters outside Windows-1252 are transliterated). */
    public static function pdf(array $r): string
    {
        $lines = [];
        $add = static function (string $t, int $size = 10, bool $bold = false) use (&$lines): void { $lines[] = [$t, $size, $bold]; };
        $add('SEO and AI readiness report', 18, true);
        $add((string) $r['target'], 10);
        $add('Analysed ' . $r['created_at'] . ($r['user_name'] ? ' by ' . $r['user_name'] : '') . ' - analyzer ' . $r['version'] . ($r['keyword'] ? ' - keyword: ' . $r['keyword'] : ''), 9);
        $add('', 6);
        $add('Overall score: ' . ($r['score'] ?? 'n/a') . ' / 100     AI readiness: ' . ($r['ai_score'] ?? 'n/a') . ' / 100', 13, true);
        $c = $r['counts'];
        $add('Passed ' . ($c['pass'] ?? 0) . ' - warnings ' . ($c['warn'] ?? 0) . ' - failed ' . ($c['fail'] ?? 0) . ' - not applicable ' . ($c['na'] ?? 0), 10);
        $add('', 6);
        foreach (Check::CATEGORIES as $k => [$label, $weight]) {
            $x = $r['categories'][$k] ?? null;
            if ($x !== null) { $add(sprintf('%s (weight %d): %s', $label, $weight, $x['score'] === null ? 'n/a' : $x['score'] . '/100'), 10); }
        }
        foreach (['fail' => 'FAILED', 'warn' => 'WARNINGS', 'pass' => 'PASSED', 'na' => 'NOT APPLICABLE'] as $st => $h) {
            $list = array_values(array_filter($r['issues'], static fn ($i) => $i['status'] === $st));
            if ($list === []) { continue; }
            $add('', 6);
            $add($h . ' (' . count($list) . ')', 12, true);
            foreach ($list as $i) {
                $add('[' . strtoupper($st === 'na' ? 'N/A' : $st) . '] ' . $i['title'] . ($st !== 'pass' && $st !== 'na' ? ' - priority ' . $i['priority'] : ''), 10, true);
                $add($i['found'], 9);
                if ($i['fix'] !== '') { $add('Fix: ' . $i['fix'], 9); }
            }
        }
        // layout
        $pages = [];
        $y = 800;
        $page = '';
        $enc = static function (string $s): string {
            $s = (string) @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s);
            return str_replace(['\\', '(', ')', "\r"], ['\\\\', '\\(', '\\)', ''], $s);
        };
        foreach ($lines as [$t, $size, $bold]) {
            $max = (int) floor(515 / ($size * 0.5));
            $wrapped = $t === '' ? [''] : explode("\n", wordwrap($t, $max, "\n", true));
            foreach ($wrapped as $w) {
                if ($y < 50) { $pages[] = $page; $page = ''; $y = 800; }
                $page .= 'BT /' . ($bold ? 'F2' : 'F1') . ' ' . $size . ' Tf 40 ' . $y . ' Td (' . $enc($w) . ") Tj ET\n";
                $y -= (int) round($size * 1.35);
            }
        }
        $pages[] = $page;
        $objs = [];
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        $n = 5;
        $pageObjs = [];
        foreach ($pages as $content) {
            $pageObjs[] = [$n, $n + 1, $content];
            $kids[] = $n . ' 0 R';
            $n += 2;
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($pages) . ' >>';
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        foreach ($pageObjs as [$pn, $cn, $content]) {
            $objs[$pn] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . $cn . ' 0 R >>';
            $objs[$cn] = "<< /Length " . strlen($content) . " >>\nstream\n" . $content . "endstream";
        }
        ksort($objs);
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objs as $i => $o) {
            $offsets[$i] = strlen($pdf);
            $pdf .= $i . " 0 obj\n" . $o . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $off) { $pdf .= sprintf("%010d 00000 n \n", $off); }
        return $pdf . "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }
}
