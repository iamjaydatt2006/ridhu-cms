<?php

declare(strict_types=1);

namespace App\Bulk;

/** A record was left unchanged on purpose (the action does not apply to it); the message says why. */
final class Skip extends \RuntimeException
{
}
