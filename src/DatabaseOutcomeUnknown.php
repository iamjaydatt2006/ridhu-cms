<?php

declare(strict_types=1);

namespace App;

/**
 * A write was sent and the connection was lost before the answer arrived: the server may have committed it or not.
 * It is never repeated automatically. Code that can tell (an idempotency key, a unique key, a query for the row)
 * verifies and decides; everything else reports the failure instead of storing a change twice or losing it silently.
 * Extends PDOException so existing "catch (PDOException)" handlers keep working.
 */
final class DatabaseOutcomeUnknown extends \PDOException
{
}
