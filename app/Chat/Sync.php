<?php
declare(strict_types=1);

namespace ChatMind\Chat;

use ChatMind\Database;

/**
 * Ingests messages pushed by a live bridge (e.g. the WhatsApp bridge).
 * Idempotent: every message carries the provider's id, so history that is sent
 * twice, or a live message that also shows up in a later history chunk, is stored once.
 */
final class Sync
{
    /**
     * @param list<array{
     *   external_id:string, title?:string, is_group?:bool,
     *   messages:list<array{external_id:string, sender?:string, from_me?:bool, body?:string, kind?:string, ts?:int}>
     * }> $chats
     * @return array{conversations:int, messages:int, touched:list<int>}
     */
    public static function ingest(int $userId, string $userName, string $source, array $chats): array
    {
        $pdo = Database::pdo();
        $insert = Database::insertIgnore();
        $newConversations = 0;
        $newMessages = 0;
        $touched = [];

        foreach ($chats as $chat) {
            $ext = mb_substr(trim((string) ($chat['external_id'] ?? '')), 0, 191);
            if ($ext === '' || empty($chat['messages']) || !is_array($chat['messages'])) {
                continue;
            }
            $title = mb_substr(trim((string) ($chat['title'] ?? '')), 0, 255) ?: $ext;

            $rows = [];
            foreach ($chat['messages'] as $m) {
                $mid = mb_substr(trim((string) ($m['external_id'] ?? '')), 0, 191);
                $body = trim((string) ($m['body'] ?? ''));
                if ($mid === '' || $body === '') {
                    continue;
                }
                $sender = !empty($m['from_me']) ? $userName : (trim((string) ($m['sender'] ?? '')) ?: $title);
                $ts = (int) ($m['ts'] ?? 0);
                $kind = (string) ($m['kind'] ?? 'text');
                $rows[] = [
                    'external_id' => $mid,
                    'sender' => mb_substr($sender, 0, 255),
                    'body' => mb_substr($body, 0, 20000),
                    // Never NULL: INSERT OR IGNORE would silently drop the row on the NOT NULL constraint.
                    'kind' => in_array($kind, ['text', 'media', 'deleted', 'call'], true) ? $kind : 'text',
                    'sent_at' => $ts > 0 ? date('Y-m-d H:i:s', $ts) : null,
                ];
            }
            if (!$rows) {
                continue;
            }

            $conv = self::findByExternal($userId, $source, $ext);
            if ($conv === null) {
                $pdo->prepare(
                    'INSERT INTO conversations (user_id, title, source, folder, me, participants_json, message_count, external_id, stats_stale, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, 0, ?, 1, ?)'
                )->execute([$userId, $title, $source, 'other', $userName, '[]', $ext, Database::now()]);
                $conv = self::findByExternal($userId, $source, $ext);
                $newConversations++;
            } elseif (self::looksLikePhone((string) $conv['title']) && !self::looksLikePhone($title)) {
                // The contact's name arrived after the first messages: upgrade the title.
                $pdo->prepare('UPDATE conversations SET title = ? WHERE id = ?')->execute([$title, $conv['id']]);
            }
            $cid = (int) $conv['id'];

            $inserted = 0;
            $pdo->beginTransaction();
            try {
                foreach (array_chunk($rows, 150) as $chunk) {
                    $placeholders = implode(',', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?)'));
                    $values = [];
                    foreach ($chunk as $r) {
                        array_push($values, $cid, $r['sender'], $r['body'], $r['kind'], $r['sent_at'], $r['external_id']);
                    }
                    $stmt = $pdo->prepare("{$insert} INTO messages (conversation_id, sender, body, kind, sent_at, external_id) VALUES {$placeholders}");
                    $stmt->execute($values);
                    $inserted += $stmt->rowCount();
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }

            if ($inserted > 0) {
                self::refreshSummary($cid, $conv);
                $newMessages += $inserted;
                $touched[] = $cid;
            }
        }

        if ($newMessages > 0) {
            Profile::invalidate($userId);
            // Shadow Mode: queue drafts for new incoming messages and pair finished ones
            // with the replies the user actually sent. Never lets a sync fail.
            try {
                Shadow::observe($userId, $touched);
            } catch (\Throwable $e) {
                error_log('shadow: ' . $e->getMessage());
            }
            Embeddings::schedule($userId);
        }
        return ['conversations' => $newConversations, 'messages' => $newMessages, 'touched' => $touched];
    }

    /** Cheap aggregates now; full stats are recomputed lazily on next view (stats_stale). */
    private static function refreshSummary(int $cid, array $conv): void
    {
        $pdo = Database::pdo();
        $agg = $pdo->prepare('SELECT COUNT(*) AS n, MIN(sent_at) AS first_at, MAX(sent_at) AS last_at FROM messages WHERE conversation_id = ?');
        $agg->execute([$cid]);
        $a = $agg->fetch();
        $senders = $pdo->prepare('SELECT sender, MIN(id) AS first_id FROM messages WHERE conversation_id = ? GROUP BY sender ORDER BY first_id');
        $senders->execute([$cid]);
        $participants = array_column($senders->fetchAll(), 'sender');
        $pdo->prepare('UPDATE conversations SET message_count = ?, first_at = ?, last_at = ?, participants_json = ?, stats_stale = 1 WHERE id = ?')
            ->execute([(int) $a['n'], $a['first_at'], $a['last_at'], json_encode($participants, JSON_UNESCAPED_UNICODE), $cid]);
    }

    private static function findByExternal(int $userId, string $source, string $ext): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT id, title FROM conversations WHERE user_id = ? AND source = ? AND external_id = ?');
        $stmt->execute([$userId, $source, $ext]);
        return $stmt->fetch() ?: null;
    }

    private static function looksLikePhone(string $s): bool
    {
        return (bool) preg_match('/^\+?[\d\s\-()]{6,}$/', $s);
    }
}
