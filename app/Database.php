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
        // Tests and experiments must never touch the real database: refuse outright.
        if (getenv('CM_TESTING') === '1' && $path !== ':memory:'
            && realpath(dirname($path)) === realpath(CM_ROOT . '/storage')) {
            throw new \RuntimeException('Refusing to open the real database while CM_TESTING=1: ' . $path);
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
        $ext = $driver === 'sqlite' ? 'sqlite' : 'mysql';
        if (!self::tableExists($pdo, 'users')) {
            self::runFile($pdo, CM_ROOT . "/database/schema.{$ext}.sql");
        }

        // Versioned upgrades: database/migrations/NNN_name.{sqlite,mysql}.sql, applied once each.
        if (!self::tableExists($pdo, 'cm_meta')) {
            $pdo->exec($driver === 'sqlite'
                ? 'CREATE TABLE cm_meta (meta_key TEXT PRIMARY KEY, meta_value TEXT)'
                : 'CREATE TABLE cm_meta (meta_key VARCHAR(64) PRIMARY KEY, meta_value TEXT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }
        $stmt = $pdo->query("SELECT meta_value FROM cm_meta WHERE meta_key = 'schema_version'");
        $current = (int) ($stmt->fetchColumn() ?: 1);
        foreach (glob(CM_ROOT . "/database/migrations/*.{$ext}.sql") ?: [] as $file) {
            $version = (int) basename($file);
            if ($version <= $current) {
                continue;
            }
            self::runFile($pdo, $file);
            $pdo->prepare('DELETE FROM cm_meta WHERE meta_key = ?')->execute(['schema_version']);
            $pdo->prepare('INSERT INTO cm_meta (meta_key, meta_value) VALUES (?, ?)')->execute(['schema_version', (string) $version]);
            $current = $version;
        }
    }

    private static function tableExists(PDO $pdo, string $table): bool
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name = ?");
        } else {
            $stmt = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        }
        $stmt->execute([$table]);
        return (bool) $stmt->fetchColumn();
    }

    private static function runFile(PDO $pdo, string $file): void
    {
        $sql = (string) file_get_contents($file);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            if (!str_starts_with($statement, '--') || str_contains($statement, "\n")) {
                $pdo->exec($statement);
            }
        }
    }

    /** "INSERT OR IGNORE" on SQLite, "INSERT IGNORE" on MySQL. */
    public static function insertIgnore(): string
    {
        return self::driver() === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
    }

    /** Current timestamp in a format both drivers store and sort correctly. */
    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
