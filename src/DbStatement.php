<?php

declare(strict_types=1);

namespace App;

/** Prepared statements of App\DbConnection: a statement that changes data reports itself after it ran (see DbConnection). */
class DbStatement extends \PDOStatement
{
    protected function __construct()
    {
    }

    public function execute(?array $params = null): bool
    {
        $ok = parent::execute($params);
        Database::afterWrite($this->queryString);
        return $ok;
    }
}
