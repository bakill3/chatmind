<?php
declare(strict_types=1);

namespace ChatMind\Chat;

use ChatMind\Database;
use ChatMind\Llm\Client;

/**
 * Time Machine: what was said on a given day across all chats, a summary of that day
 * that cites the messages it is based on, and "on this day" in earlier years.
 *
 * Days use the stored timestamps (APP_TIMEZONE). Chats with AI turned off are shown to
 * the user but never sent to the model.
 */
final class TimeMachine
{
    private const PER_CHAT = 40;   // messages per chat in a day view
    private const CHATS = 12;      // busiest chats shown (and summarized) per day

    /**
     * Chats active on $date with that day's messages, busiest first.
     *
     * @return list<array{conversation_id:int,title:string,sent_at:string,count:int,messages:list<array>}>
     */
    public static function day(int $userId, string $date, bool $forAi = false): array
    {
        if (!self::valid($date)) {
            return [];
        }
        $stmt = Database::pdo()->prepare(
            "SELECT m.id, m.conversation_id, m.sender, m.body, m.kind, m.transcript, m.media_mime, m.sent_at, c.title, c.me
               FROM messages m JOIN conversations c ON c.id = m.conversation_id
              WHERE c.user_id = ? AND m.sent_at >= ? AND m.sent_at < ?" . ($forAi ? " AND c.ai_policy <> 'exclude'" : '') . '
              ORDER BY m.sent_at, m.id'
        );
        $stmt->execute([$userId, $date . ' 00:00:00', date('Y-m-d', strtotime($date . ' +1 day')) . ' 00:00:00']);
        $chats = [];
        foreach ($stmt->fetchAll() as $r) {
            $body = Memory::shown($r);
            if ($r['kind'] !== 'text' && (string) ($r['transcript'] ?? '') === '') {
                $body = '[' . ($r['kind'] === 'media' ? 'media' : $r['kind']) . ']';
            }
            $cid = (int) $r['conversation_id'];
            $chats[$cid] ??= ['conversation_id' => $cid, 'title' => (string) $r['title'], 'sent_at' => (string) $r['sent_at'], 'count' => 0, 'messages' => []];
            $chats[$cid]['count']++;
            $chats[$cid]['messages'][] = ['id' => (int) $r['id'], 'sender' => (string) $r['sender'], 'body' => $body,
                'sent_at' => (string) $r['sent_at'], 'mine' => $r['me'] !== null && $r['sender'] === $r['me']];
        }
        usort($chats, static fn ($a, $b) => $b['count'] <=> $a['count']);
        return array_map(static function (array $c): array {
            // Long days: keep the start and the end of the conversation.
            if (count($c['messages']) > self::PER_CHAT) {
                $c['messages'] = array_merge(array_slice($c['messages'], 0, self::PER_CHAT / 2), array_slice($c['messages'], -self::PER_CHAT / 2));
            }
            return $c;
        }, array_slice($chats, 0, self::CHATS));
    }

    /** A short summary of the day, every claim citing the chat it comes from. */
    public static function summary(Client $client, int $userId, string $date): array
    {
        $chats = self::day($userId, $date, true);
        if (!$chats) {
            return ['found' => false, 'answer' => '', 'sources' => [], 'excerpts' => 0];
        }
        return Memory::grounded($client,
            'You summarize one day of the user\'s chats for them. Each numbered excerpt is one chat from that day.',
            'Write 3 to 6 short bullet points about what happened, what was planned or decided, and anything left open. '
                . 'Write in the language most of the messages use.',
            "What happened on {$date}?", $chats);
    }

    /**
     * Earlier years on today's month and day, with how much was said.
     *
     * @return list<array{date:string,messages:int,chats:int}>
     */
    public static function onThisDay(int $userId, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $stmt = Database::pdo()->prepare(
            'SELECT substr(m.sent_at, 1, 10) AS d, COUNT(*) AS n, COUNT(DISTINCT m.conversation_id) AS chats
               FROM messages m JOIN conversations c ON c.id = m.conversation_id
              WHERE c.user_id = ? AND substr(m.sent_at, 6, 5) = ? AND m.sent_at < ?
              GROUP BY substr(m.sent_at, 1, 10) ORDER BY d DESC'
        );
        $stmt->execute([$userId, substr($today, 5, 5), substr($today, 0, 4) . '-01-01']);
        return array_map(static fn ($r) => ['date' => $r['d'], 'messages' => (int) $r['n'], 'chats' => (int) $r['chats']], $stmt->fetchAll());
    }

    /** @return list<array{date:string,messages:int}> days with messages in $month (YYYY-MM), for the calendar */
    public static function month(int $userId, string $month): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            return [];
        }
        $stmt = Database::pdo()->prepare(
            'SELECT substr(m.sent_at, 1, 10) AS d, COUNT(*) AS n FROM messages m JOIN conversations c ON c.id = m.conversation_id
              WHERE c.user_id = ? AND m.sent_at >= ? AND m.sent_at < ? GROUP BY substr(m.sent_at, 1, 10) ORDER BY d'
        );
        $stmt->execute([$userId, $month . '-01 00:00:00', date('Y-m-01', strtotime($month . '-01 +1 month')) . ' 00:00:00']);
        return array_map(static fn ($r) => ['date' => $r['d'], 'messages' => (int) $r['n']], $stmt->fetchAll());
    }

    public static function valid(string $date): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }
}
