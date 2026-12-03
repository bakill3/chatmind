<?php
declare(strict_types=1);

namespace ChatMind\Controllers;

use ChatMind\Chat\Conversations;
use ChatMind\Chat\Personas;
use ChatMind\Chat\PromptBuilder;
use ChatMind\Database;
use ChatMind\Http\Auth;
use ChatMind\Http\Csrf;
use ChatMind\Http\Response;
use ChatMind\Llm\Client;
use ChatMind\View;
use RuntimeException;

final class ConversationController
{
    private const PAGE = 250;

    public static function show(array $p): void
    {
        $user = Auth::require();
        $c = Conversations::ensureStats($user['id'], self::load($user['id'], (int) $p['id']));

        $jump = (int) ($_GET['m'] ?? 0);
        if ($jump > 0) {
            $messages = Conversations::around($c['id'], $jump);
            $hasNewer = $messages && Conversations::hasMoreAfter($c['id'], (int) end($messages)['id']);
        } else {
            $messages = Conversations::messages($c['id'], self::PAGE);
            $hasNewer = false;
        }

        Response::html(View::render('app/conversation', [
            'user' => $user,
            'c' => $c,
            'conversations' => Conversations::forUser($user['id']),
            'active' => $c['id'],
            'messages' => $messages,
            'hasOlder' => $messages && Conversations::hasMoreBefore($c['id'], (int) $messages[0]['id']),
            'live' => !empty($c['external_id']),
            // Sending is offered only for synced WhatsApp chats; the server re-checks the connection.
            'canSend' => ($c['source'] ?? '') === 'whatsapp' && !empty($c['external_id']),
            'hasNewer' => $hasNewer,
            'jump' => $jump,
            'approved' => Conversations::replies($c['id'], 'approved', 50),
            'personas' => Personas::all(),
            'flash' => null,
        ]));
    }

    public static function messages(array $p): void
    {
        $user = Auth::require();
        $c = self::load($user['id'], (int) $p['id']);
        session_write_close();
        $after = (int) ($_GET['after'] ?? 0);
        if ($after > 0) {
            // Live updates: messages synced (e.g. from WhatsApp) after the newest one on screen.
            // "pending" = ids shown with a media placeholder; report those whose file has since arrived.
            $pending = array_filter(explode(',', (string) ($_GET['pending'] ?? '')), 'ctype_digit');
            Response::json([
                'ok' => true,
                'messages' => Conversations::after($c['id'], $after, 200),
                'media_ready' => Conversations::mediaReady($c['id'], $pending),
            ]);
        }
        $before = (int) ($_GET['before'] ?? 0);
        $rows = Conversations::messages($c['id'], self::PAGE, $before ?: null);
        Response::json([
            'ok' => true,
            'messages' => $rows,
            'has_more' => $rows && Conversations::hasMoreBefore($c['id'], (int) $rows[0]['id']),
        ]);
    }

    public static function update(array $p): void
    {
        $user = Auth::require();
        Csrf::verify();
        $c = self::load($user['id'], (int) $p['id']);
        $fields = [];

        if (isset($_POST['title'])) {
            $title = trim((string) $_POST['title']);
            if ($title === '' || mb_strlen($title) > 255) {
                Response::json(['ok' => false, 'error' => t('conversation.title_invalid')], 422);
            }
            $fields['title'] = $title;
        }
        if (isset($_POST['folder'])) {
            if (!in_array($_POST['folder'], Conversations::FOLDERS, true)) {
                Response::json(['ok' => false, 'error' => 'bad_folder'], 422);
            }
            $fields['folder'] = $_POST['folder'];
        }
        if (isset($_POST['ai_policy'])) {
            if (!in_array($_POST['ai_policy'], Conversations::AI_POLICIES, true)) {
                Response::json(['ok' => false, 'error' => 'bad_policy'], 422);
            }
            $fields['ai_policy'] = $_POST['ai_policy'];
        }
        if (isset($_POST['me'])) {
            if (!in_array($_POST['me'], $c['participants'], true)) {
                Response::json(['ok' => false, 'error' => 'bad_participant'], 422);
            }
            $fields['me'] = $_POST['me'];
        }
        Conversations::update($user['id'], $c['id'], $fields);
        Response::json(['ok' => true] + $fields);
    }

    public static function delete(array $p): void
    {
        $user = Auth::require();
        Csrf::verify();
        Conversations::delete($user['id'], (int) $p['id']);
        $_SESSION['flash'] = ['type' => 'success', 'message' => t('conversation.deleted')];
        Response::redirect('/app');
    }

    /** One-off AI read of the relationship: tone, topics, dynamic, tip. */
    public static function profile(array $p): void
    {
        $user = Auth::require();
        Csrf::verify();
        $c = self::load($user['id'], (int) $p['id']);
        session_write_close();

        $history = Conversations::messages($c['id'], 400);
        $client = new Client($user['llm_model'] ?: null);
        $prompt = PromptBuilder::profilePrompt((string) $c['me'], $history);
        try {
            // JSON mode helps most models, but grammar-constrained decoding makes some
            // reasoning models (e.g. qwen3 on Ollama) return "{}". Fall back to free text.
            $data = PromptBuilder::extractJson($client->complete($prompt, ['temperature' => 0.2, 'max_tokens' => 900, 'json' => true]));
            if (empty($data['summary'])) {
                $data = PromptBuilder::extractJson($client->complete($prompt, ['temperature' => 0.2, 'max_tokens' => 3000]));
            }
        } catch (RuntimeException $e) {
            Response::json(['ok' => false, 'error' => ReplyController::errorMessage($e->getMessage())], 502);
        }
        if (!$data || empty($data['summary'])) {
            Response::json(['ok' => false, 'error' => t('llm.bad_json')], 502);
        }
        $profile = [
            'relationship' => mb_substr((string) ($data['relationship'] ?? 'unknown'), 0, 40),
            'tone' => array_slice(array_map('strval', array_filter((array) ($data['tone'] ?? []), 'is_scalar')), 0, 4),
            'summary' => mb_substr((string) ($data['summary'] ?? ''), 0, 800),
            'topics' => array_slice(array_map('strval', array_filter((array) ($data['topics'] ?? []), 'is_scalar')), 0, 5),
            'dynamic' => mb_substr((string) ($data['dynamic'] ?? ''), 0, 400),
            'tip' => mb_substr((string) ($data['tip'] ?? ''), 0, 400),
            'model' => $client->model(),
        ];
        Conversations::update($user['id'], $c['id'], [
            'profile_json' => json_encode($profile, JSON_UNESCAPED_UNICODE),
            'profile_updated_at' => Database::now(),
        ]);
        Response::json(['ok' => true, 'profile' => $profile]);
    }

    public static function load(int $userId, int $id): array
    {
        $c = Conversations::find($userId, $id);
        if (!$c) {
            Response::error(404);
        }
        return $c;
    }
}
