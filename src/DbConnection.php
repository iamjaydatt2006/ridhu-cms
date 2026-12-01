<?php

declare(strict_types=1);

namespace App;

/**
 * The PDO connection the CMS uses (App\Database opens it). The same as PDO, with one addition: every statement that
 * changes data, whether it goes through App\Database or through the raw handle (Database::pdo(), used by the modules
 * that run their own transactions), is reported to Database::afterWrite(). That is the single place where the page cache
 * learns that content changed, so no module can forget to invalidate it.
 */
class DbConnection extends \PDO
{
    #[\ReturnTypeWillChange]
    public function exec(string $statement): int|false
    {
        $n = parent::exec($statement);
        Database::afterWrite($statement);
        return $n;
    }
}
