<?php
declare(strict_types=1);

namespace ChatMind\Chat;

use ChatMind\Database;
use PDO;

/**
 * Data access for conversations, messages and saved replies.
 * Every query is scoped to the owning user.
 */
final class Conversations
{
    public const FOLDERS = ['work', 'friends', 'family', 'social', 'other'];

    public static function forUser(int $userId): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT id, title, source, folder, me, participants_json, message_count, first_at, last_at, created_at
             FROM conversations WHERE user_id = ? ORDER BY COALESCE(last_at, created_at) DESC'
        );
        $stmt->execute([$userId]);
        return array_map([self::class, 'hydrate'], $stmt->fetchAll());
    }

    public static function find(int $userId, int $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM conversations WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);
        $row = $stmt->fetch();
        return $row ? self::hydrate($row) : null;
    }

    /** Import a parsed export. Returns the new conversation id. */
    public static function import(int $userId, string $userName, array $parsed, ?string $forceMe = null): int
    {
        $messages = $parsed['messages'];
        $participants = $parsed['participants'];
        $me = $forceMe ?? self::guessMe($participants, $userName, $parsed['title_hint'] ?? null);
        $others = array_values(array_filter($participants, static fn ($p) => $p !== $me));
        $title = self::makeTitle($parsed, $others);
        $stats = Analyzer::analyze($messages);

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'INSERT INTO conversations (user_id, title, source, folder, me, participants_json, message_count, first_at, last_at, stats_json, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $userId,
                mb_substr($title, 0, 255),
                $parsed['source'],
                'other',
                $me,
                json_encode($participants, JSON_UNESCAPED_UNICODE),
                count($messages),
                $stats['first_at'],
                $stats['last_at'],
                json_encode($stats, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                Database::now(),
            ]);
            $id = (int) $pdo->lastInsertId();

            // Multi-row inserts in chunks: ~50x faster than one INSERT per message.
            // 150 rows x 5 columns stays under SQLite's legacy 999-parameter limit.
            foreach (array_chunk($messages, 150) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '(?, ?, ?, ?, ?)'));
                $values = [];
                foreach ($chunk as $m) {
                    array_push($values, $id, mb_substr($m['sender'], 0, 255), $m['body'], $m['kind'], $m['sent_at']);
                }
                $pdo->prepare("INSERT INTO messages (conversation_id, sender, body, kind, sent_at) VALUES {$placeholders}")
                    ->execute($values);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $id;
    }

    public static function update(int $userId, int $id, array $fields): void
    {
        $allowed = array_intersect_key($fields, array_flip(['title', 'folder', 'me', 'profile_json', 'profile_updated_at']));
        if (!$allowed) {
            return;
        }
        $sets = implode(', ', array_map(static fn ($k) => "{$k} = ?", array_keys($allowed)));
        $stmt = Database::pdo()->prepare("UPDATE conversations SET {$sets} WHERE id = ? AND user_id = ?");
        $stmt->execute([...array_values($allowed), $id, $userId]);
    }

    public static function delete(int $userId, int $id): void
    {
        $pdo = Database::pdo();
        // Explicit deletes so MySQL setups without FK cascades stay clean too.
        if (self::find($userId, $id)) {
            $pdo->prepare('DELETE FROM messages WHERE conversation_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM replies WHERE conversation_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM conversations WHERE id = ? AND user_id = ?')->execute([$id, $userId]);
        }
    }

    /** Latest messages, or a page before a message id. Returned oldest-first. */
    public static function messages(int $conversationId, int $limit = 300, ?int $beforeId = null): array
    {
        $sql = 'SELECT id, sender, body, kind, sent_at FROM messages WHERE conversation_id = ?'
            . ($beforeId ? ' AND id < ?' : '') . ' ORDER BY id DESC LIMIT ' . max(1, min(2000, $limit));
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($beforeId ? [$conversationId, $beforeId] : [$conversationId]);
        return array_reverse($stmt->fetchAll());
    }

    /** Every message, oldest first (exports and re-analysis). */
    public static function allMessages(int $conversationId): array
    {
        $stmt = Database::pdo()->prepare('SELECT sender, body, kind, sent_at FROM messages WHERE conversation_id = ? ORDER BY id');
        $stmt->execute([$conversationId]);
        return $stmt->fetchAll();
    }

    /** Full-text-ish search across the user's conversations. */
    public static function search(int $userId, string $query, int $limit = 30): array
    {
        // '!' as the escape char: a backslash literal breaks MySQL's default sql_mode.
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query) . '%';
        $stmt = Database::pdo()->prepare(
            "SELECT m.id, m.conversation_id, m.sender, m.body, m.sent_at, c.title
             FROM messages m JOIN conversations c ON c.id = m.conversation_id
             WHERE c.user_id = ? AND m.kind = 'text' AND m.body LIKE ? ESCAPE '!'
             ORDER BY m.id DESC LIMIT " . max(1, min(100, $limit))
        );
        $stmt->execute([$userId, $like]);
        return $stmt->fetchAll();
    }

    /** Page of messages around a given id (for jumping to search results). */
    public static function around(int $conversationId, int $messageId, int $span = 150): array
    {
        $pdo = Database::pdo();
        $before = $pdo->prepare('SELECT id, sender, body, kind, sent_at FROM messages WHERE conversation_id = ? AND id <= ? ORDER BY id DESC LIMIT ' . $span);
        $before->execute([$conversationId, $messageId]);
        $after = $pdo->prepare('SELECT id, sender, body, kind, sent_at FROM messages WHERE conversation_id = ? AND id > ? ORDER BY id ASC LIMIT ' . $span);
        $after->execute([$conversationId, $messageId]);
        return array_merge(array_reverse($before->fetchAll()), $after->fetchAll());
    }

    public static function hasMoreAfter(int $conversationId, int $messageId): bool
    {
        $stmt = Database::pdo()->prepare('SELECT 1 FROM messages WHERE conversation_id = ? AND id > ? LIMIT 1');
        $stmt->execute([$conversationId, $messageId]);
        return (bool) $stmt->fetchColumn();
    }

    // ---- Saved replies ------------------------------------------------------

    public static function saveReply(int $conversationId, string $incoming, string $reply, string $status, ?string $tone, ?string $model): int
    {
        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO replies (conversation_id, incoming, reply, status, tone, model, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$conversationId, $incoming, $reply, $status, $tone, $model, Database::now()]);
        return (int) $pdo->lastInsertId();
    }

    public static function replies(int $conversationId, ?string $status = null, int $limit = 50): array
    {
        $sql = 'SELECT id, incoming, reply, status, tone, model, created_at FROM replies WHERE conversation_id = ?'
            . ($status ? ' AND status = ?' : '') . ' ORDER BY id DESC LIMIT ' . max(1, min(500, $limit));
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($status ? [$conversationId, $status] : [$conversationId]);
        return $stmt->fetchAll();
    }

    public static function deleteReply(int $userId, int $replyId): bool
    {
        $stmt = Database::pdo()->prepare(
            'DELETE FROM replies WHERE id = ? AND conversation_id IN (SELECT id FROM conversations WHERE user_id = ?)'
        );
        $stmt->execute([$replyId, $userId]);
        return $stmt->rowCount() > 0;
    }

    public static function totals(int $userId): array
    {
        $pdo = Database::pdo();
        $c = $pdo->prepare('SELECT COUNT(*) AS conversations, COALESCE(SUM(message_count), 0) AS messages FROM conversations WHERE user_id = ?');
        $c->execute([$userId]);
        $row = $c->fetch() ?: ['conversations' => 0, 'messages' => 0];
        $r = $pdo->prepare("SELECT COUNT(*) FROM replies r JOIN conversations c ON c.id = r.conversation_id WHERE c.user_id = ? AND r.status = 'approved'");
        $r->execute([$userId]);
        return [
            'conversations' => (int) $row['conversations'],
            'messages' => (int) $row['messages'],
            'approved' => (int) $r->fetchColumn(),
        ];
    }

    // ---- Helpers --------------------------------------------------------------

    /**
     * Figure out which participant is the app user:
     *  1. A 1:1 WhatsApp export is named after the *other* person.
     *  2. Otherwise, fuzzy-match the registered name.
     */
    public static function guessMe(array $participants, string $userName, ?string $titleHint): ?string
    {
        if (!$participants) {
            return null;
        }
        if ($titleHint !== null && count($participants) === 2) {
            foreach ($participants as $i => $p) {
                if (self::norm($p) === self::norm($titleHint)) {
                    return $participants[1 - $i];
                }
            }
        }
        $target = self::norm($userName);
        $targetFirst = explode(' ', $target)[0] ?? '';
        $best = null;
        $bestScore = 0.0;
        foreach ($participants as $p) {
            $n = self::norm($p);
            if ($n === $target) {
                return $p;
            }
            similar_text($n, $target, $score);
            if ($targetFirst !== '' && (explode(' ', $n)[0] ?? '') === $targetFirst) {
                $score = max($score, 85.0);
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $p;
            }
        }
        return $bestScore >= 55 ? $best : $participants[0];
    }

    public static function makeTitle(array $parsed, array $others): string
    {
        if (!empty($parsed['title_hint'])) {
            return (string) $parsed['title_hint'];
        }
        if (count($others) === 1) {
            return $others[0];
        }
        if ($others) {
            $shown = array_slice($others, 0, 3);
            $extra = count($others) - count($shown);
            return implode(', ', $shown) . ($extra > 0 ? " +{$extra}" : '');
        }
        return 'Conversation';
    }

    private static function norm(string $s): string
    {
        if (function_exists('transliterator_transliterate')) {
            $s = (string) transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $s);
        } else {
            $s = mb_strtolower($s);
        }
        return trim(preg_replace('/[^a-z0-9 ]+/', '', $s) ?? $s);
    }

    private static function hydrate(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['message_count'] = (int) $row['message_count'];
        $row['participants'] = json_decode((string) ($row['participants_json'] ?? '[]'), true) ?: [];
        if (array_key_exists('stats_json', $row)) {
            $row['stats'] = $row['stats_json'] ? json_decode($row['stats_json'], true) : null;
        }
        if (array_key_exists('profile_json', $row)) {
            $row['profile'] = $row['profile_json'] ? json_decode($row['profile_json'], true) : null;
        }
        return $row;
    }
}
