<?php

declare(strict_types=1);

namespace App;

/**
 * The connection was not even tried: another request was refused by the database a moment ago and the cooldown is
 * running (see Database::open). Transient by definition.
 */
final class DatabaseCooldown extends \PDOException
{
}
