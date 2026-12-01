<?php
declare(strict_types=1);

namespace ChatMind;

/**
 * Minimal .env loader. Real environment variables always win over the file,
 * so Docker / hosting panels can configure the app without touching disk.
 */
final class Config
{
    /** @var array<string,string> */
    private static array $values = [];

    private const DEFAULTS = [
        'APP_NAME' => 'ChatMind',
        'APP_DEBUG' => 'false',
        'APP_LOCALE' => 'en',
        'APP_TIMEZONE' => 'UTC',
        'ALLOW_REGISTRATION' => 'true',
        'DB_DRIVER' => 'sqlite',
        'DB_PATH' => 'storage/chatmind.sqlite',
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '3306',
        'DB_NAME' => 'chatmind',
        'DB_USER' => 'root',
        'DB_PASS' => '',
        'LLM_BASE_URL' => 'http://127.0.0.1:11434/v1',
        'LLM_MODEL' => 'gemma3:4b',
        'LLM_API_KEY' => '',
        'LLM_TIMEOUT' => '120',
        'LLM_MAX_TOKENS' => '1500',
        'UPLOAD_MAX_MB' => '30',
    ];

    public static function load(string $file): void
    {
        self::$values = self::DEFAULTS;
        if (is_file($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                    continue;
                }
                [$key, $value] = array_map('trim', explode('=', $line, 2));
                if (preg_match('/^(["\'])(.*)\1$/', $value, $m)) {
                    $value = $m[2];
                } else {
                    $value = preg_replace('/\s+#.*$/', '', $value) ?? $value;
                }
                self::$values[$key] = $value;
            }
        }
        foreach (array_keys(self::$values) as $key) {
            $env = getenv($key);
            if ($env !== false) {
                self::$values[$key] = $env;
            }
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::$values[$key] ?? $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $v = self::$values[$key] ?? null;
        if ($v === null) {
            return $default;
        }
        return in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }

    public static function int(string $key, int $default = 0): int
    {
        $v = self::$values[$key] ?? null;
        return is_numeric($v) ? (int) $v : $default;
    }

    /** Override a value at runtime (used by tests). */
    public static function set(string $key, string $value): void
    {
        self::$values[$key] = $value;
    }
}
