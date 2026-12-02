<?php
declare(strict_types=1);

namespace ChatMind\Chat;

/**
 * Builds the style-cloning prompt. Design notes:
 *  - The conversation goes in as a labeled transcript inside one user turn.
 *    Small local models follow this far better than fake user/assistant
 *    alternation, and it works for group chats.
 *  - Approved replies are the strongest signal of "what I'd actually send",
 *    so they come first among the examples.
 *  - The measured fingerprint is phrased as concrete, checkable habits.
 */
final class PromptBuilder
{
    public const TONES = ['match', 'warmer', 'playful', 'direct', 'formal', 'apologetic'];
    public const LENGTHS = ['shorter', 'match', 'longer'];

    private const TONE_RULES = [
        'warmer' => 'Make it noticeably warmer and more caring than usual, while staying in character.',
        'playful' => 'Make it playful and light, with a bit of humor, while staying in character.',
        'direct' => 'Be direct and to the point. No filler or hedging.',
        'formal' => 'Use a more formal, polished register than usual (still recognizably me).',
        'apologetic' => 'Sincerely apologize or acknowledge their feelings, without groveling.',
    ];

    private const TRANSCRIPT_LIMIT = 40;
    private const TRANSCRIPT_CHARS = 6000;

    /**
     * @param array{
     *   me:string, others:string[], fingerprint:?array, profile:?array,
     *   history:list<array{sender:string,body:string,kind:string}>,
     *   approved:list<array{incoming:string,reply:string}>,
     *   incoming:string, intent:string, tone:string, length:string,
     *   allow_swear:bool, personas:list<array>
     * } $ctx
     * @return list<array{role:string,content:string}>
     */
    public static function build(array $ctx): array
    {
        $me = $ctx['me'];
        $others = $ctx['others'] ?: ['the other person'];
        $fp = $ctx['fingerprint'];
        $global = $ctx['global_fingerprint'] ?? null;
        $habitsSource = 'from %d real messages in this chat';
        // Thin chats borrow the profile measured across every imported conversation.
        if ($global && (!$fp || $fp['messages'] < 40)) {
            $fp = $global;
            $habitsSource = 'from %d real messages across all their chats';
        }

        $sys = [];
        $sys[] = "You are ghost-writing the next chat message as \"{$me}\" in a conversation with " . self::list($others) . '.';
        $sys[] = "Write exactly the way {$me} writes: same language and dialect, slang, spelling habits, casing, punctuation, emoji use and message length. Reply in the same language the conversation uses.";

        if ($fp) {
            $sys[] = '';
            $sys[] = "Measured writing habits of {$me} (" . sprintf($habitsSource, $fp['messages']) . '):';
            $sys[] = '- Typical length: about ' . self::fmt($fp['avg_words']) . ' words per message.';
            if ($fp['avg_burst'] >= 1.4) {
                $sys[] = '- Often sends ' . round($fp['avg_burst']) . ' short messages in a row. You may split the reply into 2-3 short lines separated by newlines.';
            }
            if ($fp['lowercase_start_pct'] >= 60) {
                $sys[] = '- Usually starts messages in lowercase.';
            } elseif ($fp['lowercase_start_pct'] <= 15) {
                $sys[] = '- Starts messages with a capital letter.';
            }
            if ($fp['ends_period_pct'] <= 10) {
                $sys[] = '- Rarely ends messages with a period.';
            } elseif ($fp['ends_period_pct'] >= 50) {
                $sys[] = '- Usually ends sentences with proper punctuation.';
            }
            if ($fp['emoji_pct'] >= 15 && $fp['top_emojis']) {
                $sys[] = '- Uses emoji in ~' . $fp['emoji_pct'] . '% of messages, mostly: ' . implode(' ', $fp['top_emojis']) . '.';
            } elseif ($fp['emoji_pct'] < 5) {
                $sys[] = '- Almost never uses emoji. Do not add any.';
            }
            if ($fp['laugh']) {
                $sys[] = "- Laughs by writing \"{$fp['laugh']}\".";
            }
            if ($fp['exclaim_pct'] >= 30) {
                $sys[] = '- Uses exclamation marks a lot.';
            }
            if ($fp['phrases']) {
                $sys[] = '- Openers they sometimes use (only if natural, never forced): "' . implode('", "', array_slice($fp['phrases'], 0, 4)) . '".';
            }
        }

        $persona = $ctx['persona'] ?? null;
        if (is_array($persona) && !empty($persona['summary'])) {
            $sys[] = '';
            $sys[] = "Who {$me} is (learned from all their conversations): " . self::clip((string) $persona['summary'], 500);
            if (!empty($persona['humor'])) {
                $sys[] = 'Humor: ' . self::clip((string) $persona['humor'], 200);
            }
            if (!empty($persona['quirks'])) {
                $sys[] = 'Signature habits: ' . implode('; ', array_slice($persona['quirks'], 0, 5)) . '.';
            }
        }

        $profile = $ctx['profile'];
        if (is_array($profile)) {
            $bits = [];
            if (!empty($profile['relationship']) && $profile['relationship'] !== 'unknown') {
                $bits[] = 'Relationship: ' . $profile['relationship'] . '.';
            }
            if (!empty($profile['summary'])) {
                $bits[] = 'Context: ' . self::clip((string) $profile['summary'], 400);
            }
            if ($bits) {
                $sys[] = '';
                $sys[] = implode(' ', $bits);
            }
        }

        $swear = $ctx['allow_swear'] && ($fp['swears'] ?? false);
        $sys[] = '';
        $sys[] = 'Rules:';
        $sys[] = '- Output ONLY the message text to send. No quotes, no name prefix, no explanations, no options.';
        $sys[] = '- Never mention being an AI or assistant.';
        $sys[] = '- Do not invent facts, plans, or commitments. If you lack context, keep it open or ask one short question.';
        $sys[] = '- When invited somewhere, do not decide for me: ask about day/time/place or suggest 1-2 options.';
        $sys[] = $swear ? '- Casual swearing is fine if it fits naturally.' : '- No swearing.';

        $tone = in_array($ctx['tone'], self::TONES, true) ? $ctx['tone'] : 'match';
        if (isset(self::TONE_RULES[$tone])) {
            $sys[] = '- Tone: ' . self::TONE_RULES[$tone];
        }
        if ($ctx['length'] === 'shorter') {
            $sys[] = '- Length: make it shorter than usual.';
        } elseif ($ctx['length'] === 'longer') {
            $sys[] = '- Length: it can be a bit longer and more detailed than usual.';
        }

        if ($ctx['personas']) {
            $principles = [];
            foreach ($ctx['personas'] as $p) {
                foreach ($p['principles'] as $pr) {
                    $principles[] = $pr;
                }
            }
            $sys[] = '';
            $sys[] = 'Apply 1-2 of these communication techniques naturally, without naming them or sounding like a quote:';
            foreach (array_slice($principles, 0, 9) as $pr) {
                $sys[] = '- ' . $pr;
            }
            $sys[] = 'If a technique conflicts with my voice, my voice wins.';
        }

        $examples = [];
        foreach (array_slice($ctx['approved'], 0, 5) as $a) {
            $examples[] = ['them' => $a['incoming'], 'me' => $a['reply']];
        }
        // Replies approved in other chats still show how this person talks.
        foreach (array_slice($ctx['approved_elsewhere'] ?? [], 0, max(0, 6 - count($examples))) as $a) {
            $examples[] = ['them' => $a['incoming'], 'me' => $a['reply']];
        }
        foreach (self::minePairs($ctx['history'], $me, 5 - min(5, count($examples))) as $pair) {
            $examples[] = $pair;
        }
        if ($examples) {
            $sys[] = '';
            $sys[] = "Examples of how {$me} actually replies:";
            foreach ($examples as $ex) {
                $sys[] = 'Them: ' . self::clip(self::oneLine($ex['them']), 220);
                $sys[] = "{$me}: " . self::clip(self::oneLine($ex['me']), 220);
                $sys[] = '';
            }
        }

        $user = "Recent conversation:\n" . self::transcript($ctx['history'], $me) . "\n\n";
        $incoming = trim($ctx['incoming']);
        if ($incoming !== '') {
            $user .= 'New message from ' . $others[0] . ":\n" . $incoming . "\n\n";
        }
        $intent = trim($ctx['intent']);
        if ($intent !== '') {
            $user .= "What I want my reply to get across: {$intent}\n\n";
        }
        $user .= $incoming !== ''
            ? "Write {$me}'s reply."
            : "Write {$me}'s next message, continuing the conversation naturally.";

        return [
            ['role' => 'system', 'content' => trim(implode("\n", $sys))],
            ['role' => 'user', 'content' => $user],
        ];
    }

    /** Prompt for the one-off AI relationship analysis. */
    public static function profilePrompt(string $me, array $history): array
    {
        $sys = 'You analyze chat conversations and reply with ONLY valid JSON. No markdown, no commentary. '
            . 'Never assume anyone\'s gender: refer to people by name, or use they/them.';
        $user = <<<TXT
Analyze this conversation excerpt. The app user is "{$me}".
Return ONLY this JSON object:
{
  "relationship": "friend|partner|family|colleague|client|acquaintance|unknown",
  "tone": ["up to 4 single-word tone tags"],
  "summary": "2-3 sentences: the vibe and main topics",
  "topics": ["up to 5 short recurring topics"],
  "dynamic": "1 sentence on how the two interact",
  "tip": "1 practical sentence of advice for {$me} to communicate better here"
}
Write the values in the same language as the conversation.
Refer to people by name. Do not assume anyone's gender: if you need a pronoun, use they/them.
Base every statement on the excerpt only.

Conversation:
TXT;
        $user .= "\n" . self::transcript($history, $me, 160, 9000);
        return [
            ['role' => 'system', 'content' => $sys],
            ['role' => 'user', 'content' => $user],
        ];
    }

    /** Extract the first JSON object from a model response, tolerating fences and chatter. */
    public static function extractJson(string $text): ?array
    {
        $text = preg_replace('/<think>.*?<\/think>/s', '', $text) ?? $text;
        $text = preg_replace('/^```(?:json)?|```$/m', '', $text) ?? $text;
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }
        $data = json_decode(substr($text, $start, $end - $start + 1), true);
        return is_array($data) ? $data : null;
    }

    /** Remove wrapping quotes / "Name:" prefixes models sometimes add. */
    public static function cleanReply(string $reply, string $me): string
    {
        $reply = trim($reply);
        $reply = preg_replace('/^' . preg_quote($me, '/') . '\s*:\s*/iu', '', $reply) ?? $reply;
        if (preg_match('/^(["“«])(.*)(["”»])$/su', $reply, $m) && !str_contains($m[2], $m[1])) {
            $reply = $m[2];
        }
        return trim($reply);
    }

    private static function transcript(array $history, string $me, int $limit = self::TRANSCRIPT_LIMIT, int $maxChars = self::TRANSCRIPT_CHARS): string
    {
        $lines = [];
        $chars = 0;
        $count = 0;
        for ($i = count($history) - 1; $i >= 0 && $count < $limit; $i--) {
            $m = $history[$i];
            $body = match ($m['kind']) {
                'text' => self::clip(self::oneLine($m['body']), 400),
                'media' => '[media]',
                default => null,
            };
            if ($body === null) {
                continue;
            }
            $line = ($m['sender'] === $me ? $me . ' (me)' : $m['sender']) . ': ' . $body;
            $chars += mb_strlen($line);
            if ($chars > $maxChars && $lines) {
                break;
            }
            array_unshift($lines, $line);
            $count++;
        }
        return $lines ? implode("\n", $lines) : '(no previous messages)';
    }

    /** Find recent (them -> me) exchanges to use as few-shot examples. */
    private static function minePairs(array $history, string $me, int $want): array
    {
        $pairs = [];
        for ($i = count($history) - 1; $i >= 1 && count($pairs) < $want; $i--) {
            $a = $history[$i - 1];
            $b = $history[$i];
            if ($a['sender'] !== $me && $b['sender'] === $me && $a['kind'] === 'text' && $b['kind'] === 'text'
                && mb_strlen($b['body']) >= 2) {
                $pairs[] = ['them' => $a['body'], 'me' => $b['body']];
                $i--;
            }
        }
        return array_reverse($pairs);
    }

    private static function list(array $names): string
    {
        $names = array_map(static fn ($n) => '"' . $n . '"', array_slice($names, 0, 6));
        if (count($names) <= 1) {
            return $names[0] ?? 'someone';
        }
        $last = array_pop($names);
        return implode(', ', $names) . ' and ' . $last;
    }

    private static function oneLine(string $s): string
    {
        return trim(preg_replace('/\s*\n\s*/u', ' / ', $s) ?? $s);
    }

    private static function clip(string $s, int $max): string
    {
        return mb_strlen($s) > $max ? rtrim(mb_substr($s, 0, $max - 1)) . '…' : $s;
    }

    private static function fmt(float $n): string
    {
        return $n >= 10 ? (string) round($n) : (string) round($n, 1);
    }
}
