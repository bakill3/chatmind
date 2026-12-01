<?php
declare(strict_types=1);

namespace ChatMind;

use PDO;

/**
 * PDO factory with zero-config SQLite by default and optional MySQL/MariaDB.
 * The schema is created automatically on first connection.
 */
final class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            self::$pdo = self::connect();
            self::migrate(self::$pdo);
        }
        return self::$pdo;
    }

    /** Swap the connection (used by tests with an in-memory database). */
    public static function use(PDO $pdo): void
    {
        self::$pdo = $pdo;
        self::migrate($pdo);
    }

    public static function driver(): string
    {
        return self::pdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    private static function connect(): PDO
    {
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        if (Config::get('DB_DRIVER') === 'mysql') {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                Config::get('DB_HOST'),
                Config::int('DB_PORT', 3306),
                Config::get('DB_NAME')
            );
            return new PDO($dsn, (string) Config::get('DB_USER'), (string) Config::get('DB_PASS'), $options);
        }

        $path = (string) Config::get('DB_PATH');
        if ($path !== ':memory:' && !preg_match('#^([A-Za-z]:)?[\\\\/]#', $path)) {
            $path = CM_ROOT . '/' . $path;
        }
        if ($path !== ':memory:' && !is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        $pdo = new PDO('sqlite:' . $path, null, null, $options);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        return $pdo;
    }

    private static function migrate(PDO $pdo): void
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $exists = $driver === 'sqlite'
            ? (bool) $pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn()
            : (bool) $pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
        if ($exists) {
            return;
        }
        $sql = file_get_contents(CM_ROOT . '/database/schema.' . ($driver === 'sqlite' ? 'sqlite' : 'mysql') . '.sql');
        foreach (array_filter(array_map('trim', explode(';', (string) $sql))) as $statement) {
            if (!str_starts_with($statement, '--') || str_contains($statement, "\n")) {
                $pdo->exec($statement);
            }
        }
    }

    /** Current timestamp in a format both drivers store and sort correctly. */
    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
