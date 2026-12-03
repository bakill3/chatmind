<?php
declare(strict_types=1);

namespace ChatMind\Chat;

use ChatMind\Database;
use ChatMind\Jobs\Queue;
use ChatMind\Llm\Client;

/**
 * Shadow Mode: when a live message arrives, draft a reply silently; when the user's
 * real reply syncs from the phone, pair the two.
 *
 * Pairs feed three things: a live "would it have passed" metric, hard negatives for
 * the voice model (drafts that lost), and the user's actual sent messages as new
 * retrieval examples. A mismatch in content is NOT a style failure, since many replies
 * are valid; only the voice model's verdict on style is recorded, never word overlap.
 */
final class Shadow
{
    public const FRESH_SECONDS = 900;  // only messages this recent trigger a draft (not history syncs)
    public const DEBOUNCE = 25;        // wait for double-texts before drafting
    public const PAIR_WINDOW = 6 * 3600;

    /** Called after Sync::ingest for live traffic. Queues drafts and pairs replies. */
    public static function observe(int $userId, array $touched): void
    {
        if (!$touched || !self::enabled($userId)) {
            return;
        }
        $pdo = Database::pdo();
        foreach ($touched as $cid) {
            $conv = $pdo->prepare('SELECT id, me, ai_policy FROM conversations WHERE id = ? AND user_id = ?');
            $conv->execute([$cid, $userId]);
            $c = $conv->fetch();
            $conv->closeCursor();
            if (!$c || $c['me'] === null || $c['ai_policy'] === 'exclude') {
                continue;
            }
            $last = $pdo->prepare("SELECT id, sender, body, kind, sent_at FROM messages WHERE conversation_id = ? ORDER BY COALESCE(sent_at, '') DESC, id DESC LIMIT 1");
            $last->execute([$cid]);
            $m = $last->fetch();
            $last->closeCursor();
            if (!$m || $m['kind'] !== 'text' || !self::fresh($m['sent_at'])) {
                continue;
            }
            if ($m['sender'] === $c['me']) {
                self::pair((int) $cid, $c['me']);
            } else {
                Queue::push($userId, 'shadow.draft', ['conversation' => (int) $cid, 'trigger' => (int) $m['id']], self::DEBOUNCE);
            }
        }
    }

    /** Worker: write the silent draft for a trigger message, unless the user already replied. */
    public static function draft(int $userId, int $cid, int $triggerId, ?Client $client = null): ?int
    {
        $pdo = Database::pdo();
        $c = Conversations::find($userId, $cid);
        if (!$c || $c['me'] === null || ($c['ai_policy'] ?? 'default') === 'exclude') {
            return null;
        }
        $all = Conversations::allMessages($cid);
        // Draft as of the newest message from them: if the user has already answered, skip.
        $lastId = (int) $pdo->query('SELECT MAX(id) FROM messages WHERE conversation_id = ' . $cid)->fetchColumn();
        $tail = $pdo->prepare("SELECT sender FROM messages WHERE conversation_id = ? ORDER BY COALESCE(sent_at, '') DESC, id DESC LIMIT 1");
        $tail->execute([$cid]);
        $lastSender = $tail->fetchColumn();
        // Release the read snapshot now: the model call below takes seconds, and an open
        // statement would pin an old WAL snapshot, so the final INSERT fails with
        // "database is locked" whenever a sync commits in the meantime.
        $tail->closeCursor();
        if ($lastSender === $c['me']) {
            return null;
        }
        $c = Conversations::ensureStats($userId, $c);
        $client ??= new Client(self::model($userId));
        $d = Drafter::prepare(Drafter::context($userId, $c, $all));
        $voice = Voice::model($userId);
        $out = Drafter::best($client, $d, 0.8, $voice ? 3 : 1, $voice ? static fn (string $t) => $voice->prob($t) : null);
        $pdo->prepare(Database::insertIgnore() . ' INTO shadow_drafts (conversation_id, trigger_id, draft, candidates_json, model, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$cid, max($triggerId, $lastId), $out['reply'], json_encode($out['candidates'], JSON_UNESCAPED_UNICODE), $client->model(), Database::now()]);
        return (int) $pdo->lastInsertId() ?: null;
    }

    /** The user's reply synced: attach it to the latest unmatched shadow draft in this chat. */
    public static function pair(int $cid, string $me): void
    {
        $pdo = Database::pdo();
        $s = $pdo->prepare('SELECT s.id, s.trigger_id, s.draft, s.created_at, c.user_id FROM shadow_drafts s JOIN conversations c ON c.id = s.conversation_id WHERE s.conversation_id = ? AND s.matched_at IS NULL ORDER BY s.id DESC LIMIT 1');
        $s->execute([$cid]);
        $row = $s->fetch();
        $s->closeCursor(); // see draft(): never hold a read snapshot into a later write
        if (!$row || time() - strtotime($row['created_at'] . ' UTC') > self::PAIR_WINDOW) {
            return;
        }
        // The full reply burst: everything the user sent after the trigger.
        $r = $pdo->prepare("SELECT id, sender, body, kind FROM messages WHERE conversation_id = ? AND id > ? ORDER BY COALESCE(sent_at, ''), id");
        $r->execute([$cid, $row['trigger_id']]);
        $lines = [];
        $firstId = null;
        foreach ($r->fetchAll() as $m) {
            if ($m['sender'] !== $me) {
                break;
            }
            if ($m['kind'] === 'text') {
                $lines[] = trim((string) $m['body']);
                $firstId ??= (int) $m['id'];
            }
        }
        if (!$lines) {
            return;
        }
        $real = implode("\n", $lines);
        $voice = Voice::model((int) $row['user_id']);
        $pdo->prepare('UPDATE shadow_drafts SET real_id = ?, real_reply = ?, p_draft = ?, p_real = ?, matched_at = ? WHERE id = ?')->execute([
            $firstId, $real, $voice?->prob($row['draft']), $voice?->prob($real), Database::now(), $row['id'],
        ]);
    }

    /**
     * Live numbers for the UI: how often the draft scored at least as "you" as your real
     * reply (by the voice model), over the last 30 days, with a Wilson interval.
     */
    public static function stats(int $userId): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT s.p_draft, s.p_real FROM shadow_drafts s JOIN conversations c ON c.id = s.conversation_id
              WHERE c.user_id = ? AND s.matched_at IS NOT NULL AND s.p_draft IS NOT NULL AND s.created_at >= ?'
        );
        $stmt->execute([$userId, gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
        $rows = $stmt->fetchAll();
        $pass = count(array_filter($rows, static fn ($r) => (float) $r['p_draft'] >= (float) $r['p_real']));
        $all = Database::pdo()->prepare('SELECT COUNT(*) FROM shadow_drafts s JOIN conversations c ON c.id = s.conversation_id WHERE c.user_id = ?');
        $all->execute([$userId]);
        return ['drafts' => (int) $all->fetchColumn(), 'paired' => count($rows), 'pass' => $pass, 'rate' => \ChatMind\Lab\Stats::wilson($pass, count($rows))];
    }

    /** Shadow drafts run on the user's model unless SHADOW_MODEL picks a faster one. */
    private static function model(int $userId): ?string
    {
        $env = (string) (\ChatMind\Config::get('SHADOW_MODEL') ?? '');
        if ($env !== '') {
            return $env;
        }
        $stmt = Database::pdo()->prepare('SELECT llm_model FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        return ($m = (string) $stmt->fetchColumn()) !== '' ? $m : null;
    }

    public static function enabled(int $userId): bool
    {
        $stmt = Database::pdo()->prepare('SELECT shadow_mode FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn() === 1;
    }

    private static function fresh(?string $sentAt): bool
    {
        return $sentAt !== null && $sentAt !== '' && abs(time() - strtotime($sentAt . ' UTC')) <= self::FRESH_SECONDS;
    }
}
