<?php

declare(strict_types=1);

namespace App\Jobs\Social;

/** Registry of platform connectors. A site adds its connectors at boot (for example in config/config.local.php or a plugin file). */
final class Platforms
{
    /** @var array<string,Platform> */
    private static array $all = [];

    public static function register(Platform $p): void
    {
        self::$all[strtolower($p->name())] = $p;
    }

    public static function get(string $name): ?Platform
    {
        return self::$all[strtolower($name)] ?? null;
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::$all);
    }

    public static function reset(): void
    {
        self::$all = [];
    }
}
