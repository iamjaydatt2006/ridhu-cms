<?php

declare(strict_types=1);

namespace App;

/**
 * Advertisements — served from the `advertisements` table by placement.
 */
final class Ads
{
    /** One active, date-valid ad for a placement (random pick if several). */
    public static function forPlacement(string $placement): ?array
    {
        return Database::selectOne(
            "SELECT id, title, image, html_code, target_url
               FROM advertisements
              WHERE placement = :p
                AND is_active = 1
                AND (start_date IS NULL OR start_date <= CURDATE())
                AND (end_date   IS NULL OR end_date   >= CURDATE())
           ORDER BY RAND()
              LIMIT 1",
            [':p' => $placement]
        );
    }

    /** ALL active, date-valid ads for a placement (for the rotating slider). */
    public static function allForPlacement(string $placement): array
    {
        return Database::select(
            "SELECT id, title, image, html_code, target_url
               FROM advertisements
              WHERE placement = :p
                AND is_active = 1
                AND (start_date IS NULL OR start_date <= CURDATE())
                AND (end_date   IS NULL OR end_date   >= CURDATE())
           ORDER BY id DESC",
            [':p' => $placement]
        );
    }

    /** Allowed placements (matches the table's enum). */
    public static function placements(): array
    {
        return ['header_leaderboard', 'below_hero', 'home_mid_1', 'home_mid_2', 'home_mid_3', 'home_box_1', 'home_box_2', 'home_box_3', 'showbiz_side', 'sidebar_300x250', 'sidebar_300x600', 'in_article', 'footer', 'sticky_mobile'];
    }

    /* ===================== Admin CRUD ===================== */

    public static function all(): array
    {
        return Database::select(
            "SELECT id, title, placement, image, target_url, is_active, impressions, clicks
               FROM advertisements ORDER BY placement ASC, id DESC"
        );
    }

    public static function find(int $id): ?array
    {
        return Database::selectOne('SELECT * FROM advertisements WHERE id = :id', [':id' => $id]);
    }

    public static function create(array $d): int
    {
        Database::execute(
            "INSERT INTO advertisements (title, placement, image, target_url, is_active, created_at)
             VALUES (:t, :p, :img, :url, :a, NOW())",
            [':t' => $d['title'], ':p' => $d['placement'], ':img' => $d['image'] ?? '', ':url' => $d['target_url'] ?? '', ':a' => (int) ($d['is_active'] ?? 1)]
        );
        return Database::lastInsertId();
    }

    public static function update(int $id, array $d): void
    {
        Database::execute(
            "UPDATE advertisements SET title = :t, placement = :p, image = :img, target_url = :url, is_active = :a WHERE id = :id",
            [':t' => $d['title'], ':p' => $d['placement'], ':img' => $d['image'] ?? '', ':url' => $d['target_url'] ?? '', ':a' => (int) ($d['is_active'] ?? 1), ':id' => $id]
        );
    }

    public static function delete(int $id): void
    {
        Database::execute('DELETE FROM advertisements WHERE id = :id', [':id' => $id]);
    }
}
