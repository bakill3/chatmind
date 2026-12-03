<?php
declare(strict_types=1);

namespace ChatMind\Chat;

use ChatMind\Database;

/**
 * Messages the user explicitly confirmed to send. The WhatsApp bridge picks them up
 * on its next poll. A send is attempted once: a message stuck in "sending" is marked
 * failed, never resent, because sending twice is worse than not sending.
 */
final class Outbox
{
    public const MAX_CHARS = 4000;
    public const PER_MINUTE = 6;      // a person clicking, not a script
    private const STUCK_SECONDS = 120;

    /** Queue a confirmed message. Returns the outbox id, or an error key. */
    public static function queue(int $userId, array $conversation, string $body): int|string
    {
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > self::MAX_CHARS) {
            return 'send.invalid';
        }
        if (($conversation['source'] ?? '') !== 'whatsapp' || (string) ($conversation['external_id'] ?? '') === '') {
            return 'send.unsupported';
        }
        $pdo = Database::pdo();
        $conn = $pdo->prepare("SELECT status FROM connections WHERE user_id = ? AND provider = 'whatsapp'");
        $conn->execute([$userId]);
        if ($conn->fetchColumn() !== 'connected') {
            return 'send.offline';
        }
        $recent = $pdo->prepare('SELECT COUNT(*) FROM outbox WHERE user_id = ? AND created_at >= ?');
        $recent->execute([$userId, gmdate('Y-m-d H:i:s', time() - 60)]);
        if ((int) $recent->fetchColumn() >= self::PER_MINUTE) {
            return 'send.rate';
        }
        $now = Database::now();
        $pdo->prepare('INSERT INTO outbox (user_id, conversation_id, body, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$userId, (int) $conversation['id'], $body, 'queued', $now, $now]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * For the bridge: queued messages of these users, marked as handed over.
     *
     * @return list<array{id:int,user_id:int,chat:string,body:string}>
     */
    public static function claim(array $userIds): array
    {
        $pdo = Database::pdo();
        $pdo->prepare("UPDATE outbox SET status = 'failed', error = 'not confirmed by WhatsApp', updated_at = ? WHERE status = 'sending' AND updated_at < ?")
            ->execute([Database::now(), gmdate('Y-m-d H:i:s', time() - self::STUCK_SECONDS)]);
        if (!$userIds) {
            return [];
        }
        $in = implode(',', array_fill(0, count($userIds), '?'));
        $stmt = $pdo->prepare("SELECT o.id, o.user_id, o.body, c.external_id FROM outbox o JOIN conversations c ON c.id = o.conversation_id
                                WHERE o.status = 'queued' AND o.user_id IN ({$in}) ORDER BY o.id LIMIT 20");
        $stmt->execute(array_values($userIds));
        $out = [];
        $mark = $pdo->prepare("UPDATE outbox SET status = 'sending', updated_at = ? WHERE id = ? AND status = 'queued'");
        foreach ($stmt->fetchAll() as $r) {
            $mark->execute([Database::now(), $r['id']]);
            if ($mark->rowCount() === 1) {
                $out[] = ['id' => (int) $r['id'], 'user_id' => (int) $r['user_id'], 'chat' => (string) $r['external_id'], 'body' => (string) $r['body']];
            }
        }
        return $out;
    }

    /** The bridge reports the outcome. Only a message in "sending" can change. */
    public static function result(int $id, bool $ok, ?string $error): void
    {
        Database::pdo()->prepare("UPDATE outbox SET status = ?, error = ?, updated_at = ? WHERE id = ? AND status = 'sending'")
            ->execute([$ok ? 'sent' : 'failed', $ok ? null : mb_substr((string) $error, 0, 500), Database::now(), $id]);
    }

    public static function status(int $userId, int $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT id, status, error FROM outbox WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);
        return $stmt->fetch() ?: null;
    }
}
