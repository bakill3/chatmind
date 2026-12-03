<?php
declare(strict_types=1);

namespace ChatMind\Chat;

use ChatMind\Database;

/**
 * Communication copilot: who is waiting on you, and what you said you would do.
 *
 * Plain heuristics over the synced messages (no model call), so it is instant and
 * runs on every dashboard load. It only points; you decide what to answer.
 */
final class Copilot
{
    private const WINDOW_DAYS = 14;

    // Ways people ask something of you, in Portuguese and English.
    private const ASK = '/\?\s*$|\b(podes|consegues|preciso|diz[- ]me|manda[- ]me|envia[- ]me|liga[- ]me|confirma|sabes|vens|queres|can you|could you|would you|let me know|send me|call me|are you|do you|did you|will you)\b/iu';

    // Ways people promise something.
    private const PROMISE = '/\b(vou (mandar|enviar|ver|tratar|falar|ligar|passar|fazer|confirmar)|amanh[ãa] (mando|envio|vejo|digo|ligo|trato)|depois (digo|mando|envio|vejo|ligo)|j[áa] te (digo|mando|envio|ligo)|logo (digo|mando|vejo)|i\'?ll (send|check|call|let you know|get back|look|do it|confirm)|will (send|check|call|get back)|tomorrow i)\b/iu';

    /**
     * Chats where the last message is theirs, recent, and asks something of you.
     *
     * @return list<array{conversation_id:int,title:string,avatar:?string,sender:string,body:string,sent_at:?string,message_id:int}>
     */
    public static function waiting(int $userId, int $limit = 6, bool $forAi = false): array
    {
        $pdo = Database::pdo();
        $since = gmdate('Y-m-d H:i:s', time() - self::WINDOW_DAYS * 86400);
        // Newest message per chat, via the sync index: one query, no N+1.
        $stmt = $pdo->prepare(
            "SELECT c.id AS cid, c.title, c.avatar_path, c.me, m.id, m.sender, m.body, m.kind, m.sent_at
               FROM conversations c
               JOIN messages m ON m.id = (SELECT m2.id FROM messages m2 WHERE m2.conversation_id = c.id ORDER BY COALESCE(m2.sent_at, '') DESC, m2.id DESC LIMIT 1)
              WHERE c.user_id = ? AND c.me IS NOT NULL AND c.folder <> 'social' AND m.sent_at >= ?" . ($forAi ? " AND c.ai_policy <> 'exclude'" : "") . "
              ORDER BY m.sent_at DESC"
        );
        $stmt->execute([$userId, $since]);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            if ($r['sender'] === $r['me'] || $r['kind'] !== 'text' || !preg_match(self::ASK, (string) $r['body'])) {
                continue;
            }
            $out[] = ['conversation_id' => (int) $r['cid'], 'title' => (string) $r['title'], 'avatar' => $r['avatar_path'],
                'sender' => (string) $r['sender'], 'body' => (string) $r['body'], 'sent_at' => $r['sent_at'], 'message_id' => (int) $r['id']];
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /**
     * Recent things you said you would do (newest first). A heuristic: it cannot know
     * whether you already did it, so it shows the last week only.
     *
     * @return list<array{conversation_id:int,title:string,body:string,sent_at:?string,message_id:int}>
     */
    public static function promises(int $userId, int $limit = 5, bool $forAi = false): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT m.id, m.body, m.sent_at, c.id AS cid, c.title FROM messages m JOIN conversations c ON c.id = m.conversation_id
              WHERE c.user_id = ? AND m.sender = c.me AND m.kind = 'text' AND m.sent_at >= ?" . ($forAi ? " AND c.ai_policy <> 'exclude'" : "") . "
              ORDER BY m.sent_at DESC LIMIT 2000"
        );
        $stmt->execute([$userId, gmdate('Y-m-d H:i:s', time() - 7 * 86400)]);
        $out = [];
        $seen = [];
        foreach ($stmt->fetchAll() as $r) {
            if (isset($seen[$r['cid']]) || !preg_match(self::PROMISE, (string) $r['body'])) {
                continue;
            }
            $seen[$r['cid']] = true; // one per chat: the latest
            $out[] = ['conversation_id' => (int) $r['cid'], 'title' => (string) $r['title'], 'body' => (string) $r['body'], 'sent_at' => $r['sent_at'], 'message_id' => (int) $r['id']];
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }
}
