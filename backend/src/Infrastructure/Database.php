<?php

declare(strict_types=1);

namespace MyFunList\Infrastructure;

use MyFunList\Config;
use PDO;
use PDOException;

final class Database
{
    public function check(): void
    {
        try {
            $this->connect()->query('SELECT 1');
        } catch (PDOException $exception) {
            throw new DatabaseUnavailable(previous: $exception);
        }
    }

    public function connect(?int $timeoutSeconds = null): PDO
    {
        $config = Config::database();
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $config['host'],
            $config['port'],
            $config['database'],
        );

        try {
            $connection = new PDO($dsn, $config['username'], $config['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ] + ($timeoutSeconds === null ? [] : [PDO::ATTR_TIMEOUT => $timeoutSeconds]));
            $connection->exec("SET SESSION time_zone = '+00:00', collation_connection = 'utf8mb4_unicode_ci'");

            return $connection;
        } catch (PDOException $exception) {
            throw new DatabaseUnavailable(previous: $exception);
        }
    }
}
