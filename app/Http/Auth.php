<?php
declare(strict_types=1);

namespace ChatMind\Http;

use ChatMind\Database;

final class Auth
{
    private const MAX_ATTEMPTS = 8;
    private const WINDOW_SECONDS = 900;

    private static ?array $user = null;

    public static function user(): ?array
    {
        if (self::$user !== null) {
            return self::$user;
        }
        $id = $_SESSION['user_id'] ?? null;
        if (!$id) {
            return null;
        }
        $stmt = Database::pdo()->prepare('SELECT id, name, email, locale, llm_model, created_at FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $user = $stmt->fetch();
        if (!$user) {
            unset($_SESSION['user_id']);
            return null;
        }
        return self::$user = $user;
    }

    public static function id(): int
    {
        return (int) (self::user()['id'] ?? 0);
    }

    /** Redirect guests to the login page (or 401 for API calls). */
    public static function require(): array
    {
        $user = self::user();
        if ($user === null) {
            if (str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/api/')) {
                Response::json(['ok' => false, 'error' => 'unauthenticated'], 401);
            }
            Response::redirect('/login');
        }
        return $user;
    }

    public static function login(int $userId): void
    {
        session_regenerate_id(true);
        $_SESSION['user_id'] = $userId;
        self::$user = null;
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], (bool) $p['secure'], (bool) $p['httponly']);
        }
        session_destroy();
        self::$user = null;
    }

    public static function attempt(string $email, string $password): ?int
    {
        $stmt = Database::pdo()->prepare('SELECT id, password_hash FROM users WHERE email = ?');
        $stmt->execute([mb_strtolower(trim($email))]);
        $row = $stmt->fetch();
        // Always run a hash check so response timing doesn't reveal which emails exist.
        $hash = $row['password_hash'] ?? password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
        $ok = $row !== false && password_verify($password, $hash);
        if ($ok && password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            Database::pdo()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), $row['id']]);
        }
        return $ok ? (int) $row['id'] : null;
    }

    public static function tooManyAttempts(): bool
    {
        $pdo = Database::pdo();
        $since = gmdate('Y-m-d H:i:s', time() - self::WINDOW_SECONDS);
        $pdo->prepare('DELETE FROM login_attempts WHERE created_at < ?')->execute([$since]);
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND created_at >= ?');
        $stmt->execute([self::ip(), $since]);
        return (int) $stmt->fetchColumn() >= self::MAX_ATTEMPTS;
    }

    public static function recordFailure(): void
    {
        Database::pdo()->prepare('INSERT INTO login_attempts (ip, created_at) VALUES (?, ?)')
            ->execute([self::ip(), Database::now()]);
    }

    public static function clearFailures(): void
    {
        Database::pdo()->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([self::ip()]);
    }

    private static function ip(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? 'cli');
    }
}
