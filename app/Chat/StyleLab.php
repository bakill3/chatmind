<?php
declare(strict_types=1);

namespace ChatMind\Chat;


/**
 * Training-data tools for the style clone (benchmarks live in app/Lab).
 *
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
}
