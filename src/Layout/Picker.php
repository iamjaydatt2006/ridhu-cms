<?php

declare(strict_types=1);

namespace App\Layout;

/**
 * Hands out a page's stories to its sections so that no story is shown twice, and fills side-by-side columns to
 * about the same height (App\Layout\Fit) rather than to a fixed count.
 *
 * One Picker per page: every section takes its stories from it in the order the page is read (top band, category
 * blocks, side widgets), so the first section to show a story keeps it and later ones get the next eligible story.
 * It never makes up stories: with fewer stories than room, sections are simply shorter (or left out by the caller).
 */
final class Picker
{
    /** @var array<int,true> ids already on the page */
    private array $seen = [];

    /** Mark stories as shown (for example the stories of the main list of an archive page). */
    public function mark(array $articles): void
    {
        foreach ($articles as $a) {
            $this->seen[(int) $a['id']] = true;
        }
    }

    public function seen(int $id): bool
    {
        return isset($this->seen[$id]);
    }

    /** Stories of $candidates not shown yet, in their order, at most $max; they are marked as shown. */
    public function take(array $candidates, int $max = PHP_INT_MAX): array
    {
        $out = [];
        foreach ($candidates as $a) {
            if (count($out) >= $max) {
                break;
            }
            $id = (int) ($a['id'] ?? 0);
            if ($id <= 0 || isset($this->seen[$id])) {
                continue;
            }
            $this->seen[$id] = true;
            $out[] = $a;
        }
        return $out;
    }

    /** Stories of $candidates not shown yet, without marking them (to look ahead). */
    public function available(array $candidates): array
    {
        return array_values(array_filter($candidates, fn (array $a): bool => (int) ($a['id'] ?? 0) > 0 && !isset($this->seen[(int) $a['id']])));
    }

    /**
     * Take stories while they fit into $budget px. $height(story, index) is the estimated height of one item. A story
     * is still taken when at least half of it fits, so a column ends within half an item of its neighbour instead of
     * up to one item short. At most $max items; the stories are marked as shown.
     *
     * @param callable(array,int):float $height
     */
    public function fill(array $candidates, float $budget, callable $height, int $max = PHP_INT_MAX): array
    {
        $out = $this->fit($candidates, $budget, $height, $max);
        $this->mark($out);
        return $out;
    }

    /** As fill(), without marking the stories (the caller decides whether to use them). */
    public function fit(array $candidates, float $budget, callable $height, int $max = PHP_INT_MAX): array
    {
        $out = [];
        $used = 0.0;
        foreach ($this->available($candidates) as $a) {
            if (count($out) >= $max) {
                break;
            }
            $h = $height($a, count($out));
            if ($used + $h / 2 > $budget) {
                break;
            }
            $used += $h;
            $out[] = $a;
        }
        return $out;
    }

    /** Estimated height of a list of items. @param callable(array,int):float $height */
    public static function height(array $items, callable $height): float
    {
        $sum = 0.0;
        foreach (array_values($items) as $i => $a) {
            $sum += $height($a, $i);
        }
        return $sum;
    }
}
