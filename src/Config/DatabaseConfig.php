<?php

declare(strict_types=1);

namespace App\Config;

final readonly class DatabaseConfig
{
    public function __construct(
        public string $host,
        public int $port,
        public string $name,
        public string $user,
        public string $password,
    ) {
    }

    public static function fromEnv(): self
    {
        $host = self::env('DB_HOST', '127.0.0.1');
        $portRaw = self::env('DB_PORT', '5432');
        $name = self::env('DB_NAME', 'sync');
        $user = self::env('DB_USER', 'sync');
        $password = self::env('DB_PASSWORD', '');

        $port = filter_var($portRaw, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        if ($port === false) {
            throw new \InvalidArgumentException('Invalid DB_PORT configuration.');
        }

        return new self(
            host: $host,
            port: $port,
            name: $name,
            user: $user,
            password: $password,
        );
    }

    public function dsn(): string
    {
        return sprintf(
            'pgsql:host=%s;port=%d;dbname=%s',
            $this->host,
            $this->port,
            $this->name,
        );
    }

    private static function env(string $key, string $default): string
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            return $default;
        }
        return $value;
    }
}
