<?php
declare(strict_types=1);

namespace ChatMind\Controllers;

use ChatMind\Chat\Analyzer;
use ChatMind\Chat\Conversations;
use ChatMind\Chat\Examples;
use ChatMind\Chat\Personas;
use ChatMind\Chat\Profile;
use ChatMind\Chat\PromptBuilder;
use ChatMind\Http\Auth;
use ChatMind\Http\Csrf;
use ChatMind\Http\Response;
use ChatMind\Llm\Client;
use RuntimeException;

final class ReplyController
{
    private const TEMP_MIN = 0.2;
    private const TEMP_MAX = 1.3;

    /**
     * Stream a style-cloned reply as Server-Sent Events:
     *   data: {"delta":"..."}         repeated
     *   event: done  data: {...}      once, with the cleaned full reply
     *   event: error data: {...}      on failure
     */
    public static function generate(array $p): void
    {
        $user = Auth::require();
        Csrf::verify();
        $c = Conversations::ensureStats($user['id'], ConversationController::load($user['id'], (int) $p['id']));
        $in = self::input();

        $incoming = mb_substr(trim((string) ($in['incoming'] ?? '')), 0, 4000);
        $intent = mb_substr(trim((string) ($in['intent'] ?? '')), 0, 500);
        $creativity = max(0, min(100, (int) ($in['creativity'] ?? 55)));
        $tone = (string) ($in['tone'] ?? 'match');
        $length = (string) ($in['length'] ?? 'match');
        $personaIds = array_filter((array) ($in['personas'] ?? []), 'is_string');

        $me = (string) ($c['me'] ?? '');
        $others = array_values(array_filter($c['participants'], static fn ($n) => $n !== $me));
        $history = Conversations::messages($c['id'], 200);
        $approved = Conversations::replies($c['id'], 'approved', 5);

        // What is being answered: the pasted message, or the latest one from them.
        $answering = $incoming;
        if ($answering === '') {
            for ($i = count($history) - 1; $i >= 0; $i--) {
                if ($history[$i]['sender'] !== $me && $history[$i]['kind'] === 'text') {
                    $answering = (string) $history[$i]['body'];
                    break;
                }
            }
        }
        $all = Conversations::allMessages($c['id']);
        $similar = Examples::similar($answering, Examples::pairs($all, $me), 6);
        $vocab = PromptBuilder::vocabulary($all, $me);
        $sensitive = PromptBuilder::isSensitive($answering);
        $fingerprint = $c['stats'] ? Analyzer::fingerprint($c['stats'], $me) : null;
        $globalFp = Profile::fingerprint($user['id']);
        $styleFp = ($fingerprint && $fingerprint['messages'] >= 40) ? $fingerprint : ($globalFp ?? $fingerprint);

        $prompt = PromptBuilder::build([
            'me' => $me,
            'others' => $others,
            'similar' => $similar,
            'sensitive' => $sensitive,
            'rejected' => Conversations::replies($c['id'], 'rejected', 4),
            'fingerprint' => $fingerprint,
            'global_fingerprint' => $globalFp,
            'persona' => Profile::persona($user['id']),
            'profile' => $c['profile'],
            'history' => $history,
            'approved' => $approved,
            'approved_elsewhere' => Conversations::approvedElsewhere($user['id'], $c['id'], 3),
            'incoming' => $incoming,
            'intent' => $intent,
            'tone' => $tone,
            'length' => in_array($length, PromptBuilder::LENGTHS, true) ? $length : 'match',
            'allow_swear' => !empty($in['allow_swear']),
            'personas' => Personas::select($personaIds),
        ]);
        $temperature = round(self::TEMP_MIN + (self::TEMP_MAX - self::TEMP_MIN) * $creativity / 100, 2);

        // Release the session lock so other tabs stay responsive while streaming.
        session_write_close();
        self::startStream();

        $client = new Client($user['llm_model'] ?: null);
        try {
            $reply = '';
            // One automatic retry if the draft just repeats the message, or on a personal message laughs or answers for the user.
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $started = false;
                // No hidden reasoning (a chat reply doesn't need it), and a cap so a looping model stops early.
                $options = ['temperature' => $attempt ? max(0.3, $temperature - 0.3) : $temperature, 'think' => false, 'max_tokens' => 300];
                $full = $client->stream($prompt, $options, static function (string $delta) use (&$started): void {
                    if (!$started) {
                        $delta = ltrim($delta);
                        if ($delta === '') {
                            return;
                        }
                        $started = true;
                    }
                    self::event(null, ['delta' => $delta]);
                });
                $reply = PromptBuilder::polish(PromptBuilder::cleanReply($full, $me), $styleFp);
                $wrongTone = $sensitive && (PromptBuilder::laughs($reply) || ($intent === '' && PromptBuilder::decides($reply)));
                $copiedNotes = $intent !== '' && PromptBuilder::echoes($reply, $intent);
                if ((!$wrongTone && !$copiedNotes && !PromptBuilder::echoes($reply, $answering)) || $attempt === 1) {
                    break;
                }
                if ($copiedNotes) {
                    // Small models often paste "what do you want to say" verbatim; say so explicitly.
                    $prompt[1]['content'] .= "\n\nYour previous draft copied the notes word for word (\"{$intent}\"). That is wrong: write the message itself, the way {$me} would actually text it.";
                }
                self::event('reset', ['reason' => $wrongTone ? 'tone' : 'echo']);
            }
            if ($reply === '') {
                throw new RuntimeException('llm_empty');
            }
            self::event('done', [
                'reply' => $reply,
                'model' => $client->model(),
                'temperature' => $temperature,
                'tone' => $tone,
                'score' => PromptBuilder::styleScore($reply, $styleFp, $vocab),
                'sensitive' => $sensitive,
                'examples' => count($similar),
            ]);
        } catch (RuntimeException $e) {
            self::event('error', ['error' => self::errorMessage($e->getMessage())]);
        }
        exit;
    }

    /** Approve (learn from) or reject a generated reply. */
    public static function save(array $p): void
    {
        $user = Auth::require();
        Csrf::verify();
        $c = ConversationController::load($user['id'], (int) $p['id']);
        $in = self::input();
        $reply = trim((string) ($in['reply'] ?? ''));
        $status = ($in['status'] ?? 'approved') === 'rejected' ? 'rejected' : 'approved';
        if ($reply === '') {
            Response::json(['ok' => false, 'error' => 'empty'], 422);
        }
        $incoming = trim((string) ($in['incoming'] ?? ''));
        if ($incoming === '') {
            // Replying to the latest message: remember what it was for future few-shot use.
            $last = Conversations::messages($c['id'], 1);
            $incoming = $last[0]['body'] ?? '';
        }
        $id = Conversations::saveReply(
            $c['id'],
            mb_substr($incoming, 0, 4000),
            mb_substr($reply, 0, 4000),
            $status,
            isset($in['tone']) ? mb_substr((string) $in['tone'], 0, 20) : null,
            isset($in['model']) ? mb_substr((string) $in['model'], 0, 120) : null,
            isset($in['original']) ? mb_substr((string) $in['original'], 0, 4000) : null
        );
        Response::json(['ok' => true, 'id' => $id, 'status' => $status, 'incoming' => $incoming, 'reply' => $reply]);
    }

    public static function delete(array $p): void
    {
        $user = Auth::require();
        Csrf::verify();
        Response::json(['ok' => Conversations::deleteReply($user['id'], (int) $p['id'])]);
    }

    public static function errorMessage(string $code): string
    {
        $known = ['llm_unreachable', 'llm_model_missing', 'llm_auth', 'llm_empty', 'llm_bad_response'];
        return t('llm.' . (in_array($code, $known, true) ? substr($code, 4) : 'http'), ['code' => $code]);
    }

    private static function input(): array
    {
        if (str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
            $data = json_decode((string) file_get_contents('php://input'), true);
            return is_array($data) ? $data : [];
        }
        return $_POST;
    }

    private static function startStream(): void
    {
        @ini_set('zlib.output_compression', '0');
        @ini_set('output_buffering', '0');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache, no-transform');
        header('X-Accel-Buffering: no');
        set_time_limit(0);
        ignore_user_abort(false);
        echo ': stream open' . "\n\n";
        flush();
    }

    private static function event(?string $name, array $data): void
    {
        if ($name !== null) {
            echo "event: {$name}\n";
        }
        echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n\n";
        flush();
    }
}
