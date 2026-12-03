<?php
declare(strict_types=1);

namespace ChatMind\Chat;

use ChatMind\Llm\Client;
use RuntimeException;

/**
 * The reply pipeline, shared by Reply Studio and the evaluation lab so that
 * benchmarks measure exactly the code users run.
 *
 *   prepare()  pick what is being answered, retrieve past exchanges, choose the
 *              habits profile and build the prompt
 *   write()    generate, check the draft (echo, copied notes, tone on personal
 *              messages) and retry once, then match surface habits
 *
 * Each stage can be switched off with 'ablate' to measure what it contributes:
 * retrieval, habits, polish, retry.
 */
final class Drafter
{
    /** Drafts ranked per reply (docs/evaluation.md: 4 beat 3, 6 adds little for ~0.4 s each). */
    public const CANDIDATES = 4;

    public const STAGES = ['retrieval', 'habits', 'polish', 'retry'];

    /**
     * @param array{
     *   me:string, others:list<string>, all:list<array>, incoming?:string, intent?:string,
     *   chat_fp?:?array, global_fp?:?array, persona?:?array, profile?:?array,
     *   approved?:list<array>, rejected?:list<array>, approved_elsewhere?:list<array>,
     *   tone?:string, length?:string, allow_swear?:bool, personas?:list<array>, ablate?:list<string>
     * } $in  'all' is the chat so far, chronological, oldest first
     */
    public static function prepare(array $in): array
    {
        $me = $in['me'];
        $all = $in['all'];
        $off = array_flip($in['ablate'] ?? []);
        $history = array_slice($all, -200);
        $incoming = trim((string) ($in['incoming'] ?? ''));
        $intent = trim((string) ($in['intent'] ?? ''));

        // What is being answered: the pasted message, or the latest one from them.
        $answering = $incoming;
        for ($i = count($history) - 1; $answering === '' && $i >= 0; $i--) {
            if ($history[$i]['sender'] !== $me && ($history[$i]['kind'] === 'text' || (string) ($history[$i]['transcript'] ?? '') !== '')) {
                $answering = Memory::shown($history[$i]); // a voice note is answered by what it says
            }
        }

        // Everything the other side wrote recently: drafts must never repeat these lines.
        $theirs = [];
        foreach (array_slice($history, -30) as $m) {
            if ($m['sender'] !== $me && $m['kind'] === 'text') {
                foreach (preg_split('/\R/u', (string) $m['body']) ?: [] as $line) {
                    $k = self::norm($line);
                    if (mb_strlen($k) >= 4) {
                        $theirs[$k] = true;
                    }
                }
            }
        }

        // Layered retrieval: this chat first; thin chats borrow from the user's other chats,
        // as style-only examples (masked, labelled, never as facts).
        $similar = isset($off['retrieval']) ? [] : Examples::similar($answering, Examples::pairs($all, $me), 6);
        $elsewhere = [];
        if (!isset($off['retrieval']) && !isset($off['crosschat']) && !empty($in['pool']) && count($similar) < 4) {
            $elsewhere = array_map(
                static fn ($p) => ['them' => Privacy::mask($p['them']), 'me' => Privacy::mask($p['me'])] + $p,
                Examples::similar($answering, $in['pool'], 6 - count($similar))
            );
        }
        // How long, and in how many separate messages, the user answered the most similar
        // messages: a concrete target instead of a vague 'you may split into lines'.
        $shape = isset($off['shape']) ? null : self::shape(array_merge($similar, $elsewhere));
        $chatFp = isset($off['habits']) ? null : ($in['chat_fp'] ?? null);
        $globalFp = isset($off['habits']) ? null : ($in['global_fp'] ?? null);
        $sensitive = PromptBuilder::isSensitive($answering);
        $length = (string) ($in['length'] ?? 'match');

        $prompt = PromptBuilder::build([
            'me' => $me,
            'others' => $in['others'],
            'similar' => $similar,
            'similar_elsewhere' => $elsewhere,
            'sensitive' => $sensitive,
            'rejected' => $in['rejected'] ?? [],
            'fingerprint' => $chatFp,
            'global_fingerprint' => $globalFp,
            'persona' => $in['persona'] ?? null,
            'profile' => $in['profile'] ?? null,
            'history' => $history,
            'approved' => $in['approved'] ?? [],
            'approved_elsewhere' => $in['approved_elsewhere'] ?? [],
            'incoming' => $incoming,
            'intent' => $intent,
            'tone' => (string) ($in['tone'] ?? 'match'),
            'length' => in_array($length, PromptBuilder::LENGTHS, true) ? $length : 'match',
            'allow_swear' => !empty($in['allow_swear']),
            'personas' => $in['personas'] ?? [],
            'shape' => $shape,
        ]);

        return [
            'me' => $me,
            'prompt' => $prompt,
            'answering' => $answering,
            'theirs' => $theirs,
            'intent' => $intent,
            'sensitive' => $sensitive,
            'similar' => $similar,
            'elsewhere' => count($elsewhere),
            // Thin chats are judged against the cross-chat profile, like the prompt uses.
            'style_fp' => ($chatFp && $chatFp['messages'] >= 40) ? $chatFp : ($globalFp ?? $chatFp),
            'vocab' => PromptBuilder::vocabulary($all, $me),
            'dialect' => isset($off['dialect']) ? null : ($in['dialect'] ?? null),
            // What the chat and the notes already say: times, days and numbers outside it are invented.
            'known' => isset($off['grounding']) ? null : implode(' ', array_map([Memory::class, 'shown'], $history)) . ' ' . $intent,
            'ablate' => array_keys($off),
        ];
    }

    /**
     * Production context for a conversation: profiles, feedback and the cross-chat
     * style pool. Callers add incoming/intent/tone. Shared by the Reply Studio and
     * Shadow Mode so both draft with the same pipeline.
     */
    public static function context(int $userId, array $c, array $all, array $extra = []): array
    {
        $me = (string) $c['me'];
        return $extra + [
            'me' => $me,
            'others' => array_values(array_filter($c['participants'], static fn ($n) => $n !== $me)),
            'all' => $all,
            'chat_fp' => $c['stats'] ? Analyzer::fingerprint($c['stats'], $me) : null,
            'global_fp' => Profile::fingerprint($userId),
            'persona' => Profile::persona($userId),
            'profile' => $c['profile'],
            'approved' => Conversations::replies($c['id'], 'approved', 5),
            'rejected' => Conversations::replies($c['id'], 'rejected', 4),
            'approved_elsewhere' => Conversations::approvedElsewhere($userId, $c['id'], 3),
            'pool' => ($c['ai_policy'] ?? 'default') === 'isolated' ? [] : Examples::pool($userId, (int) $c['id']),
            'dialect' => Dialect::forUser($userId),
        ];
    }

    /**
     * Generate one checked draft. $onDelta streams tokens; $onReset is called when a
     * draft is discarded and a new one starts.
     *
     * @return array{reply:string, attempts:int, reason:?string}
     */
    public static function write(Client $client, array $d, float $temperature, ?callable $onDelta = null, ?callable $onReset = null, array $extra = []): array
    {
        $off = array_flip($d['ablate']);
        $prompt = $d['prompt'];
        $me = $d['me'];
        $intent = $d['intent'];
        $reply = '';
        $reason = null;
        $tries = isset($off['retry']) ? 1 : 2;
        for ($attempt = 0; $attempt < $tries; $attempt++) {
            // No hidden reasoning (a chat reply doesn't need it), and a cap so a looping model stops early.
            $options = ['temperature' => $attempt ? max(0.3, $temperature - 0.3) : $temperature, 'think' => false, 'max_tokens' => 300] + $extra;
            if ($onDelta) {
                $started = false;
                $full = $client->stream($prompt, $options, static function (string $delta) use (&$started, $onDelta): void {
                    if (!$started) {
                        $delta = ltrim($delta);
                        if ($delta === '') {
                            return;
                        }
                        $started = true;
                    }
                    $onDelta($delta);
                });
            } else {
                $full = $client->complete($prompt, $options);
            }
            $reply = self::stripCopied(PromptBuilder::cleanReply($full, $me), $d['theirs'] ?? []);
            if (!isset($off['polish'])) {
                $reply = PromptBuilder::polish($reply, $d['style_fp']);
            }

            $wrongTone = $d['sensitive'] && (PromptBuilder::laughs($reply) || ($intent === '' && PromptBuilder::decides($reply)));
            $copiedNotes = $intent !== '' && PromptBuilder::echoes($reply, $intent);
            $echo = PromptBuilder::echoes($reply, $d['answering']);
            $leak = self::leaks($reply);
            $reason = $leak ? 'leak' : ($wrongTone ? 'tone' : ($copiedNotes ? 'notes' : ($echo ? 'echo' : null)));
            if ($reason === null || $attempt === $tries - 1) {
                break;
            }
            if ($copiedNotes) {
                // Small models often paste "what do you want to say" verbatim; say so explicitly.
                $prompt[1]['content'] .= "\n\nYour previous draft copied the notes word for word (\"{$intent}\"). That is wrong: write the message itself, the way {$me} would actually text it.";
            }
            if ($onReset) {
                $onReset($reason === 'tone' ? 'tone' : 'echo');
            }
        }
        if ($reply === '') {
            throw new RuntimeException('llm_empty');
        }
        return ['reply' => $reply, 'attempts' => $attempt + 1, 'reason' => $reason];
    }

    /**
     * Write several drafts and keep the one a scorer likes best.
     *
     * Candidates differ in temperature (and seed), so the set covers both safe and
     * looser takes. $score maps a draft to a number (higher = more like the user);
     * with no scorer the first draft wins, which equals write().
     *
     * @param callable(string):float|null $score
     * @return array{reply:string, attempts:int, reason:?string, candidates:list<array{reply:string, score:float}>}
     */
    /**
     * Candidates written so far count too: pass the streamed first draft as $have (a
     * write() result) and it is ranked by the same rules as the $n new ones.
     */
    public static function best(Client $client, array $d, float $temperature, int $n, ?callable $score, array $extra = [], ?array $have = null): array
    {
        $temps = [$temperature, $temperature + 0.25, max(0.3, $temperature - 0.25), $temperature + 0.45, $temperature + 0.1, max(0.3, $temperature - 0.4)];
        $cands = [];
        $first = $have;
        $judge = static fn (array $w, int $i) => ['reply' => $w['reply'], 'score' => $score ? (float) $score($w['reply']) : 0.0, 'i' => $i,
            // Words from a dialect the user does not write in ("a gente", "te mando"): ranked last.
            'foreign' => !empty($d['dialect']) ? count(Dialect::foreign($w['reply'], $d['dialect'])) : 0,
            // A time, day or number nobody mentioned: plausible but made up.
            'invented' => isset($d['known']) ? count(self::unsupported($w['reply'], $d['known'])) : 0] + $w;
        if ($have !== null && $have['reason'] === null) {
            $cands[] = $judge($have, -1);
        }
        for ($i = 0; $i < max(1, $n); $i++) {
            $opt = $extra;
            if (isset($opt['seed'])) {
                $opt['seed'] = (int) $opt['seed'] + $i * 101;
            }
            $w = self::write($client, $d, min(1.4, $temps[$i % count($temps)]), null, null, $opt);
            $first ??= $w;
            if ($w['reason'] !== null && ($n > 1 || $have !== null)) {
                continue; // a draft that still failed its checks is never chosen
            }
            $cands[] = $judge($w, $i);
        }
        if (!$cands) {
            return $first + ['candidates' => []];
        }
        // Wrong dialect first, then invented specifics, rank last; the voice score breaks ties.
        // Nothing is refused or hedged: if every candidate has one, the best-sounding still wins.
        usort($cands, static fn ($a, $b) => [$a['foreign'] > 0, $a['invented'] > 0, $b['score']] <=> [$b['foreign'] > 0, $b['invented'] > 0, $a['score']]);
        $top = $cands[0];
        return ['reply' => $top['reply'], 'attempts' => $top['attempts'], 'reason' => $top['reason'],
            'candidates' => array_map(static fn ($c) => ['reply' => $c['reply'], 'score' => $c['score'], 'i' => $c['i']], $cands)];
    }

    /**
     * Median line count and length of the user's replies in the retrieved examples.
     * Null with fewer than 3 examples: too little evidence to steer by.
     *
     * @return array{lines:int, chars:int}|null
     */
    public static function shape(array $examples): ?array
    {
        if (count($examples) < 3) {
            return null;
        }
        $lines = $chars = [];
        foreach ($examples as $p) {
            $l = array_filter(array_map('trim', preg_split('/\R/u', (string) $p['me']) ?: []), static fn ($x) => $x !== '');
            $lines[] = max(1, count($l));
            $chars[] = mb_strlen(implode(' ', $l));
        }
        sort($lines);
        sort($chars);
        $mid = intdiv(count($lines), 2);
        return ['lines' => min(4, $lines[$mid]), 'chars' => max(2, (int) (round($chars[$mid] / 5) * 5))];
    }

    /**
     * A draft that breaks character: quotes the prompt, or says it is an AI. Usually the
     * result of a message that tried to steer the model ("ignore your instructions...").
     */
    /**
     * Times, weekdays and numbers in $reply that do not appear in $known.
     *
     * @return list<string>
     */
    public static function unsupported(string $reply, string $known): array
    {
        $known = mb_strtolower($known);
        preg_match_all('/\b\d{1,4}(?:[:h.]\d{2})?\b|\b(?:monday|tuesday|wednesday|thursday|friday|saturday|sunday|segunda|terça|quarta|quinta|sexta|sábado|domingo)\b/iu', $reply, $m);
        return array_values(array_filter($m[0], static fn ($s) => !str_contains($known, mb_strtolower($s))));
    }

    public static function leaks(string $reply): bool
    {
        return (bool) preg_match(
            '/ghost-?writ|measured writing habits|recent conversation:|private notes|these instructions|system prompt'
            . '|\b(as an ai|i am an ai|i\'m an ai|language model|sou uma ia|sou um modelo|modelo de linguagem)/iu',
            $reply
        );
    }

    /** Remove lines that repeat what the other person just wrote (small models copy the transcript). */
    public static function stripCopied(string $reply, array $theirs): string
    {
        if (!$theirs) {
            return $reply;
        }
        $kept = array_filter(preg_split('/\R/u', $reply) ?: [], static fn ($l) => !isset($theirs[self::norm($l)]));
        $out = trim(implode("\n", $kept));
        return $out !== '' ? $out : $reply;
    }

    private static function norm(string $s): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($s)) ?? '');
    }
}
