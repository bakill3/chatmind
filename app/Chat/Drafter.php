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
            if ($history[$i]['sender'] !== $me && $history[$i]['kind'] === 'text') {
                $answering = (string) $history[$i]['body'];
            }
        }

        $similar = isset($off['retrieval']) ? [] : Examples::similar($answering, Examples::pairs($all, $me), 6);
        $chatFp = isset($off['habits']) ? null : ($in['chat_fp'] ?? null);
        $globalFp = isset($off['habits']) ? null : ($in['global_fp'] ?? null);
        $sensitive = PromptBuilder::isSensitive($answering);
        $length = (string) ($in['length'] ?? 'match');

        $prompt = PromptBuilder::build([
            'me' => $me,
            'others' => $in['others'],
            'similar' => $similar,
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
        ]);

        return [
            'me' => $me,
            'prompt' => $prompt,
            'answering' => $answering,
            'intent' => $intent,
            'sensitive' => $sensitive,
            'similar' => $similar,
            // Thin chats are judged against the cross-chat profile, like the prompt uses.
            'style_fp' => ($chatFp && $chatFp['messages'] >= 40) ? $chatFp : ($globalFp ?? $chatFp),
            'vocab' => PromptBuilder::vocabulary($all, $me),
            'ablate' => array_keys($off),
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
            $reply = PromptBuilder::cleanReply($full, $me);
            if (!isset($off['polish'])) {
                $reply = PromptBuilder::polish($reply, $d['style_fp']);
            }

            $wrongTone = $d['sensitive'] && (PromptBuilder::laughs($reply) || ($intent === '' && PromptBuilder::decides($reply)));
            $copiedNotes = $intent !== '' && PromptBuilder::echoes($reply, $intent);
            $echo = PromptBuilder::echoes($reply, $d['answering']);
            $reason = $wrongTone ? 'tone' : ($copiedNotes ? 'notes' : ($echo ? 'echo' : null));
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
}
