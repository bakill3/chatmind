<?php
declare(strict_types=1);

namespace ChatMind\Chat;

/**
 * Pure, deterministic conversation analytics. No LLM involved, so this runs
 * instantly on import and powers both the Insights tab and the style
 * fingerprint that conditions every generated reply.
 */
final class Analyzer
{
    public const VERSION = 1;

    /** A new "session" starts after this much silence; its first sender initiated it. */
    private const SESSION_GAP = 6 * 3600;
    /** Replies slower than this aren't counted as response time. */
    private const MAX_REPLY_GAP = 12 * 3600;

    private const EMOJI_RE = '/(?:[\x{1F1E6}-\x{1F1FF}]{2}|[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B50}\x{2764}](?:\x{FE0F})?(?:\x{200D}[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}](?:\x{FE0F})?)*)/u';

    private const LAUGH_PATTERNS = [
        'haha' => '/\b(?:ha){2,}h?\b/iu',
        'ahah' => '/\ba(?:ha){2,}\b|\bahah\b/iu',
        'hehe' => '/\b(?:he){2,}\b/iu',
        'kkk' => '/\bk{3,}\b/iu',
        'rsrs' => '/\b(?:rs){2,}\b/iu',
        'lol' => '/\blol\b/iu',
        'lmao' => '/\blmao\b/iu',
        'jaja' => '/\b(?:ja){2,}\b/iu',
    ];

    private const SWEARS = [
        'fuck', 'shit', 'damn', 'wtf', 'bitch', 'crap', 'asshole', 'bullshit',
        'caralho', 'merda', 'foda', 'porra', 'puta', 'crl', 'fdp', 'cabrão', 'cabrao', 'fodasse',
        'mierda', 'joder', 'coño',
    ];

    private const STOPWORDS = [
        // English
        'the', 'and', 'for', 'are', 'but', 'not', 'you', 'all', 'any', 'can', 'had', 'her', 'was', 'one', 'our',
        'out', 'has', 'him', 'his', 'how', 'its', 'let', 'she', 'too', 'use', 'that', 'with', 'have', 'this',
        'will', 'your', 'from', 'they', 'know', 'want', 'been', 'good', 'much', 'some', 'time', 'very', 'when',
        'come', 'here', 'just', 'like', 'long', 'make', 'many', 'more', 'only', 'over', 'such', 'take', 'than',
        'them', 'well', 'were', 'what', 'yeah', 'yes', 'okay', 'also', 'into', 'then', 'there', 'their', 'about',
        'would', 'could', 'should', 'which', 'these', 'those', 'being', 'doing', 'going', 'gonna', 'dont',
        "don't", "i'm", "it's", 'im', 'its', 'thats', "that's", 'did', 'does', 'get', 'got', 'who', 'why', 'now',
        'see', 'way', 'really', 'think', 'still', 'maybe', 'sure', 'right', 'where', 'because', 'after', 'before',
        // Portuguese
        'que', 'não', 'nao', 'uma', 'com', 'para', 'por', 'mas', 'como', 'mais', 'isso', 'esse', 'essa', 'este',
        'esta', 'tem', 'tens', 'ter', 'foi', 'ser', 'são', 'sao', 'está', 'esta', 'estou', 'tás', 'tas', 'vou',
        'vai', 'vais', 'sim', 'também', 'tambem', 'muito', 'já', 'ja', 'ele', 'ela', 'eles', 'elas', 'nós', 'nos',
        'meu', 'minha', 'teu', 'tua', 'seu', 'sua', 'dos', 'das', 'nas', 'nos', 'num', 'numa', 'pois', 'aqui',
        'até', 'ate', 'quando', 'onde', 'porque', 'então', 'entao', 'bem', 'tudo', 'nada', 'fazer', 'pode', 'só',
        'era', 'ainda', 'depois', 'agora', 'hoje', 'acho', 'sei', 'mesmo', 'qual', 'quem', 'lá', 'ali', 'aí',
        // Spanish
        'por', 'pero', 'los', 'las', 'del', 'una', 'para', 'con', 'como', 'más', 'qué', 'esto', 'eso',
    ];

    /** @return array<string,int> stopword lookup (shared with Examples) */
    public static function stopwords(): array
    {
        static $flip = null;
        return $flip ??= array_flip(self::STOPWORDS);
    }

    /**
     * @param list<array{sender:string,body:string,kind:string,sent_at:?string}> $messages
     */
    public static function analyze(array $messages): array
    {
        $stop = array_flip(self::STOPWORDS);
        $people = [];
        $heatmap = array_fill(0, 7, array_fill(0, 24, 0));
        $months = [];
        $days = [];
        $emojiTotals = [];
        $total = 0;
        $media = 0;
        $words = 0;
        $prev = null;
        $prevTs = null;
        $runSender = null;

        $conv = null;
        foreach ($messages as $m) {
            // Optional 'conv' key: messages from several chats in one pass. A new chat
            // starts a new run and never counts as a reply to the previous chat.
            if (isset($m['conv']) && $m['conv'] !== $conv) {
                $conv = $m['conv'];
                $prev = $prevTs = $runSender = null;
            }
            $sender = $m['sender'];
            $p = &$people[$sender];
            $p ??= self::emptyPerson();
            $total++;
            $p['messages']++;
            $ts = $m['sent_at'] ? strtotime($m['sent_at']) : null;

            // Sessions, initiations and reply times
            if ($ts !== null) {
                if ($prevTs === null || $ts - $prevTs >= self::SESSION_GAP) {
                    $p['initiations']++;
                } elseif ($prev !== null && $prev !== $sender) {
                    $delta = $ts - $prevTs;
                    if ($delta >= 0 && $delta <= self::MAX_REPLY_GAP) {
                        $p['_reply_times'][] = $delta;
                    }
                }
                $dow = ((int) date('N', $ts)) - 1;
                $hour = (int) date('G', $ts);
                $heatmap[$dow][$hour]++;
                $month = date('Y-m', $ts);
                $months[$month] = ($months[$month] ?? 0) + 1;
                $day = date('Y-m-d', $ts);
                $days[$day] = ($days[$day] ?? 0) + 1;
                $prevTs = $ts;
            }

            // Bursts: consecutive messages by the same person
            if ($runSender !== $sender) {
                $p['_runs']++;
                $runSender = $sender;
            }
            $prev = $sender;

            if ($m['kind'] === 'media') {
                $p['media']++;
                $media++;
                unset($p);
                continue;
            }
            if ($m['kind'] !== 'text') {
                unset($p);
                continue;
            }

            $body = $m['body'];
            $p['text_messages']++;
            $len = mb_strlen($body);
            $p['chars'] += $len;
            $p['longest'] = max($p['longest'], $len);

            preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\'’\-]*/u', $body, $wm);
            $wc = count($wm[0]);
            $p['words'] += $wc;
            $words += $wc;
            foreach ($wm[0] as $w) {
                $lw = mb_strtolower($w);
                if (mb_strlen($lw) >= 3 && !isset($stop[$lw]) && !is_numeric($lw) && !preg_match('/^(?:ha|he|ah|k|rs)+h?$/u', $lw)) {
                    $p['_words'][$lw] = ($p['_words'][$lw] ?? 0) + 1;
                }
            }
            // Signature phrases: frequent 2-3 word openers
            $lw = array_map('mb_strtolower', array_slice($wm[0], 0, 3));
            if (count($lw) >= 2) {
                $bi = $lw[0] . ' ' . $lw[1];
                $p['_phrases'][$bi] = ($p['_phrases'][$bi] ?? 0) + 1;
            }

            if (preg_match_all(self::EMOJI_RE, $body, $em)) {
                $p['emoji_msgs']++;
                foreach ($em[0] as $e) {
                    $p['_emojis'][$e] = ($p['_emojis'][$e] ?? 0) + 1;
                    $emojiTotals[$e] = ($emojiTotals[$e] ?? 0) + 1;
                }
            }
            foreach (self::LAUGH_PATTERNS as $name => $re) {
                if (preg_match($re, $body)) {
                    $p['_laughs'][$name] = ($p['_laughs'][$name] ?? 0) + 1;
                }
            }
            if (str_contains($body, '?')) {
                $p['questions']++;
            }
            if (str_contains($body, '!')) {
                $p['exclaims']++;
            }
            if (preg_match('/https?:\/\//i', $body)) {
                $p['links']++;
            }
            $first = mb_substr(ltrim($body), 0, 1);
            if ($first !== '' && preg_match('/\p{L}/u', $first)) {
                $p['letter_start']++;
                if (preg_match('/\p{Ll}/u', $first)) {
                    $p['lower_start']++;
                }
            }
            if (preg_match('/\.\s*$/u', $body) && !preg_match('/\.\.\s*$/u', $body)) {
                $p['ends_period']++;
            }
            $lowerBody = mb_strtolower($body);
            foreach (self::SWEARS as $sw) {
                if (preg_match('/(?<![\p{L}])' . preg_quote($sw, '/') . '/u', $lowerBody)) {
                    $p['swears']++;
                    break;
                }
            }
            unset($p);
        }

        foreach ($people as $name => &$p) {
            $p = self::finalizePerson($p);
        }
        unset($p);
        uasort($people, static fn ($a, $b) => $b['messages'] <=> $a['messages']);

        ksort($days);
        arsort($emojiTotals);

        return [
            'version' => self::VERSION,
            'total' => $total,
            'media' => $media,
            'words' => $words,
            'first_at' => self::firstTs($messages),
            'last_at' => self::lastTs($messages),
            'days_active' => count($days),
            'span_days' => $days ? (int) round((strtotime(array_key_last($days)) - strtotime(array_key_first($days))) / 86400) + 1 : 0,
            'busiest_day' => self::busiestDay($days),
            'longest_streak' => self::longestStreak(array_keys($days)),
            'heatmap' => $heatmap,
            'timeline' => self::fillMonths($months),
            'top_emojis' => self::topPairs($emojiTotals, 10),
            'people' => $people,
        ];
    }

    /**
     * Compact description of how one person writes, used by the prompt builder.
     */
    public static function fingerprint(array $stats, string $me): ?array
    {
        $p = $stats['people'][$me] ?? null;
        if (!$p || $p['text_messages'] < 3) {
            return null;
        }
        return [
            'messages' => $p['text_messages'],
            'avg_words' => $p['avg_words'],
            'avg_burst' => $p['avg_burst'],
            'lowercase_start_pct' => $p['lowercase_start_pct'],
            'ends_period_pct' => $p['ends_period_pct'],
            'question_pct' => $p['question_pct'],
            'exclaim_pct' => $p['exclaim_pct'],
            'emoji_pct' => $p['emoji_pct'],
            'top_emojis' => array_column(array_slice($p['top_emojis'], 0, 5), 'k'),
            'laugh' => $p['laugh'],
            'phrases' => array_column(array_slice($p['phrases'], 0, 6), 'k'),
            'swears' => $p['swear_pct'] >= 1,
            'median_reply_s' => $p['median_reply_s'],
        ];
    }

    private static function emptyPerson(): array
    {
        return [
            'messages' => 0, 'text_messages' => 0, 'words' => 0, 'chars' => 0, 'media' => 0,
            'longest' => 0, 'initiations' => 0, 'questions' => 0, 'exclaims' => 0, 'links' => 0,
            'emoji_msgs' => 0, 'letter_start' => 0, 'lower_start' => 0, 'ends_period' => 0, 'swears' => 0,
            '_reply_times' => [], '_runs' => 0, '_words' => [], '_phrases' => [], '_emojis' => [], '_laughs' => [],
        ];
    }

    private static function finalizePerson(array $p): array
    {
        $tm = max(1, $p['text_messages']);
        $times = $p['_reply_times'];
        sort($times);
        $median = $times ? (float) $times[intdiv(count($times), 2)] : null;
        arsort($p['_laughs']);
        $phrases = array_filter($p['_phrases'], static fn ($n) => $n >= 3);

        $out = [
            'messages' => $p['messages'],
            'text_messages' => $p['text_messages'],
            'words' => $p['words'],
            'media' => $p['media'],
            'links' => $p['links'],
            'longest' => $p['longest'],
            'initiations' => $p['initiations'],
            'avg_words' => round($p['words'] / $tm, 1),
            'avg_chars' => round($p['chars'] / $tm),
            'avg_burst' => round($p['messages'] / max(1, $p['_runs']), 2),
            'question_pct' => round(100 * $p['questions'] / $tm),
            'exclaim_pct' => round(100 * $p['exclaims'] / $tm),
            'emoji_pct' => round(100 * $p['emoji_msgs'] / $tm),
            'lowercase_start_pct' => $p['letter_start'] ? round(100 * $p['lower_start'] / $p['letter_start']) : 0,
            'ends_period_pct' => round(100 * $p['ends_period'] / $tm),
            'swear_pct' => round(100 * $p['swears'] / $tm, 1),
            'median_reply_s' => $median,
            'replies_measured' => count($times),
            'laugh' => $p['_laughs'] ? (string) array_key_first($p['_laughs']) : null,
            'top_emojis' => self::topPairs($p['_emojis'], 8),
            'top_words' => self::topPairs($p['_words'], 12),
            'phrases' => self::topPairs($phrases, 8),
        ];
        return $out;
    }

    /** @return list<array{k:string,n:int}> */
    private static function topPairs(array $counts, int $limit): array
    {
        arsort($counts);
        $out = [];
        foreach (array_slice($counts, 0, $limit, true) as $k => $n) {
            $out[] = ['k' => (string) $k, 'n' => (int) $n];
        }
        return $out;
    }

    private static function fillMonths(array $months): array
    {
        if (!$months) {
            return [];
        }
        ksort($months);
        $start = strtotime(array_key_first($months) . '-01');
        $end = strtotime(array_key_last($months) . '-01');
        $out = [];
        for ($t = $start; $t <= $end; $t = strtotime('+1 month', $t)) {
            $k = date('Y-m', $t);
            $out[] = ['month' => $k, 'count' => $months[$k] ?? 0];
            if (count($out) > 240) {
                break;
            }
        }
        return $out;
    }

    private static function busiestDay(array $days): ?array
    {
        if (!$days) {
            return null;
        }
        $max = max($days);
        return ['date' => (string) array_search($max, $days, true), 'count' => $max];
    }

    private static function longestStreak(array $sortedDays): int
    {
        $best = 0;
        $run = 0;
        $prev = null;
        foreach ($sortedDays as $d) {
            $t = strtotime($d);
            $run = ($prev !== null && $t - $prev <= 90000) ? $run + 1 : 1;
            $best = max($best, $run);
            $prev = $t;
        }
        return $best;
    }

    private static function firstTs(array $messages): ?string
    {
        foreach ($messages as $m) {
            if ($m['sent_at']) {
                return $m['sent_at'];
            }
        }
        return null;
    }

    private static function lastTs(array $messages): ?string
    {
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if ($messages[$i]['sent_at']) {
                return $messages[$i]['sent_at'];
            }
        }
        return null;
    }
}
