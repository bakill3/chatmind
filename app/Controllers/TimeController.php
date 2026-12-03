<?php
declare(strict_types=1);

namespace ChatMind\Controllers;

use ChatMind\Chat\Conversations;
use ChatMind\Chat\TimeMachine;
use ChatMind\Http\Auth;
use ChatMind\Http\Csrf;
use ChatMind\Http\Response;
use ChatMind\Llm\Client;
use ChatMind\View;

/** Time Machine: one day across all chats, a cited summary of it, and a month calendar. */
final class TimeController
{
    public static function page(): void
    {
        $user = Auth::require();
        $date = (string) ($_GET['d'] ?? '');
        if (!TimeMachine::valid($date)) {
            $date = date('Y-m-d');
        }
        $month = substr($date, 0, 7);
        Response::html(View::render('app/time', [
            'user' => $user,
            'conversations' => Conversations::forUser($user['id']),
            'active' => null,
            'date' => $date,
            'chats' => TimeMachine::day($user['id'], $date),
            'days' => array_column(TimeMachine::month($user['id'], $month), 'messages', 'date'),
            'month' => $month,
            'earlier' => TimeMachine::onThisDay($user['id'], $date),
        ]));
    }

    public static function summary(): void
    {
        $user = Auth::require();
        Csrf::verify();
        $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
        $date = (string) ($in['date'] ?? '');
        if (!TimeMachine::valid($date)) {
            Response::json(['ok' => false, 'error' => 'invalid'], 422);
        }
        session_write_close();
        \ChatMind\Jobs\Resources::touch(); // background jobs give the GPU back for a while
        try {
            $r = TimeMachine::summary(new Client($user['llm_model'] ?: null), $user['id'], $date);
        } catch (\Throwable $e) {
            Response::json(['ok' => false, 'error' => $e->getMessage()], 502);
        }
        Response::json(['ok' => true, 'found' => $r['found'], 'answer' => $r['answer'], 'sources' => array_map(static fn ($s) => [
            'n' => $s['n'],
            'title' => $s['title'],
            'date' => substr((string) $s['sent_at'], 0, 10),
            'url' => '/app/c/' . $s['conversation_id'] . '?m=' . $s['messages'][0]['id'],
            'lines' => array_map(static fn ($m) => ['who' => $m['mine'] ? t('memory.me') : $m['sender'], 'text' => mb_substr((string) $m['body'], 0, 300)], array_slice($s['messages'], 0, 6)),
        ], $r['sources'])]);
    }
}
