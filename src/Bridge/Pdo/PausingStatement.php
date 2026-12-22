<?php

declare(strict_types=1);

namespace Ordeal\Bridge\Pdo;

use Ordeal\Support\SqlPause;
use PDOStatement;

/**
 * Pauses after each execute() of a prepared statement. Created by PausingPdo.
 *
 * @internal
 */
final class PausingStatement extends PDOStatement
{
    protected function __construct()
    {
    }

    public function execute(?array $params = null): bool
    {
        SqlPause::beforeQuery();
        $result = parent::execute($params);
        SqlPause::afterQuery($this->queryString, $params ?? []);

        return $result;
    }
}
