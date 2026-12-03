<?php
declare(strict_types=1);

namespace ChatMind\Lab;

use ChatMind\Chat\Analyzer;
use ChatMind\Chat\Dialect;
use ChatMind\Chat\Drafter;
use ChatMind\Chat\Examples;
use ChatMind\Chat\Profile;
use ChatMind\Chat\PromptBuilder;
use ChatMind\Database;
use ChatMind\Llm\Client;

/**
 * Runs one pipeline variant over a frozen dataset, scores every draft and stores
 * the run so that variants can be compared case by case and judged blind.
 *
 * Two tracks per case:
 *   open    the draft must decide what to say: measures behaviour + style
 *   intent  the draft gets a neutral description of what was actually said:
 *           content is held fixed, so differences are style
 *
 * Headline metric: judge AUC between the real replies and the drafts for the same
 * messages. 0.5 = the judge cannot tell them apart. Lower is better.
 */
final class Runner
{
    public const VARIANTS = ['naive', 'full', 'no-retrieval', 'no-habits', 'no-polish', 'no-retry', 'v2', 'v2-rerank', 'v2-rerank-no-crosschat', 'v3', 'v3-rerank', 'v4-rerank'];

    /** Words and phrases chat models overuse; flagged only if the user rarely writes them. */
    private const AI_TELLS = [
        'let me know', 'sounds great', 'sounds good!', 'absolutely', "i'd love to", 'i hope', 'feel free', 'no worries!',
        'of course!', 'how about you', 'what about you', 'glad to hear', 'that sounds', 'definitely!', '—', 'just checking',
        'com certeza', 'espero que', 'fico feliz', 'parece ótimo', 'não hesites', 'claro!', 'e tu?',
    ];

    public static function run(int $userId, array $data, string $variant, Client $client, array $opt = [], ?callable $log = null): array
    {
        $log ??= static fn () => null;
        $chats = Dataset::chats($userId);
        $judge = self::judge($data);
        // Second judge on word features only: shares no character n-grams with the reranker,
        // so a gain that only fools character statistics shows up as a gap between the two.
        $judgeW = self::judge($data, ['w']);
        $nCands = max(2, (int) ($opt['cands'] ?? 4));
        $globalFp = Profile::measure($userId, $data['cutoff'])['fingerprint'];
        $tracks = $opt['tracks'] ?? ['open', 'intent'];
        // v2 = cross-chat style examples + copy stripping; "-rerank" adds 4 candidates
        // ranked by a separate character-level scorer; "-no-X" switches a stage off.
        // v3 = v2 + a reply-shape target (lines and length of the user's answers to similar
        // messages). Older variants keep that stage off so their numbers stay comparable.
        // v4 = v3 + candidates in a dialect the user does not write (Brazilian slips for a
        // European Portuguese speaker) ranked last.
        $v4 = str_starts_with($variant, 'v4');
        $v3 = $v4 || str_starts_with($variant, 'v3');
        $v2 = $v3 || str_starts_with($variant, 'v2');
        $ablate = $v2 ? (preg_match('/-no-([a-z]+)$/', $variant, $mm) ? [$mm[1]] : []) : (str_starts_with($variant, 'no-') ? [substr($variant, 3)] : []);
        if (!$v3) {
            $ablate[] = 'shape';
        }
        if (!$v4) {
            $ablate[] = 'dialect';
            $ablate[] = 'grounding';
        }
        $dialect = Dialect::rates($data['train']['mine']);
        $rerank = str_contains($variant, 'rerank') ? self::reranker($data) : null;
        $pools = $v2 ? self::pools($chats, $data['cutoff']) : [];
        $seed = (int) ($opt['seed'] ?? 7);

        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO eval_runs (user_id, dataset, variant, model, config_json, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$userId, $data['name'], $variant, $client->model(), json_encode(['tracks' => $tracks, 'seed' => $seed, 'cutoff' => $data['cutoff'], 'temperature' => 0.8]), Database::now()]);
        $runId = (int) $pdo->lastInsertId();
        $insert = $pdo->prepare('INSERT INTO eval_cases (run_id, conversation_id, message_id, track, stratum, them, real_reply, draft, context_json, metrics_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $mineRate = self::tellRates($data['train']['mine']);

        $i = 0;
        foreach ($data['cases'] as $c) {
            $i++;
            $chat = $chats[$c['conv']] ?? null;
            if ($chat === null) {
                continue; // conversation deleted since the dataset was frozen
            }
            $before = Dataset::before($chat['msgs'], (int) $c['message_id']);
            $me = $chat['me'];
            foreach ($tracks as $track) {
                $intent = '';
                if ($track === 'intent') {
                    if (($c['intent'] ?? '') === '' || ($c['intent_leak'] ?? 1) > 0.5) {
                        continue;
                    }
                    $intent = $c['intent'];
                }
                $log("{$variant} {$track} {$i}/" . count($data['cases']));
                $t0 = microtime(true);
                $attempts = 1;
                $cands = [];
                try {
                    if ($variant === 'naive') {
                        $prompt = Dataset::naivePrompt($before, $me);
                        if ($intent !== '') {
                            $prompt[1]['content'] .= "\nWhat you want to say: {$intent}";
                        }
                        $draft = PromptBuilder::cleanReply($client->complete($prompt, ['temperature' => 0.8, 'think' => false, 'max_tokens' => 120, 'seed' => $seed]), $me);
                    } else {
                        $d = Drafter::prepare([
                            'me' => $me,
                            'others' => array_values(array_filter($chat['participants'], static fn ($n) => $n !== $me)),
                            'all' => $before,
                            'intent' => $intent,
                            'chat_fp' => Analyzer::fingerprint(Analyzer::analyze($before), $me),
                            'global_fp' => $globalFp,
                            'ablate' => $ablate,
                            'pool' => $v2 ? self::poolExcept($pools, (int) $c['conv']) : [],
                            'dialect' => $dialect,
                        ]);
                        $out = $rerank
                            ? Drafter::best($client, $d, 0.8, $nCands, static fn (string $t) => $rerank->prob($t), ['seed' => $seed])
                            : Drafter::write($client, $d, 0.8, null, null, ['seed' => $seed]);
                        $draft = $out['reply'];
                        $attempts = $out['attempts'];
                        $cands = $out['candidates'] ?? [];
                    }
                } catch (\RuntimeException $e) {
                    $draft = '';
                }
                $context = array_slice(array_values(array_filter($before, static fn ($m) => $m['kind'] === 'text')), -6);
                $m = self::metrics($judge, $draft, $c['real'], $c['them'], $intent, $context, $mineRate) + ['dialect' => Dialect::foreign($draft, $dialect) ? 1 : 0];
                $m += ['latency_ms' => (int) round(1000 * (microtime(true) - $t0)), 'attempts' => $attempts];
                $m['p_draft_w'] = $draft === '' ? 0.0 : round($judgeW->prob($draft), 4);
                $m['p_real_w'] = round($judgeW->prob($c['real']), 4);
                // Every candidate with its ranker score and both judges' view, in generation
                // order: best-of-k for any k <= n, and pools across models, can be simulated offline.
                $m['cands'] = array_map(static fn ($x) => ['i' => $x['i'] ?? 0, 'r' => $x['reply'], 's' => round((float) $x['score'], 4),
                    'j' => round($judge->prob($x['reply']), 4), 'w' => round($judgeW->prob($x['reply']), 4)], $cands);
                $insert->execute([
                    $runId, $c['conv'], $c['message_id'], $track, $c['stratum'], $c['them'], $c['real'], $draft,
                    json_encode(array_map(static fn ($x) => ['sender' => $x['sender'], 'mine' => $x['sender'] === $me, 'body' => $x['body']], $context), JSON_UNESCAPED_UNICODE),
                    json_encode($m),
                ]);
            }
        }

        $summary = self::summarize($runId);
        $summary['judge'] = self::validity($judge, $data, $chats);
        $pdo->prepare('UPDATE eval_runs SET summary_json = ? WHERE id = ?')->execute([json_encode($summary), $runId]);
        return ['run_id' => $runId] + $summary;
    }

    /**
     * Production-style reranker: character + shape features only, trained on the user's
     * pre-cutoff messages against other people's. It never sees naive drafts or word
     * features, so it is a different model from the evaluation judge; a gain it brings
     * is not the judge grading its own preferences.
     */
    public static function reranker(array $data): Judge
    {
        $mine = $data['train']['mine'];
        $others = $data['train']['others'];
        $samples = [];
        foreach ($mine as $t) {
            $samples[] = [$t, 1, 1.0];
        }
        foreach ($others as $t) {
            $samples[] = [$t, 0, count($mine) / max(1, count($others))];
        }
        return Judge::train($samples, 23, ['c', 's']);
    }

    /** Per-chat (them -> me) pairs from before the cutoff, for cross-chat retrieval. */
    public static function pools(array $chats, string $cutoff): array
    {
        $out = [];
        foreach ($chats as $id => $chat) {
            $msgs = array_values(array_filter($chat['msgs'], static fn ($m) => ($m['sent_at'] ?? '') !== '' && $m['sent_at'] < $cutoff));
            $out[$id] = array_map(static fn ($p) => $p + ['conv' => $id], Examples::pairs($msgs, $chat['me']));
        }
        return $out;
    }

    private static function poolExcept(array $pools, int $conv): array
    {
        $all = [];
        foreach ($pools as $id => $pairs) {
            if ($id !== $conv) {
                array_push($all, ...$pairs);
            }
        }
        return $all;
    }

    /** Train the authorship judge on pre-cutoff data only. */
    public static function judge(array $data, array $groups = ['c', 'w', 's']): Judge
    {
        $mine = $data['train']['mine'];
        $others = $data['train']['others'];
        $naive = array_values(array_filter($data['train']['naive'], static fn ($t) => $t !== ''));
        $nm = max(1, count($mine));
        $samples = [];
        foreach ($mine as $t) {
            $samples[] = [$t, 1, 1.0];
        }
        $wo = $naive ? 0.6 : 1.0;
        foreach ($others as $t) {
            $samples[] = [$t, 0, $wo * $nm / max(1, count($others))];
        }
        foreach ($naive as $t) {
            $samples[] = [$t, 0, 0.4 * $nm / count($naive)];
        }
        return Judge::train($samples, $groups === ['c', 'w', 's'] ? 11 : 13, $groups);
    }

    /** Per-case metrics. Higher p_draft is better, everything else is an error rate. */
    public static function metrics(Judge $judge, string $draft, string $real, string $them, string $intent, array $context, array $mineRate): array
    {
        $lines = static fn (string $s) => substr_count(trim($s), "\n") + 1;
        $unsupported = Drafter::unsupported($draft, implode(' ', array_column($context, 'body')) . ' ' . $them . ' ' . $intent);
        $lower = mb_strtolower($draft);
        $tells = array_values(array_filter(array_keys($mineRate), static fn ($p) => $mineRate[$p] < 0.002 && str_contains($lower, $p)));
        return [
            'p_draft' => $draft === '' ? 0.0 : round($judge->prob($draft), 4),
            'p_real' => round($judge->prob($real), 4),
            'len_err' => round(abs(log((mb_strlen($draft) + 1) / (mb_strlen($real) + 1))), 3),
            'lines_match' => $lines($draft) === $lines($real) ? 1 : 0,
            'echo' => PromptBuilder::echoes($draft, $them) ? 1 : 0,
            'unsupported' => $unsupported ? 1 : 0,
            'ai_tells' => $tells ? 1 : 0,
            'empty' => $draft === '' ? 1 : 0,
        ];
    }

    public static function summarize(int $runId): array
    {
        $rows = self::cases($runId);
        $out = ['cases' => count($rows)];
        foreach (['all' => null, 'open' => 'open', 'intent' => 'intent'] as $label => $track) {
            $rs = array_values(array_filter($rows, static fn ($r) => $track === null || $r['track'] === $track));
            if (!$rs) {
                continue;
            }
            $pr = array_map(static fn ($r) => (float) $r['m']['p_real'], $rs);
            $pd = array_map(static fn ($r) => (float) $r['m']['p_draft'], $rs);
            // A draft "passes" if the judge rates it at least as human as the median real reply.
            $tau = Stats::median($pr);
            $col = static fn (string $k) => array_map(static fn ($r) => (float) $r['m'][$k], $rs);
            $s = [
                'n' => count($rs),
                'auc' => Stats::pairedAuc($pr, $pd),
                'pass' => Stats::mean(array_map(static fn ($p) => $p >= $tau ? 1.0 : 0.0, $pd)),
                'p_draft' => Stats::mean($pd),
                'p_real' => Stats::mean($pr),
                'len_err' => Stats::mean($col('len_err')),
                'lines_match' => Stats::mean($col('lines_match')),
                'echo' => Stats::mean($col('echo')),
                'unsupported' => Stats::mean($col('unsupported')),
                'ai_tells' => Stats::mean($col('ai_tells')),
                'dialect' => Stats::mean(array_map(static fn ($r) => (float) ($r['m']['dialect'] ?? 0), $rs)),
                'latency_ms' => Stats::median($col('latency_ms')),
            ];
            if (isset($rs[0]['m']['p_draft_w'])) {
                $s['auc_w'] = Stats::pairedAuc($col('p_real_w'), $col('p_draft_w'));
            }
            foreach (['thin', 'rich'] as $st) {
                $sub = array_values(array_filter($rs, static fn ($r) => $r['stratum'] === $st));
                if (count($sub) >= 5) {
                    $s['auc_' . $st] = Stats::pairedAuc(array_map(static fn ($r) => (float) $r['m']['p_real'], $sub), array_map(static fn ($r) => (float) $r['m']['p_draft'], $sub));
                }
            }
            $out[$label] = $s;
        }
        return $out;
    }

    /**
     * Compare two runs on the cases they share. A difference counts only if its
     * 95% interval excludes zero.
     */
    public static function compare(int $a, int $b): array
    {
        $ra = [];
        foreach (self::cases($a) as $r) {
            $ra[$r['message_id'] . '|' . $r['track']] = $r;
        }
        $pa = $pb = $pa2 = $pb2 = $la = $lb = [];
        foreach (self::cases($b) as $r) {
            $k = $r['message_id'] . '|' . $r['track'];
            if (!isset($ra[$k])) {
                continue;
            }
            $pa[] = (float) $ra[$k]['m']['p_draft'];
            $pb[] = (float) $r['m']['p_draft'];
            $la[] = (float) $ra[$k]['m']['len_err'];
            $lb[] = (float) $r['m']['len_err'];
            $pa2[] = (float) $ra[$k]['m']['p_real'];
        }
        return [
            'shared' => count($pa),
            'p_draft_diff' => Stats::pairedDiff($pa, $pb),
            'len_err_diff' => Stats::pairedDiff($la, $lb),
            'auc_a' => Stats::pairedAuc($pa2, $pa),
            'auc_b' => Stats::pairedAuc($pa2, $pb),
        ];
    }

    /** Human blind judgments for a run: accuracy at spotting the real reply. */
    public static function human(int $runId): array
    {
        $stmt = Database::pdo()->prepare('SELECT j.choice, j.correct, j.sendable, j.issues, c.track FROM eval_judgments j JOIN eval_cases c ON c.id = j.case_id WHERE c.run_id = ?');
        $stmt->execute([$runId]);
        $rows = $stmt->fetchAll();
        $decided = array_values(array_filter($rows, static fn ($r) => $r['correct'] !== null));
        $right = count(array_filter($decided, static fn ($r) => (int) $r['correct'] === 1));
        $rated = array_values(array_filter($rows, static fn ($r) => $r['sendable'] !== null));
        $issues = [];
        foreach ($rated as $r) {
            foreach (array_filter(explode(',', (string) $r['issues'])) as $i) {
                $issues[$i] = ($issues[$i] ?? 0) + 1;
            }
        }
        arsort($issues);
        return [
            'judged' => count($rows),
            'unsure' => count($rows) - count($decided),
            'accuracy' => Stats::wilson($right, count($decided)),
            // The goal that matters: would the user actually send it (as is, or after a small edit)?
            'rated' => count($rated),
            'send_as_is' => Stats::wilson(count(array_filter($rated, static fn ($r) => $r['sendable'] === 'as_is')), count($rated)),
            'sendable' => Stats::wilson(count(array_filter($rated, static fn ($r) => $r['sendable'] !== 'no')), count($rated)),
            'issues' => $issues,
        ];
    }

    /**
     * Head-to-head: in how many duels between two runs each one's draft was preferred.
     *
     * @return array{duels:int, a:int, b:int, tie:int, b_share:array}
     */
    public static function duels(int $runA, int $runB): array
    {
        [$runA, $runB] = [min($runA, $runB), max($runA, $runB)];
        $stmt = Database::pdo()->prepare(
            'SELECT d.winner FROM eval_duels d JOIN eval_cases a ON a.id = d.case_a JOIN eval_cases b ON b.id = d.case_b WHERE a.run_id = ? AND b.run_id = ?'
        );
        $stmt->execute([$runA, $runB]);
        $w = array_count_values($stmt->fetchAll(\PDO::FETCH_COLUMN)) + ['a' => 0, 'b' => 0, 'tie' => 0];
        // Ties count as half a win each, so b_share is "how often B's draft is the one to send".
        $n = $w['a'] + $w['b'] + $w['tie'];
        return ['duels' => $n, 'a' => $w['a'], 'b' => $w['b'], 'tie' => $w['tie'],
            'b_share' => Stats::wilson((int) round($w['b'] + $w['tie'] / 2), $n)];
    }

    /** @return list<array> cases of a run with decoded metrics */
    /**
     * Offline best-of-k from stored candidates (no new generation): for k = 1..n, pick
     * among the first k candidates by ranker score and report both judges' AUC. With
     * several runs (one per model) on the same dataset, also pools their candidates.
     *
     * @param list<int> $runIds
     */
    public static function bestOfK(array $runIds, string $track = 'open'): array
    {
        $byCase = [];
        $real = [];
        foreach ($runIds as $rid) {
            foreach (self::cases($rid) as $r) {
                if ($r['track'] !== $track || empty($r['m']['cands'])) {
                    continue;
                }
                $key = $r['message_id'];
                $real[$key] = [(float) $r['m']['p_real'], (float) ($r['m']['p_real_w'] ?? 0)];
                $cs = $r['m']['cands'];
                usort($cs, static fn ($a, $b) => ($a['i'] ?? 0) <=> ($b['i'] ?? 0));
                $byCase[$key][$rid] = $cs;
            }
        }
        // Only cases every run has, so the comparison is paired.
        $byCase = array_filter($byCase, static fn ($v) => count($v) === count($runIds));
        $pick = static function (array $pool): array {
            usort($pool, static fn ($a, $b) => $b['s'] <=> $a['s']);
            return $pool[0];
        };
        $out = ['cases' => count($byCase)];
        // Cases where some candidates failed their checks have fewer: they use all they have.
        $maxK = max(array_map(static fn ($v) => max(array_map('count', $v)), $byCase ?: [[[]]]));
        foreach ($runIds as $rid) {
            for ($k = 1; $k <= $maxK; $k++) {
                $pr = $pd = $prw = $pdw = [];
                foreach ($byCase as $key => $runs) {
                    $c = $pick(array_slice($runs[$rid], 0, $k));
                    [$pr[], $prw[]] = $real[$key];
                    $pd[] = $c['j'];
                    $pdw[] = $c['w'];
                }
                $out['runs'][$rid][$k] = ['auc' => Stats::auc($pr, $pd), 'auc_w' => Stats::auc($prw, $pdw)];
            }
        }
        if (count($runIds) > 1) {
            // Pool: the first k candidates of every model together, ranked by the same scorer.
            for ($k = 1; $k <= $maxK; $k++) {
                $pr = $pd = $prw = $pdw = [];
                foreach ($byCase as $key => $runs) {
                    $pool = [];
                    foreach ($runs as $cs) {
                        array_push($pool, ...array_slice($cs, 0, $k));
                    }
                    $c = $pick($pool);
                    [$pr[], $prw[]] = $real[$key];
                    $pd[] = $c['j'];
                    $pdw[] = $c['w'];
                }
                $out['pool'][$k] = ['auc' => Stats::auc($pr, $pd), 'auc_w' => Stats::auc($prw, $pdw), 'total' => $k * count($runIds)];
            }
        }
        return $out;
    }

    public static function cases(int $runId): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM eval_cases WHERE run_id = ? ORDER BY id');
        $stmt->execute([$runId]);
        return array_map(static fn ($r) => $r + ['m' => json_decode($r['metrics_json'], true)], $stmt->fetchAll());
    }

    /**
     * How trustworthy is the judge? AUC on messages it never saw: the user's real
     * test replies against other people's messages sent after the cutoff.
     */
    private static function validity(Judge $judge, array $data, array $chats): array
    {
        $real = array_map(static fn ($c) => $judge->prob($c['real']), $data['cases']);
        $others = [];
        foreach ($chats as $c) {
            foreach (Dataset::bursts($c['msgs'], $c['me']) as $t) {
                if (!$t['mine'] && $t['at'] >= $data['cutoff'] && mb_strlen($t['text']) <= 300) {
                    $others[] = $t['text'];
                }
            }
        }
        mt_srand(5);
        shuffle($others);
        $po = array_map(static fn ($t) => $judge->prob($t), array_slice($others, 0, 1500));
        return ['auc_vs_other_people' => round(Stats::auc($real, $po), 3), 'held_out_others' => count($po)];
    }

    /** @return array<string,float> how often the user writes each AI-tell phrase */
    private static function tellRates(array $mine): array
    {
        $n = max(1, count($mine));
        $rates = [];
        foreach (self::AI_TELLS as $p) {
            $rates[$p] = count(array_filter($mine, static fn ($t) => str_contains(mb_strtolower($t), $p))) / $n;
        }
        return $rates;
    }
}
