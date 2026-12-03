<?php
declare(strict_types=1);

namespace ChatMind\Lab;

use ChatMind\Chat\Media;
use ChatMind\Chat\PromptBuilder;
use ChatMind\Database;
use ChatMind\Llm\Client;

/**
 * A frozen, leakage-safe benchmark built from the user's own history.
 *
 * Temporal split: the cutoff is the time of the user's reply at the (1 - test)
 * quantile. Test cases are replies sent after it. Everything learned for the
 * evaluation (judge, global profile) uses only messages sent before it, while
 * each draft still sees the chat's history up to its own turn, exactly as it
 * would have in real use.
 *
 * Cases are stratified into "thin" chats (under 40 messages before the cutoff,
 * where the app has little to learn from) and "rich" chats, with a per-chat cap
 * so one long conversation cannot dominate the score.
 *
 * The dataset is written to storage/lab/ and reused, so later runs are compared
 * on identical cases even while live sync keeps adding messages.
 */
final class Dataset
{
    public const THIN = 40;

    /** Load a frozen dataset, or build it on first use. */
    /**
     * $split "dev": replies between the 85th and 95th time percentile, used while developing.
     * $split "final": the newest 5%, sealed: only for a final comparison, and every use is
     * written to a ledger (see finalUses) so repeated peeking shows up in reports.
     * The judge always trains on messages before the 85th percentile only.
     */
    public static function load(int $userId, int $n, int $seed, ?Client $helper, ?callable $log = null, string $split = 'dev'): array
    {
        $tag = $split === 'final' ? '-final' : '';
        $file = self::dir() . "/dataset-u{$userId}-n{$n}-s{$seed}{$tag}.json";
        if (is_file($file)) {
            return json_decode((string) file_get_contents($file), true);
        }
        $log ??= static fn () => null;
        $chats = self::chats($userId);
        $turns = [];
        foreach ($chats as $cid => $c) {
            foreach (self::bursts($c['msgs'], $c['me']) as $t) {
                if ($t['mine'] && $t['prev'] !== null && $t['at'] !== '' && mb_strlen($t['text']) <= 300) {
                    $turns[] = ['conv' => $cid, 'message_id' => $t['id'], 'at' => $t['at'], 'them' => $t['prev'], 'real' => $t['text']];
                }
            }
        }
        if (count($turns) < 20) {
            throw new \RuntimeException('Not enough replies to build a benchmark (need at least 20).');
        }
        [$cutoff, $sealed] = self::splitTimes(array_column($turns, 'at'));

        // Stratify and cap per chat.
        $before = [];
        foreach ($chats as $cid => $c) {
            $before[$cid] = count(array_filter($c['msgs'], static fn ($m) => (string) $m['sent_at'] < $cutoff));
        }
        $pool = ['thin' => [], 'rich' => []];
        foreach ($turns as $t) {
            $inSplit = $split === 'final' ? $t['at'] >= $sealed : ($t['at'] >= $cutoff && $t['at'] < $sealed);
            if ($inSplit) {
                $t['stratum'] = $before[$t['conv']] < self::THIN ? 'thin' : 'rich';
                $pool[$t['stratum']][] = $t;
            }
        }
        mt_srand($seed);
        $cap = max(3, (int) ceil($n * 0.12));
        $cases = [];
        $perChat = [];
        foreach (['thin' => intdiv($n, 2), 'rich' => $n] as $stratum => $want) {
            $p = $pool[$stratum];
            for ($i = count($p) - 1; $i > 0; $i--) {
                $k = mt_rand(0, $i);
                [$p[$i], $p[$k]] = [$p[$k], $p[$i]];
            }
            foreach ($p as $t) {
                if (count($cases) >= $n || count(array_filter($cases, static fn ($c) => $c['stratum'] === $stratum)) >= $want) {
                    break;
                }
                if (($perChat[$t['conv']] ?? 0) >= $cap) {
                    continue;
                }
                $perChat[$t['conv']] = ($perChat[$t['conv']] ?? 0) + 1;
                $cases[] = $t;
            }
        }

        // Judge training data: whole turns before the cutoff.
        $mine = $others = $contexts = [];
        foreach ($chats as $cid => $c) {
            foreach (self::bursts($c['msgs'], $c['me']) as $t) {
                if ($t['at'] === '' || $t['at'] >= $cutoff || mb_strlen($t['text']) > 300) {
                    continue;
                }
                if ($t['mine']) {
                    $mine[] = $t['text'];
                    if ($t['prev'] !== null) {
                        $contexts[] = ['conv' => $cid, 'message_id' => $t['id']];
                    }
                } else {
                    $others[] = $t['text'];
                }
            }
        }
        $mine = self::sample($mine, 6000, $seed);
        $others = self::sample($others, 6000, $seed + 1);

        $data = [
            'name' => "u{$userId}-n{$n}-s{$seed}{$tag}",
            'split' => $split,
            'user_id' => $userId,
            'created_at' => Database::now(),
            'cutoff' => $cutoff,
            'cases' => $cases,
            'train' => ['mine' => $mine, 'others' => $others, 'naive' => []],
        ];

        if ($helper) {
            // Intent summaries for the "same meaning" track, and naive drafts as judge negatives.
            foreach ($data['cases'] as $i => $c) {
                $log('intent ' . ($i + 1) . '/' . count($data['cases']));
                $data['cases'][$i] += self::intent($helper, $c['real']);
            }
            foreach (self::sample($contexts, 400, $seed + 2) as $i => $ctx) {
                $log('naive negative ' . ($i + 1) . '/400');
                $chat = $chats[$ctx['conv']];
                $before = self::before($chat['msgs'], $ctx['message_id']);
                $data['train']['naive'][] = self::naive($helper, $before, $chat['me'], $i);
            }
        }
        @mkdir(self::dir(), 0700, true);
        file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return $data;
    }

    /** @return array{0:string,1:string} [dev cutoff, sealed cutoff]: 85th and 95th time percentile */
    private static function splitTimes(array $times): array
    {
        sort($times);
        return [$times[(int) floor(0.85 * (count($times) - 1))], $times[(int) floor(0.95 * (count($times) - 1))]];
    }

    /**
     * Fine-tuning data (chat JSONL) from every reply before the dev cutoff, so a LoRA
     * trained on it is never tested on replies it has seen.
     *
     * The adapter's weights are shared by every chat, so anything it memorises can surface
     * anywhere. Left out: excluded and isolated chats, replies holding contact details or
     * account numbers (see private()), and exact duplicates.
     *
     * @param resource $handle
     * @return array{examples:int, cutoff:string, skipped:array{isolated:int, private:int, duplicate:int}}
     */
    public static function exportTraining(int $userId, $handle, int $contextTurns = 8): array
    {
        $chats = self::chats($userId);
        $times = [];
        $all = [];
        foreach ($chats as $cid => $c) {
            $bursts = self::bursts($c['msgs'], $c['me']);
            foreach ($bursts as $i => $t) {
                if ($t['mine'] && $t['prev'] !== null && $t['at'] !== '' && mb_strlen($t['text']) <= 300) {
                    $times[] = $t['at'];
                    $all[] = [$c, $bursts, $i];
                }
            }
        }
        if (count($times) < 20) {
            throw new \RuntimeException('Not enough replies to export (need at least 20).');
        }
        [$cutoff] = self::splitTimes($times);
        $n = 0;
        $skipped = ['isolated' => 0, 'private' => 0, 'duplicate' => 0];
        $seen = [];
        foreach ($all as [$c, $bursts, $i]) {
            if ($bursts[$i]['at'] >= $cutoff) {
                continue;
            }
            if ($c['policy'] === 'isolated') {
                $skipped['isolated']++;
                continue;
            }
            if (self::private($bursts[$i]['text'])) {
                $skipped['private']++;
                continue;
            }
            $me = (string) $c['me'];
            $context = array_map(
                static fn ($b) => ($b['mine'] ? $me . ' (me)' : $b['sender']) . ': ' . self::redact(str_replace("\n", ' / ', $b['text'])),
                array_slice($bursts, max(0, $i - $contextTurns), min($i, $contextTurns))
            );
            $line = json_encode(['messages' => [
                ['role' => 'system', 'content' => "You are {$me}, chatting on " . ($c['title'] !== '' ? "a chat called \"{$c['title']}\"" : 'a messaging app') . ". Reply exactly the way {$me} writes. Separate messages with new lines."],
                ['role' => 'user', 'content' => implode("\n", $context)],
                ['role' => 'assistant', 'content' => $bursts[$i]['text']],
            ]], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
            if (isset($seen[$h = md5($line)])) {
                $skipped['duplicate']++;
                continue;
            }
            $seen[$h] = true;
            fwrite($handle, $line);
            $n++;
        }
        return ['examples' => $n, 'cutoff' => $cutoff, 'skipped' => $skipped];
    }

    /** Email addresses, links, phone or account numbers (7+ digits, IBANs). */
    private const PRIVATE = '/[\w.+-]+@[\w-]+\.[\w.]+|https?:\/\/\S+|www\.\S+|\b[A-Z]{2}\d{2}(?: ?[A-Z0-9]{4}){3,}|\d(?:[ .-]?\d){6,}/u';

    /** A reply holding contact details or account numbers is never trained on. */
    public static function private(string $text): bool
    {
        return (bool) preg_match(self::PRIVATE, $text);
    }

    /** The same details in the context are masked. */
    public static function redact(string $text): string
    {
        return (string) preg_replace(self::PRIVATE, '[…]', $text);
    }

    /** @return array<int, array{me:string, title:string, policy:string, participants:list<string>, msgs:list<array>}> */
    public static function chats(int $userId): array
    {
        $out = [];
        $stmt = Database::pdo()->prepare("SELECT id, me, title, ai_policy, participants_json FROM conversations WHERE user_id = ? AND me IS NOT NULL AND ai_policy <> 'exclude'");
        $stmt->execute([$userId]);
        foreach ($stmt->fetchAll() as $c) {
            $out[(int) $c['id']] = ['me' => $c['me'], 'title' => $c['title'], 'policy' => $c['ai_policy'], 'participants' => json_decode($c['participants_json'], true) ?: [], 'msgs' => []];
        }
        $stmt = Database::pdo()->prepare(
            "SELECT m.id, m.conversation_id, m.sender, m.body, m.kind, m.sent_at FROM messages m
               JOIN conversations c ON c.id = m.conversation_id
              WHERE c.user_id = ? ORDER BY m.conversation_id, COALESCE(m.sent_at, ''), m.id"
        );
        $stmt->execute([$userId]);
        foreach ($stmt->fetchAll() as $m) {
            if (isset($out[(int) $m['conversation_id']])) {
                $out[(int) $m['conversation_id']]['msgs'][] = $m;
            }
        }
        return $out;
    }

    /** Messages of a chat strictly before the message with id $messageId. */
    public static function before(array $msgs, int $messageId): array
    {
        foreach ($msgs as $i => $m) {
            if ((int) $m['id'] === $messageId) {
                return array_slice($msgs, 0, $i);
            }
        }
        return $msgs;
    }

    /**
     * Group consecutive text messages from one sender into turns ("double texts").
     * Each turn knows the text of the turn before it when that came from someone else.
     *
     * @return list<array{id:int, at:string, mine:bool, text:string, prev:?string}>
     */
    public static function bursts(array $msgs, string $me): array
    {
        $out = [];
        $cur = null;
        foreach ($msgs as $m) {
            if ($m['kind'] !== 'text' || trim((string) $m['body']) === '') {
                continue;
            }
            if ($cur !== null && $cur['sender'] === $m['sender']) {
                $cur['text'] .= "\n" . trim($m['body']);
                continue;
            }
            if ($cur !== null) {
                $out[] = $cur;
            }
            $prev = $cur;
            $cur = [
                'id' => (int) $m['id'], 'at' => (string) $m['sent_at'], 'sender' => $m['sender'],
                'mine' => $m['sender'] === $me, 'text' => trim($m['body']),
                'prev' => ($prev !== null && $prev['sender'] !== $m['sender']) ? $prev['text'] : null,
            ];
        }
        if ($cur !== null) {
            $out[] = $cur;
        }
        return $out;
    }

    /**
     * Neutral English description of what the real reply says, for the "same
     * meaning" track: style is then compared with the content held fixed. Cases
     * whose description reuses the reply's own words are marked as leaking.
     */
    private static function intent(Client $helper, string $real): array
    {
        $prompt = [
            ['role' => 'system', 'content' => 'You describe chat messages neutrally.'],
            ['role' => 'user', 'content' => "Message:\n{$real}\n\nDescribe what this message communicates (its meaning and intent) in neutral plain English, at most 12 words. Do not quote it and do not reuse its slang, emoji or distinctive words. Output only the description."],
        ];
        $summary = trim(PromptBuilder::cleanReply($helper->complete($prompt, ['temperature' => 0.2, 'think' => false, 'max_tokens' => 60, 'seed' => 7]), ''));
        return ['intent' => $summary, 'intent_leak' => self::jaccard($summary, $real)];
    }

    /** A deliberately naive imitation: the floor every real pipeline must beat. */
    public static function naive(Client $client, array $before, string $me, int $seed): string
    {
        return PromptBuilder::cleanReply($client->complete(self::naivePrompt($before, $me), ['temperature' => 0.8, 'think' => false, 'max_tokens' => 120, 'seed' => $seed]), $me);
    }

    public static function naivePrompt(array $before, string $me): array
    {
        $lines = [];
        foreach (array_slice(array_values(array_filter($before, static fn ($m) => $m['kind'] === 'text')), -8) as $m) {
            $lines[] = $m['sender'] . ': ' . preg_replace('/\s*\R\s*/u', ' / ', trim((string) $m['body']));
        }
        return [
            ['role' => 'system', 'content' => "You are {$me}, texting. Write only your reply message, nothing else."],
            ['role' => 'user', 'content' => implode("\n", $lines) . "\n\nReply as {$me}."],
        ];
    }

    public static function jaccard(string $a, string $b): float
    {
        $w = static function (string $s): array {
            preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($s), $m);
            return array_unique($m[0]);
        };
        $x = $w($a);
        $y = $w($b);
        return ($x && $y) ? count(array_intersect($x, $y)) / count(array_unique(array_merge($x, $y))) : 0.0;
    }

    /** Record a use of the sealed final split; returns how many times it has been used. */
    public static function useFinal(string $name, string $variant, string $model): int
    {
        $f = self::dir() . '/final-ledger.json';
        $ledger = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
        $ledger[] = ['dataset' => $name, 'variant' => $variant, 'model' => $model, 'at' => Database::now()];
        @mkdir(self::dir(), 0700, true);
        file_put_contents($f, json_encode($ledger, JSON_PRETTY_PRINT));
        return count(array_filter($ledger, static fn ($e) => $e['dataset'] === $name));
    }

    public static function dir(): string
    {
        return Media::root() . '/lab';
    }

    /** Frozen datasets hold real message text: delete them with the account. */
    public static function forget(int $userId): void
    {
        foreach (glob(self::dir() . "/dataset-u{$userId}-*.json") ?: [] as $f) {
            @unlink($f);
        }
    }

    private static function sample(array $xs, int $k, int $seed): array
    {
        mt_srand($seed);
        for ($i = count($xs) - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$xs[$i], $xs[$j]] = [$xs[$j], $xs[$i]];
        }
        return array_slice($xs, 0, $k);
    }
}
