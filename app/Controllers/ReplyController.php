<?php
declare(strict_types=1);

namespace ChatMind\Controllers;

use ChatMind\Chat\Conversations;
use ChatMind\Chat\Drafter;
use ChatMind\Chat\Outbox;
use ChatMind\Chat\Personas;
use ChatMind\Chat\PromptBuilder;
use ChatMind\Chat\Voice;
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
        $all = Conversations::allMessages($c['id']);
        $d = Drafter::prepare(Drafter::context($user['id'], $c, $all, [
            'incoming' => $incoming,
            'intent' => $intent,
            'tone' => $tone,
            'length' => $length,
            'allow_swear' => !empty($in['allow_swear']),
            'personas' => Personas::select($personaIds),
        ]));
        $temperature = round(self::TEMP_MIN + (self::TEMP_MAX - self::TEMP_MIN) * $creativity / 100, 2);

        // Release the session lock so other tabs stay responsive while streaming.
        session_write_close();
        self::startStream();

        $client = new Client($user['llm_model'] ?: null);
        try {
            $out = Drafter::write(
                $client,
                $d,
                $temperature,
                static fn (string $delta) => self::event(null, ['delta' => $delta]),
                static fn (string $reason) => self::event('reset', ['reason' => $reason])
            );
            // Ranking (benchmark v3-rerank: judge AUC 0.745 -> 0.635, passing as you 14% -> 29%):
            // write two more drafts silently and keep the one the voice model finds most like you.
            $voice = ($c['ai_policy'] ?? 'default') === 'exclude' ? null : Voice::model($user['id']);
            $ranked = 1;
            if ($voice && $out['reason'] === null) {
                self::event('ranking', ['n' => 3]);
                $more = Drafter::best($client, $d, $temperature, 2, static fn (string $t) => $voice->prob($t));
                $ranked += count($more['candidates']);
                if ($more['candidates'] && $more['candidates'][0]['score'] > $voice->prob($out['reply'])) {
                    $out = $more;
                }
            }
            self::event('done', [
                'ranked' => $ranked,
                'reply' => $out['reply'],
                'model' => $client->model(),
                'temperature' => $temperature,
                'tone' => $tone,
                'score' => PromptBuilder::styleScore($out['reply'], $d['style_fp'], $d['vocab']),
                'sensitive' => $d['sensitive'],
                'examples' => count($d['similar']),
            ]);
        } catch (RuntimeException $e) {
            self::event('error', ['error' => self::errorMessage($e->getMessage())]);
        }
        exit;
    }

    /** Approve (learn from) or reject a generated reply. */
    /**
     * Send a reply through WhatsApp. The browser shows a confirmation with the exact
     * text and recipient first; the request must echo `confirm: true` and the chat id.
     */
    public static function send(array $p): void
    {
        $user = Auth::require();
        Csrf::verify();
        $c = ConversationController::load($user['id'], (int) $p['id']);
        $in = self::input();
        if (($in['confirm'] ?? false) !== true || (int) ($in['conversation'] ?? 0) !== (int) $c['id']) {
            Response::json(['ok' => false, 'error' => t('send.confirm_required')], 422);
        }
        $r = Outbox::queue($user['id'], $c, (string) ($in['reply'] ?? ''));
        if (is_string($r)) {
            Response::json(['ok' => false, 'error' => t($r)], $r === 'send.rate' ? 429 : 422);
        }
        Response::json(['ok' => true, 'id' => $r]);
    }

    public static function sendStatus(array $p): void
    {
        $user = Auth::require();
        $s = Outbox::status($user['id'], (int) $p['id']);
        $s ? Response::json(['ok' => true] + $s) : Response::json(['ok' => false], 404);
    }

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
