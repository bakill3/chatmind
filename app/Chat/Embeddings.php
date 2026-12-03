<?php
declare(strict_types=1);

namespace ChatMind\Chat;

use ChatMind\Config;
use ChatMind\Database;
use ChatMind\Jobs\Queue;
use ChatMind\Llm\Client;

/**
 * Semantic search: every message (its text, voice-note transcript or photo
 * description) gets an embedding from a small local model, stored once in
 * message_vectors. Memory::search fuses these with full-text hits, so "férias"
 * also finds "vacation" and "a viagem ao Algarve".
 *
 * Vectors are cut to DIM numbers (embeddinggemma is trained so the first 256 still
 * work well) and normalised, so a dot product is the cosine. A plain scan over a
 * user's vectors takes well under a second for tens of thousands of messages, with no
 * vector database to install. EMBED_MODEL=off turns it all off.
 */
final class Embeddings
{
    public const DIM = 256;
    public const BATCH = 64;
    private const MIN_CHARS = 8; // "ok", "ahah": nothing to find by meaning
    public const MIN_SIM = 0.45;  // embeddinggemma on real chats: true matches score 0.48+, unrelated ones up to ~0.42

    public static function model(): ?string
    {
        $m = trim((string) (Config::get('EMBED_MODEL') ?? 'embeddinggemma'));
        return $m === '' || strtolower($m) === 'off' ? null : $m;
    }

    public static function schedule(int $userId): void
    {
        if (self::model() !== null) {
            Queue::once($userId, 'memory.embed', 15);
        }
    }

    /** Messages without a vector yet, newest first. */
    public static function pending(int $userId, int $limit = self::BATCH): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT m.id, CASE WHEN m.kind = 'text' THEN m.body ELSE m.transcript END AS text
               FROM messages m JOIN conversations c ON c.id = m.conversation_id
               LEFT JOIN message_vectors v ON v.message_id = m.id
              WHERE c.user_id = ? AND v.message_id IS NULL
                AND LENGTH(CASE WHEN m.kind = 'text' THEN m.body ELSE m.transcript END) >= " . self::MIN_CHARS . '
              ORDER BY m.id DESC LIMIT ' . (int) $limit
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }

    /** Embed and store a batch. Returns how many were stored. */
    public static function run(array $rows, ?Client $client = null): int
    {
        if (!$rows || ($model = self::model()) === null) {
            return 0;
        }
        $client ??= new Client($model);
        $vectors = $client->embed(array_map(static fn ($r) => self::document((string) $r['text']), $rows));
        $pdo = Database::pdo();
        $ins = $pdo->prepare(Database::insertIgnore() . ' INTO message_vectors (message_id, model, vec) VALUES (?, ?, ?)');
        $pdo->beginTransaction();
        foreach ($rows as $i => $r) {
            $ins->bindValue(1, (int) $r['id'], \PDO::PARAM_INT);
            $ins->bindValue(2, $client->model());
            $ins->bindValue(3, self::pack($vectors[$i]), \PDO::PARAM_LOB);
            $ins->execute();
        }
        $pdo->commit();
        return count($rows);
    }

    /**
     * Message ids closest in meaning to the query, best first, with their cosine.
     * Returns [] when nothing is indexed or the model is unavailable, so callers can
     * always fall back to full-text search.
     *
     * @return array<int,float> message id => similarity
     */
    public static function nearest(int $userId, string $query, int $limit, ?int $conversationId = null, bool $forAi = false, ?Client $client = null): array
    {
        $model = self::model();
        if ($model === null || trim($query) === '') {
            return [];
        }
        $pdo = Database::pdo();
        $where = 'c.user_id = ? AND v.model = ?' . ($conversationId ? ' AND c.id = ?' : '') . ($forAi ? " AND c.ai_policy <> 'exclude'" : '');
        $args = array_merge([$userId, $model], $conversationId ? [$conversationId] : []);
        $has = $pdo->prepare("SELECT 1 FROM message_vectors v JOIN messages m ON m.id = v.message_id JOIN conversations c ON c.id = m.conversation_id WHERE {$where} LIMIT 1");
        $has->execute($args);
        $any = $has->fetchColumn();
        $has->closeCursor();
        if (!$any) {
            return [];
        }
        try {
            $q = ($client ?? new Client($model))->embed([self::query($query)])[0];
        } catch (\RuntimeException) {
            return [];
        }
        $q = self::normalise(array_slice($q, 0, self::DIM));
        $n = count($q);
        $stmt = $pdo->prepare("SELECT v.message_id, v.vec FROM message_vectors v JOIN messages m ON m.id = v.message_id JOIN conversations c ON c.id = m.conversation_id WHERE {$where}");
        $stmt->execute($args);
        $scores = [];
        while ($row = $stmt->fetch(\PDO::FETCH_NUM)) {
            $v = unpack('g*', is_resource($row[1]) ? (string) stream_get_contents($row[1]) : (string) $row[1]);
            $dot = 0.0;
            for ($i = 0; $i < $n; $i++) {
                $dot += $q[$i] * $v[$i + 1];
            }
            if ($dot >= self::MIN_SIM) {
                $scores[(int) $row[0]] = $dot;
            }
        }
        arsort($scores);
        return array_slice($scores, 0, $limit, true);
    }

    /** Forget every vector (e.g. after switching EMBED_MODEL); they are rebuilt in the background. */
    public static function reset(int $userId): void
    {
        Database::pdo()->prepare('DELETE FROM message_vectors WHERE message_id IN (SELECT m.id FROM messages m JOIN conversations c ON c.id = m.conversation_id WHERE c.user_id = ?)')
            ->execute([$userId]);
    }

    public static function pack(array $vector): string
    {
        return pack('g*', ...self::normalise(array_slice($vector, 0, self::DIM)));
    }

    /** embeddinggemma was trained with these task prefixes; other models ignore them harmlessly. */
    private static function document(string $text): string
    {
        return 'title: none | text: ' . mb_substr($text, 0, 1000);
    }

    private static function query(string $text): string
    {
        return 'task: search result | query: ' . mb_substr($text, 0, 500);
    }

    /** @return list<float> */
    private static function normalise(array $v): array
    {
        $norm = sqrt(array_sum(array_map(static fn ($x) => $x * $x, $v))) ?: 1.0;
        return array_map(static fn ($x) => (float) $x / $norm, array_values($v));
    }
}
