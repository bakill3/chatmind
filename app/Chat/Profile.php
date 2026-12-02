<?php
declare(strict_types=1);

namespace ChatMind\Chat;

use ChatMind\Database;
use ChatMind\Llm\Client;

/**
 * Cross-conversation learning: a profile of how the user writes across ALL their
 * chats (measured), plus an optional AI-written read of their personality.
 * Both are injected into every reply prompt, so the clone improves with every
 * conversation imported, not just the current one.
 */
final class Profile
{
    private const SAMPLE = 8000;

    /** Measured fingerprint across every conversation (cached until new messages arrive). */
    public static function fingerprint(int $userId): ?array
    {
        $cached = self::load($userId, 'profile_json');
        if ($cached !== null) {
            return $cached['fingerprint'] ?? null;
        }
        $data = ['computed_at' => Database::now(), 'conversations' => self::conversationCount($userId)];
        $data += self::measure($userId);
        self::save($userId, 'profile_json', $data);
        return $data['fingerprint'];
    }

    /**
     * Measure the user's habits across chats. The other side's messages are kept (as
     * "other") because bursts and reply times only exist relative to someone else:
     * pooling only the user's own lines once made every chat look like one
     * 5,000-message burst. $before limits it to messages sent before a time, so
     * evaluations can build the profile without seeing the messages they test on.
     *
     * @return array{messages:int, fingerprint:?array}
     */
    public static function measure(int $userId, ?string $before = null): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT m.conversation_id AS conv, m.sender, m.body, m.kind, m.sent_at, m.sender = c.me AS mine
               FROM messages m JOIN conversations c ON c.id = m.conversation_id
              WHERE c.user_id = ? AND c.me IS NOT NULL' . ($before !== null ? ' AND m.sent_at < ?' : '') . '
              ORDER BY m.id DESC LIMIT ' . (self::SAMPLE * 3)
        );
        $stmt->execute($before !== null ? [$userId, $before] : [$userId]);
        $rows = $stmt->fetchAll();
        // Group by chat, chronological inside each chat.
        usort($rows, static fn ($a, $b) => [$a['conv'], (string) $a['sent_at']] <=> [$b['conv'], (string) $b['sent_at']]);
        $msgs = array_map(static fn ($r) => ['sender' => $r['mine'] ? 'me' : 'other'] + $r, $rows);
        $mine = count(array_filter($rows, static fn ($r) => (bool) $r['mine']));
        $fp = $mine >= 10 ? Analyzer::fingerprint(Analyzer::analyze($msgs), 'me') : null;
        return ['messages' => $mine, 'fingerprint' => $fp];
    }

    /** Summary for the settings page. */
    public static function summary(int $userId): array
    {
        self::fingerprint($userId);
        return [
            'profile' => self::load($userId, 'profile_json') ?? [],
            'persona' => self::load($userId, 'persona_json'),
        ];
    }

    public static function persona(int $userId): ?array
    {
        return self::load($userId, 'persona_json');
    }

    /** Ask the local model to describe the user's personality from a spread of their messages. */
    public static function analyzePersona(int $userId, string $name, Client $client): array
    {
        $rows = self::myMessages($userId, 4000, true);
        if (count($rows) < 20) {
            throw new \RuntimeException('not_enough_messages');
        }
        // Spread the sample across time and chats instead of only the latest ones.
        $step = max(1, intdiv(count($rows), 220));
        $lines = [];
        $chars = 0;
        for ($i = 0; $i < count($rows) && $chars < 9000; $i += $step) {
            $line = '- ' . trim(preg_replace('/\s+/u', ' ', $rows[$i]['body']) ?? '');
            $chars += mb_strlen($line);
            $lines[] = $line;
        }
        $sys = 'You analyze someone\'s writing and reply with ONLY valid JSON. Never assume gender: use the person\'s name or they/them.';
        $user = "These are messages written by \"{$name}\" across many different chats (friends, family, work).\n"
            . "Describe how they communicate and what they are like, based ONLY on these messages.\n"
            . "Return ONLY this JSON object:\n"
            . "{\n  \"summary\": \"2-3 sentences on their personality and communication style\",\n"
            . "  \"interests\": [\"up to 6 topics they care about\"],\n"
            . "  \"humor\": \"1 sentence on their sense of humor\",\n"
            . "  \"values\": [\"up to 4 things they seem to value\"],\n"
            . "  \"quirks\": [\"up to 5 specific writing habits or recurring expressions\"]\n}\n"
            . "Write the values in the language the messages are mostly written in.\n\nMessages:\n" . implode("\n", $lines);

        $data = PromptBuilder::extractJson($client->complete([['role' => 'system', 'content' => $sys], ['role' => 'user', 'content' => $user]], ['temperature' => 0.3, 'max_tokens' => 900, 'json' => true]));
        if (empty($data['summary'])) {
            $data = PromptBuilder::extractJson($client->complete([['role' => 'system', 'content' => $sys], ['role' => 'user', 'content' => $user]], ['temperature' => 0.3, 'max_tokens' => 3000]));
        }
        if (empty($data['summary'])) {
            throw new \RuntimeException('llm_bad_response');
        }
        $list = static fn ($v, $n) => array_slice(array_values(array_map('strval', array_filter((array) $v, 'is_scalar'))), 0, $n);
        $persona = [
            'summary' => mb_substr((string) $data['summary'], 0, 800),
            'interests' => $list($data['interests'] ?? [], 6),
            'humor' => mb_substr((string) ($data['humor'] ?? ''), 0, 300),
            'values' => $list($data['values'] ?? [], 4),
            'quirks' => $list($data['quirks'] ?? [], 5),
            'model' => $client->model(),
            'messages' => count($lines),
            'computed_at' => Database::now(),
        ];
        self::save($userId, 'persona_json', $persona);
        return $persona;
    }

    public static function invalidate(int $userId): void
    {
        Database::pdo()->prepare('UPDATE users SET profile_json = NULL WHERE id = ?')->execute([$userId]);
    }

    /** The user's own messages across all conversations, newest first. */
    private static function myMessages(int $userId, int $limit, bool $textOnly = false): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT m.body, m.kind, m.sent_at FROM messages m JOIN conversations c ON c.id = m.conversation_id
             WHERE c.user_id = ? AND c.me IS NOT NULL AND m.sender = c.me' . ($textOnly ? " AND m.kind = 'text'" : '') . '
             ORDER BY m.id DESC LIMIT ' . max(1, $limit)
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }

    private static function conversationCount(int $userId): int
    {
        $stmt = Database::pdo()->prepare('SELECT COUNT(*) FROM conversations WHERE user_id = ?');
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }

    private static function load(int $userId, string $column): ?array
    {
        $stmt = Database::pdo()->prepare("SELECT {$column} FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $raw = $stmt->fetchColumn();
        $data = $raw ? json_decode((string) $raw, true) : null;
        return is_array($data) ? $data : null;
    }

    private static function save(int $userId, string $column, array $data): void
    {
        Database::pdo()->prepare("UPDATE users SET {$column} = ? WHERE id = ?")
            ->execute([json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $userId]);
    }
}
