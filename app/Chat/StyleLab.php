<?php
declare(strict_types=1);

namespace ChatMind\Chat;

use ChatMind\Llm\Client;

/**
 * Measuring and training tools for the style clone.
 *
 *  - test():   hides real past replies, generates replies to the same messages with only
 *              the history before them, and scores how close the drafts are to what was
 *              actually sent. Use it to compare models and prompt changes with numbers.
 *  - export(): writes (conversation so far -> your reply) pairs as chat-format JSONL, ready
 *              for LoRA fine-tuning (e.g. Unsloth) so a model learns the voice directly.
 */
final class StyleLab
{
    /**
     * @param list<array{sender:string,body:string,kind:string,sent_at:?string}> $messages chronological
     * @return list<array{index:int, them:string, me:string}> index = position of the reply's first message
     */
    public static function turns(array $messages, string $me): array
    {
        $out = [];
        $prevSender = null;
        $themText = '';
        $meText = '';
        $meStart = null;
        foreach ($messages as $i => $m) {
            if ($m['kind'] !== 'text') {
                continue;
            }
            $mine = $m['sender'] === $me;
            if ($mine) {
                if ($meStart === null && $themText !== '') {
                    $meStart = $i;
                }
                if ($meStart !== null) {
                    $meText .= ($meText === '' ? '' : "\n") . trim($m['body']);
                }
            } else {
                if ($meStart !== null) {
                    $out[] = ['index' => $meStart, 'them' => $themText, 'me' => $meText];
                    $themText = '';
                    $meText = '';
                    $meStart = null;
                }
                $themText = ($prevSender === $m['sender'] && $themText !== '' ? $themText . "\n" : '') . trim($m['body']);
            }
            $prevSender = $m['sender'];
        }
        if ($meStart !== null) {
            $out[] = ['index' => $meStart, 'them' => $themText, 'me' => $meText];
        }
        return array_values(array_filter($out, static fn ($t) => mb_strlen($t['me']) <= 300 && $t['them'] !== ''));
    }

    /**
     * @return array{cases:list<array>, avg_style:float, avg_overlap:float, avg_real_style:float}
     */
    public static function test(array $messages, string $me, array $others, Client $client, int $n = 10): array
    {
        $turns = self::turns($messages, $me);
        $sample = array_slice($turns, -$n);
        $cases = [];
        foreach ($sample as $t) {
            $before = array_slice($messages, 0, $t['index']);
            $fp = Analyzer::fingerprint(Analyzer::analyze($before), $me);
            $vocab = PromptBuilder::vocabulary($before, $me);
            $lastThem = (string) (preg_split('/\R/u', $t['them']) ?: [''])[count(preg_split('/\R/u', $t['them']) ?: ['']) - 1];
            $prompt = PromptBuilder::build([
                'me' => $me, 'others' => $others,
                'similar' => Examples::similar($t['them'], Examples::pairs($before, $me), 6),
                'sensitive' => PromptBuilder::isSensitive($t['them']), 'rejected' => [],
                'fingerprint' => $fp, 'global_fingerprint' => null, 'persona' => null, 'profile' => null,
                'history' => array_slice($before, -200), 'approved' => [], 'approved_elsewhere' => [],
                'incoming' => '', 'intent' => '', 'tone' => 'match', 'length' => 'match', 'allow_swear' => true, 'personas' => [],
            ]);
            $draft = PromptBuilder::polish(PromptBuilder::cleanReply($client->complete($prompt, ['temperature' => 0.7, 'think' => false]), $me), $fp);
            $cases[] = [
                'them' => $lastThem,
                'real' => $t['me'],
                'draft' => $draft,
                'style' => PromptBuilder::styleScore($draft, $fp, $vocab),
                'real_style' => PromptBuilder::styleScore($t['me'], $fp, $vocab),
                'overlap' => self::overlap($draft, $t['me']),
            ];
        }
        $avg = static fn (string $k) => $cases ? round(array_sum(array_column($cases, $k)) / count($cases), 1) : 0.0;
        return ['cases' => $cases, 'avg_style' => $avg('style'), 'avg_real_style' => $avg('real_style'), 'avg_overlap' => $avg('overlap')];
    }

    /** Write chat-format JSONL training examples. Returns the number of examples. */
    public static function export(array $messages, string $me, $handle, int $contextTurns = 8): int
    {
        $count = 0;
        foreach (self::turns($messages, $me) as $t) {
            $context = array_slice(array_values(array_filter(array_slice($messages, 0, $t['index']), static fn ($m) => $m['kind'] === 'text')), -$contextTurns);
            $transcript = implode("\n", array_map(static fn ($m) => ($m['sender'] === $me ? $me . ' (me)' : $m['sender']) . ': ' . trim(preg_replace('/\s*\R\s*/u', ' / ', $m['body']) ?? ''), $context));
            fwrite($handle, json_encode(['messages' => [
                ['role' => 'system', 'content' => "You are {$me}. Reply exactly the way {$me} writes."],
                ['role' => 'user', 'content' => $transcript],
                ['role' => 'assistant', 'content' => $t['me']],
            ]], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
            $count++;
        }
        return $count;
    }

    /** Word overlap (Jaccard, 0-100) between a draft and the real reply. */
    private static function overlap(string $a, string $b): float
    {
        $words = static function (string $s): array {
            preg_match_all('/\p{L}[\p{L}\'’]*/u', mb_strtolower($s), $m);
            return array_unique($m[0]);
        };
        $x = $words($a);
        $y = $words($b);
        if (!$x || !$y) {
            return 0.0;
        }
        return round(100 * count(array_intersect($x, $y)) / count(array_unique(array_merge($x, $y))), 1);
    }
}
