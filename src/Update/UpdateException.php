<?php

declare(strict_types=1);

namespace App\Update;

/** An update stopped for a reason shown to the administrator (no paths, credentials or stack traces in the message). */
final class UpdateException extends \RuntimeException
{
}
