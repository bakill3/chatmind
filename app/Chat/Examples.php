<?php
declare(strict_types=1);

namespace ChatMind\Chat;

/**
 * Finds how the user actually replied to messages similar to the one they're
 * answering now. A reply to "could we be together?" should be modeled on past
 * replies to personal questions, not on the last five jokes in the chat.
 *
 * Plain TF-IDF over the user's own history: no embedding model to install,
 * fast enough for tens of thousands of messages.
 */
final class Examples
{
    private const MAX_REPLY_CHARS = 400;

    /**
     * Turn a chronological message list into (them -> me) exchanges.
     * Consecutive messages from one side are joined, the way people double-text.
     *
     * @return list<array{them:string, me:string}>
     */
    public static function pairs(array $messages, string $me): array
    {
        $turns = [];
        foreach ($messages as $m) {
            if (($m['kind'] ?? 'text') !== 'text' || trim((string) $m['body']) === '') {
                continue;
            }
            $mine = $m['sender'] === $me;
            $last = count($turns) - 1;
            if ($last >= 0 && $turns[$last]['mine'] === $mine) {
                $turns[$last]['text'] .= "\n" . trim($m['body']);
            } else {
                $turns[] = ['mine' => $mine, 'text' => trim($m['body'])];
            }
        }
        $pairs = [];
        for ($i = 1; $i < count($turns); $i++) {
            if ($turns[$i]['mine'] && !$turns[$i - 1]['mine'] && mb_strlen($turns[$i]['text']) <= self::MAX_REPLY_CHARS) {
                $pairs[] = ['them' => self::tail($turns[$i - 1]['text']), 'me' => $turns[$i]['text']];
            }
        }
        return $pairs;
    }

    /**
     * Most similar past exchanges to $query, best first.
     *
     * @param list<array{them:string, me:string}> $pairs
     * @return list<array{them:string, me:string, score:float}>
     */
    public static function similar(string $query, array $pairs, int $k = 5): array
    {
        $q = self::terms($query);
        if (!$q || !$pairs) {
            return [];
        }
        $docs = [];
        $df = [];
        foreach ($pairs as $i => $p) {
            $t = self::terms($p['them']);
            $docs[$i] = $t;
            foreach (array_keys($t) as $term) {
                $df[$term] = ($df[$term] ?? 0) + 1;
            }
        }
        $n = count($pairs);
        $idf = static fn (string $term) => log(1 + $n / (1 + ($df[$term] ?? 0)));
        $qv = [];
        foreach ($q as $term => $tf) {
            $qv[$term] = $tf * $idf($term);
        }
        $qn = sqrt(array_sum(array_map(static fn ($v) => $v * $v, $qv))) ?: 1.0;

        $scores = [];
        foreach ($docs as $i => $terms) {
            $dot = 0.0;
            $dn = 0.0;
            foreach ($terms as $term => $tf) {
                $w = $tf * $idf($term);
                $dn += $w * $w;
                if (isset($qv[$term])) {
                    $dot += $w * $qv[$term];
                }
            }
            if ($dot > 0) {
                $scores[$i] = $dot / ($qn * (sqrt($dn) ?: 1.0));
            }
        }
        arsort($scores);
        $out = [];
        $seen = [];
        foreach ($scores as $i => $score) {
            $key = mb_strtolower($pairs[$i]['me']);
            // Weak matches teach the wrong situation; better no example than a misleading one.
            if (isset($seen[$key]) || $score < 0.15) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $pairs[$i] + ['score' => round($score, 3)];
            if (count($out) >= $k) {
                break;
            }
        }
        return $out;
    }

    /** @return array<string,int> term frequencies, stopwords removed */
    private static function terms(string $text): array
    {
        preg_match_all('/\p{L}[\p{L}\'’]+/u', mb_strtolower($text), $m);
        $stop = Analyzer::stopwords();
        $out = [];
        foreach ($m[0] as $w) {
            if (mb_strlen($w) < 3 || isset($stop[$w])) {
                continue;
            }
            $out[$w] = ($out[$w] ?? 0) + 1;
        }
        return $out;
    }

    /** Long incoming turns: keep the end, which is what the reply answers. */
    private static function tail(string $text): string
    {
        return mb_strlen($text) > 300 ? '…' . mb_substr($text, -300) : $text;
    }
}
