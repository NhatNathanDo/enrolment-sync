<?php

declare(strict_types=1);

namespace App\Database;

use App\Config\DatabaseConfig;
use PDO;

final class Connection
{
    public static function create(DatabaseConfig $config): PDO
    {
        // TODO(security): For production deployments, enforce sslmode=verify-full (mTLS)
        // and use a least-privilege database role rather than a shared local dev user.
        // PDO::connect() in PHP 8.4 returns a driver-specific Pdo\Pgsql subclass
        // exposing native PostgreSQL COPY support (copyFromArray / copyFromFile).
        $pdo = PDO::connect(
            $config->dsn(),
            $config->user,
            $config->password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        );

        $pdo->exec("SET TIME ZONE 'UTC'");

        return $pdo;
    }
}
