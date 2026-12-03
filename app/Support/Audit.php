<?php
declare(strict_types=1);

namespace ChatMind\Support;

use ChatMind\Database;

/**
 * Append-only account history: registrations, logins, failed deletes, deletions,
 * backups and restores. Nothing in the app updates or deletes these rows.
 */
final class Audit
{
    public static function log(string $event, ?int $userId, array $detail = []): void
    {
        try {
            Database::pdo()->prepare('INSERT INTO security_events (user_id, event, ip, user_agent, detail, created_at) VALUES (?, ?, ?, ?, ?, ?)')->execute([
                $userId, $event,
                isset($_SERVER['REMOTE_ADDR']) ? mb_substr((string) $_SERVER['REMOTE_ADDR'], 0, 64) : (PHP_SAPI === 'cli' ? 'cli' : null),
                isset($_SERVER['HTTP_USER_AGENT']) ? mb_substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 255) : null,
                $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE) : null,
                Database::now(),
            ]);
        } catch (\Throwable $e) {
            error_log('audit: ' . $e->getMessage()); // never block the action itself
        }
    }

    /** @return list<array> newest first */
    public static function recent(?int $userId = null, int $limit = 50): array
    {
        $sql = 'SELECT * FROM security_events' . ($userId !== null ? ' WHERE user_id = ?' : '') . ' ORDER BY id DESC LIMIT ' . (int) $limit;
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($userId !== null ? [$userId] : []);
        return $stmt->fetchAll();
    }
}
