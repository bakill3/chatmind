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
    /**
     * default: examples may be borrowed by other chats. isolated: nothing leaves or enters
     * this chat. exclude: also no shadow drafts and no voice training (manual drafts still work).
     */
    public const AI_POLICIES = ['default', 'isolated', 'exclude'];

    public static function forUser(int $userId): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT id, title, source, folder, me, participants_json, message_count, first_at, last_at, created_at, avatar_path, external_id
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
        Profile::invalidate($userId);
        return $id;
    }

    public static function update(int $userId, int $id, array $fields): void
    {
        $allowed = array_intersect_key($fields, array_flip(['title', 'folder', 'me', 'ai_policy', 'profile_json', 'profile_updated_at']));
        if (!$allowed) {
            return;
        }
        $sets = implode(', ', array_map(static fn ($k) => "{$k} = ?", array_keys($allowed)));
        $stmt = Database::pdo()->prepare("UPDATE conversations SET {$sets} WHERE id = ? AND user_id = ?");
        $stmt->execute([...array_values($allowed), $id, $userId]);
        if (isset($allowed['me'])) {
            Profile::invalidate($userId);
        }
        if (isset($allowed['ai_policy'])) {
            Examples::forget($userId);
            Voice::forget($userId);
        }
    }

    public static function delete(int $userId, int $id): void
    {
        $pdo = Database::pdo();
        // Explicit deletes so MySQL setups without FK cascades stay clean too.
        if ($c = self::find($userId, $id)) {
            // Remove synced files from disk too.
            $files = $pdo->prepare('SELECT media_path FROM messages WHERE conversation_id = ? AND media_path IS NOT NULL');
            $files->execute([$id]);
            Media::delete([...$files->fetchAll(\PDO::FETCH_COLUMN), $c['avatar_path'] ?? null]);
            $pdo->prepare('DELETE FROM messages WHERE conversation_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM replies WHERE conversation_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM shadow_drafts WHERE conversation_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM conversations WHERE id = ? AND user_id = ?')->execute([$id, $userId]);
            Profile::invalidate($userId);
            // Models and caches derived from this chat are rebuilt without it.
            Examples::forget($userId);
            Voice::forget($userId);
            Memory::rebuild(); // the search index must not keep the deleted text
        }
    }

    /** Latest messages, or a page before a message id. Returned oldest-first. */
    /*
     * Messages are ordered by timestamp, then id: synced history arrives out of order,
     * so insertion order is not chronological. Timestamp-less transcripts fall back to id.
     * Paging uses a (timestamp, id) cursor taken from a message id.
     */
    private const ORDER_KEY = "COALESCE(sent_at, '')";
    // File paths never leave the server: clients get has_media and fetch /media/{id}.
    private const COLUMNS = 'id, sender, body, kind, sent_at, media_mime, media_name, media_size, CASE WHEN media_path IS NULL THEN 0 ELSE 1 END AS has_media';

    /** Latest messages, or a page before a message id. Returned oldest-first. */
    public static function messages(int $conversationId, int $limit = 300, ?int $beforeId = null): array
    {
        $limit = max(1, min(2000, $limit));
        $k = self::ORDER_KEY;
        if ($beforeId) {
            $cursor = self::cursor($conversationId, $beforeId);
            if ($cursor === null) {
                return [];
            }
            $stmt = Database::pdo()->prepare('SELECT ' . self::COLUMNS . " FROM messages WHERE conversation_id = ?
                AND ({$k} < ? OR ({$k} = ? AND id < ?)) ORDER BY {$k} DESC, id DESC LIMIT {$limit}");
            $stmt->execute([$conversationId, $cursor[0], $cursor[0], $cursor[1]]);
        } else {
            $stmt = Database::pdo()->prepare('SELECT ' . self::COLUMNS . " FROM messages WHERE conversation_id = ? ORDER BY {$k} DESC, id DESC LIMIT {$limit}");
            $stmt->execute([$conversationId]);
        }
        return array_reverse($stmt->fetchAll());
    }

    /** Messages newer than a message id (live updates). Oldest-first. */
    public static function after(int $conversationId, int $afterId, int $limit = 200): array
    {
        $cursor = self::cursor($conversationId, $afterId);
        if ($cursor === null) {
            return [];
        }
        $k = self::ORDER_KEY;
        $stmt = Database::pdo()->prepare('SELECT ' . self::COLUMNS . " FROM messages WHERE conversation_id = ?
            AND ({$k} > ? OR ({$k} = ? AND id > ?)) ORDER BY {$k} ASC, id ASC LIMIT " . max(1, min(2000, $limit)));
        $stmt->execute([$conversationId, $cursor[0], $cursor[0], $cursor[1]]);
        return $stmt->fetchAll();
    }

    /** Of the given message ids, the ones whose media file has arrived (live view refresh). */
    public static function mediaReady(int $conversationId, array $ids): array
    {
        $ids = array_slice(array_values(array_filter(array_map('intval', $ids))), 0, 100);
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = Database::pdo()->prepare('SELECT ' . self::COLUMNS . " FROM messages WHERE conversation_id = ? AND media_path IS NOT NULL AND id IN ({$in})");
        $stmt->execute([$conversationId, ...$ids]);
        return $stmt->fetchAll();
    }

    /** Media file of a message, only if it belongs to one of the user's conversations. */
    public static function mediaFile(int $userId, int $messageId): ?array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT m.media_path, m.media_mime, m.media_name FROM messages m JOIN conversations c ON c.id = m.conversation_id
             WHERE m.id = ? AND c.user_id = ? AND m.media_path IS NOT NULL'
        );
        $stmt->execute([$messageId, $userId]);
        return $stmt->fetch() ?: null;
    }

    /** Every message, oldest first (exports and re-analysis). */
    public static function allMessages(int $conversationId): array
    {
        $stmt = Database::pdo()->prepare('SELECT sender, body, kind, transcript, media_mime, sent_at FROM messages WHERE conversation_id = ? ORDER BY ' . self::ORDER_KEY . ', id');
        $stmt->execute([$conversationId]);
        return $stmt->fetchAll();
    }

    /** @return array{0:string,1:int}|null (timestamp key, id) of a message */
    private static function cursor(int $conversationId, int $messageId): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT ' . self::ORDER_KEY . ' AS k, id FROM messages WHERE id = ? AND conversation_id = ?');
        $stmt->execute([$messageId, $conversationId]);
        $row = $stmt->fetch();
        return $row ? [(string) $row['k'], (int) $row['id']] : null;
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
        $cursor = self::cursor($conversationId, $messageId);
        if ($cursor === null) {
            return self::messages($conversationId, $span);
        }
        $target = self::messages($conversationId, $span, $messageId);
        $self = Database::pdo()->prepare('SELECT ' . self::COLUMNS . ' FROM messages WHERE id = ?');
        $self->execute([$messageId]);
        return array_merge($target, $self->fetchAll(), self::after($conversationId, $messageId, $span));
    }

    public static function hasMoreAfter(int $conversationId, int $messageId): bool
    {
        return (bool) self::after($conversationId, $messageId, 1);
    }

    public static function hasMoreBefore(int $conversationId, int $messageId): bool
    {
        return (bool) self::messages($conversationId, 1, $messageId);
    }

    /** Recompute stats when synced messages made them stale. Returns the fresh row. */
    public static function ensureStats(int $userId, array $c): array
    {
        if (empty($c['stats_stale']) && !empty($c['stats'])) {
            return $c;
        }
        $stats = Analyzer::analyze(self::allMessages($c['id']));
        $pdo = Database::pdo();
        $pdo->prepare('UPDATE conversations SET stats_json = ?, stats_stale = 0, message_count = ?, first_at = ?, last_at = ? WHERE id = ? AND user_id = ?')
            ->execute([json_encode($stats, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $stats['total'], $stats['first_at'], $stats['last_at'], $c['id'], $userId]);
        return self::find($userId, $c['id']) ?? $c;
    }

    /** Approved replies from the user's OTHER conversations (cross-chat learning). */
    public static function approvedElsewhere(int $userId, int $excludeConversationId, int $limit = 3): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT r.incoming, r.reply FROM replies r JOIN conversations c ON c.id = r.conversation_id
             WHERE c.user_id = ? AND r.conversation_id <> ? AND r.status = 'approved'
             ORDER BY r.id DESC LIMIT " . max(1, min(20, $limit))
        );
        $stmt->execute([$userId, $excludeConversationId]);
        return $stmt->fetchAll();
    }

    // ---- Saved replies ------------------------------------------------------

    /** $original is the generated draft when the user edited it before saving (null if unchanged). */
    public static function saveReply(int $conversationId, string $incoming, string $reply, string $status, ?string $tone, ?string $model, ?string $original = null): int
    {
        $original = ($original !== null && trim($original) !== '' && trim($original) !== trim($reply)) ? $original : null;
        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO replies (conversation_id, incoming, reply, status, tone, model, original, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$conversationId, $incoming, $reply, $status, $tone, $model, $original, Database::now()]);
        return (int) $pdo->lastInsertId();
    }

    public static function replies(int $conversationId, ?string $status = null, int $limit = 50): array
    {
        $sql = 'SELECT id, incoming, reply, status, tone, model, original, created_at FROM replies WHERE conversation_id = ?'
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
        $row['avatar_url'] = Media::avatarUrl($row['id'], $row['avatar_path'] ?? null);
        if (array_key_exists('stats_json', $row)) {
            $row['stats'] = $row['stats_json'] ? json_decode($row['stats_json'], true) : null;
        }
        if (array_key_exists('profile_json', $row)) {
            $row['profile'] = $row['profile_json'] ? json_decode($row['profile_json'], true) : null;
        }
        return $row;
    }
}
