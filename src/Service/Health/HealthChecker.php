<?php

namespace App\Service\Health;

use Doctrine\DBAL\Connection;

/** Session 4, point B7 : la base répond-elle ? (requête minimale, délai court). */
class HealthChecker
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function databaseOk(): bool
    {
        try {
            return 1 === (int) $this->connection->fetchOne('SELECT 1');
        } catch (\Throwable) {
            return false;
        }
    }
}
