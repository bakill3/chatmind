<?php
declare(strict_types=1);

namespace ChatMind\Controllers;

use ChatMind\Chat\Conversations;
use ChatMind\Chat\Memory;
use ChatMind\Http\Auth;
use ChatMind\Http\Csrf;
use ChatMind\Http\Response;
use ChatMind\Llm\Client;
use ChatMind\View;

/** "Ask your chats": questions answered only from your messages, with citations. */
final class MemoryController
{
    public static function page(): void
    {
        $user = Auth::require();
        Response::html(View::render('app/memory', [
            'user' => $user,
            'conversations' => Conversations::forUser($user['id']),
            'active' => null,
            'q' => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 300),
        ]));
    }

    public static function ask(): void
    {
        $user = Auth::require();
        Csrf::verify();
        $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
        $q = mb_substr(trim((string) ($in['q'] ?? '')), 0, 300);
        if (mb_strlen($q) < 3) {
            Response::json(['ok' => false, 'error' => t('memory.too_short')], 422);
        }
        session_write_close(); // the model can take a while: do not block other tabs
        \ChatMind\Jobs\Resources::touch(); // background jobs give the GPU back for a while
        try {
            $r = Memory::ask(new Client($user['llm_model'] ?: null), $user['id'], $q);
        } catch (\Throwable $e) {
            Response::json(['ok' => false, 'error' => $e->getMessage()], 502);
        }
        $sources = array_map(static fn ($s) => [
            'n' => $s['n'],
            'title' => $s['title'],
            'date' => substr((string) $s['sent_at'], 0, 10),
            'url' => '/app/c/' . $s['conversation_id'] . '?m=' . $s['message_id'],
            'lines' => array_map(static fn ($m) => ['who' => $m['mine'] ? t('memory.me') : $m['sender'], 'text' => mb_substr((string) $m['body'], 0, 300)], $s['messages']),
        ], $r['sources']);
        Response::json(['ok' => true, 'found' => $r['found'], 'answer' => $r['answer'], 'sources' => $sources]);
    }
}
