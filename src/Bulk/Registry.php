<?php

declare(strict_types=1);

namespace App\Bulk;

/**
 * The sections with bulk actions. Media Library keeps its own bulk actions (database/admin/media-bulk.php: trash with
 * usage checks, folders, background processing jobs, ZIP download), which already cover that section.
 */
final class Registry
{
    private const MAP = [
        'articles'   => ArticleResource::class,
        'comments'   => CommentResource::class,
        'categories' => CategoryResource::class,
        'tags'       => TagResource::class,
        'users'      => UserResource::class,
        'ads'        => AdResource::class,
        'messages'   => MessageResource::class,
        'live_blogs' => LiveBlogResource::class,
    ];

    /** The resource, or null when unknown or not allowed for the signed-in user. */
    public static function get(string $key): ?Resource
    {
        $class = self::MAP[$key] ?? null;
        if ($class === null) {
            return null;
        }
        $r = new $class();
        return $r->allowed() ? $r : null;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::MAP);
    }
}
