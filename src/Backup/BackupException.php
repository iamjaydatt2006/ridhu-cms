<?php

declare(strict_types=1);

namespace App\Backup;

/** A backup or restore error whose message is safe to show to an administrator (no paths, no credentials). */
final class BackupException extends \RuntimeException
{
}
