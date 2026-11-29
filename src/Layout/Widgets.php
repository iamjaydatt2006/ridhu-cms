<?php

declare(strict_types=1);

namespace App\Layout;

use App\Articles;
use App\Cache;

/**
 * Editorial side widgets built from real stories: Most Read (views, last 7 days), Trending (stories marked trending),
 * Latest Updates, Popular (shares, comments, likes) and Editor's Picks (stories marked featured).
 *
 * build() fills a side column to about the height of the main column next to it (an estimate, App\Layout\Fit): widget
 * after widget, each with 3 to 8 stories that the page does not show yet (App\Layout\Picker). A widget with fewer than
 * three such stories is left out, so an empty or nearly empty widget never takes up room; with few stories on the site
 * the column is simply shorter. The candidate lists are read in one cached bundle (one set of queries a minute for all
 * pages; cleared with the homepage cache when a story changes, Cache::forgetHome()).
 */
final class Widgets
{
    public const MIN = 3;
    public const MAX = 8;

    /** key => [title, style (rank = numbered, list = headline + time)] in the order they are offered */
    public const ALL = [
        'most_read' => ['Most Read', 'rank'],
        'trending'  => ['Trending News', 'list'],
        'latest'    => ['Latest Updates', 'list'],
        'popular'   => ['Popular Articles', 'rank'],
        'picks'     => ["Editor's Picks", 'list'],
    ];

    /** @return array<string,list<array>> candidate stories per widget */
    public static function candidates(): array
    {
        return Cache::remember('home_data_widgets_v1', 60, static fn (): array => [
            'most_read' => Articles::mostRead(30),
            'trending'  => Articles::trending(20),
            'latest'    => Articles::latest(60),
            'popular'   => Articles::popular(20),
            'picks'     => Articles::featured(20),
        ]);
    }

    /**
     * Widgets for a side column about $budget px tall. The first widget with stories is always shown (with at least
     * three stories when there are), even next to a short main column.
     *
     * @param list<string>|null $keys widgets to offer, in order (null = all of ALL)
     * @return list<array{key:string,title:string,style:string,items:list<array>}>
     */
    public static function build(Picker $pick, float $budget, ?array $keys = null): array
    {
        $cands = self::candidates();
        $out = [];
        foreach ($keys ?? array_keys(self::ALL) as $key) {
            if (!isset(self::ALL[$key]) || empty($cands[$key])) {
                continue;
            }
            $line = self::ALL[$key][1] === 'rank' ? static fn (array $a): float => Fit::rankLine($a) : static fn (array $a): float => Fit::timeline($a);
            $room = $budget - Fit::WIDGET;
            if ($out === []) {
                $room = max($room, self::MIN * 90);        // the first widget is never cut below three stories
            }
            $items = $pick->fit($cands[$key], $room, $line, self::MAX);
            if (count($items) < self::MIN) {
                continue;                                  // too little left for this widget: try the next one
            }
            $pick->mark($items);
            $budget -= Fit::WIDGET + Picker::height($items, $line);
            $out[] = ['key' => $key, 'title' => self::ALL[$key][0], 'style' => self::ALL[$key][1], 'items' => $items];
            if ($budget < Fit::WIDGET + self::MIN * 70) {
                break;                                     // the column is full
            }
        }
        return $out;
    }
}
