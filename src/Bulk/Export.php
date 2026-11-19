<?php

declare(strict_types=1);

namespace App\Bulk;

use App\SeoLog;

/**
 * CSV export of a selection, streamed in batches (constant memory for any size). Only records the user may see are
 * exported (Resource::load applies the same visibility rules as the list). Cells that a spreadsheet would read as a
 * formula (=, +, -, @, tab, CR) are prefixed with an apostrophe.
 */
final class Export
{
    public static function stream(Resource $r, array $selection): never
    {
        $ids = Jobs::resolve($r, $selection);
        [, $many] = $r->nouns();
        $name = $r->key() . '-' . date('Y-m-d-His') . '.csv';
        @set_time_limit(0);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'wb');
        fwrite($out, "\xEF\xBB\xBF");                          // UTF-8 BOM: spreadsheet programs read accents and Hindi correctly
        fputcsv($out, $r->exportColumns(), ',', '"', '');
        $n = 0;
        foreach (array_chunk($ids, 200) as $chunk) {
            $rows = $r->load($chunk);
            foreach ($chunk as $id) {
                if (!isset($rows[$id])) { continue; }
                fputcsv($out, array_map([self::class, 'cell'], $r->exportRow($rows[$id])), ',', '"', '');
                $n++;
            }
            flush();
        }
        fclose($out);
        SeoLog::add('info', 'bulk', 'Exported ' . number_format($n) . ' ' . $many . ' (CSV)', ['resource' => $r->key(), 'by' => \App\Auth::id()]);
        exit;
    }

    public static function cell(mixed $v): string
    {
        $s = $v === null ? '' : (string) $v;
        return $s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true) && !preg_match('/^-?\d+(\.\d+)?$/', $s) ? "'" . $s : $s;
    }
}
