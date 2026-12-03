<?php
declare(strict_types=1);

use ChatMind\Chat\Sync;
use ChatMind\Database;
use ChatMind\Mcp\Server;

test('MCP: speaks JSON-RPC, lists read-only tools, hides excluded chats', function () {
    $u = sync_user('Mo');
    $t = time() - 3600;
    Sync::ingest($u, 'Mo', 'whatsapp', [
        ['external_id' => 'q1@s.whatsapp.net', 'title' => 'Open', 'messages' => [wa_msg('q1', $t, 'o concerto é sexta')]],
        ['external_id' => 'q2@s.whatsapp.net', 'title' => 'Secret', 'messages' => [wa_msg('q2', $t, 'o concerto secreto')]],
    ]);
    Database::pdo()->prepare("UPDATE conversations SET ai_policy = 'exclude' WHERE user_id = ? AND title = 'Secret'")->execute([$u]);
    $s = new Server($u);
    $init = $s->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []]);
    T::eq('chatmind', $init['result']['serverInfo']['name']);
    T::eq(null, $s->handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']), 'notifications get no reply');
    $names = array_column($s->handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])['result']['tools'], 'name');
    T::eq(['search_messages', 'ask_chats', 'waiting_on_me', 'draft_reply'], $names);
    T::ok(!preg_grep('/send|delete|update/', $names), 'no tool can send or change anything');
    $r = $s->handle(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'search_messages', 'arguments' => ['query' => 'concerto']]]);
    $text = $r['result']['content'][0]['text'];
    T::ok(str_contains($text, 'sexta'));
    T::ok(!str_contains($text, 'secreto'), 'excluded chats are not exposed');
    $sid = (int) Database::pdo()->query("SELECT id FROM conversations WHERE user_id = {$u} AND title = 'Secret'")->fetchColumn();
    $r = $s->handle(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'draft_reply', 'arguments' => ['conversation_id' => $sid]]]);
    T::ok(isset($r['error']), 'cannot draft in an excluded chat');
    T::eq(-32601, $s->handle(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'nope'])['error']['code']);
});
