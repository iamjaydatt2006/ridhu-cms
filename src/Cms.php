<?php

declare(strict_types=1);

namespace App;

/** The CMS product itself (not the website it runs): version and file-format versions. */
final class Cms
{
    /** Semantic version of the code. Backups record it; a backup from a newer version is not restored. */
    public const VERSION = '1.2.0';

    /** Product id written into backups (independent of the white-label name, config cms.name). */
    public const PRODUCT = 'ridhu-cms';
}
