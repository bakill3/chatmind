<?php
declare(strict_types=1);

use ChatMind\Chat\Memory;
use ChatMind\Chat\Sync;
use ChatMind\Config;
use ChatMind\Database;
use ChatMind\Llm\Client;

test('Memory: search finds words across chats, accents folded, only your own chats', function () {
    $a = sync_user('Ana');
    $b = sync_user('Bea');
    $t = time() - 86400;
    Sync::ingest($a, 'Ana', 'whatsapp', [
        ['external_id' => 'm1@s.whatsapp.net', 'title' => 'Rui', 'messages' => [wa_msg('a1', $t, 'o jantar é sábado às 8'), wa_msg('a2', $t + 5, 'combinado', true)]],
        ['external_id' => 'm2@s.whatsapp.net', 'title' => 'Eva', 'messages' => [wa_msg('a3', $t, 'jantares de família cansam')]],
    ]);
    Sync::ingest($b, 'Bea', 'whatsapp', [['external_id' => 'm3@s.whatsapp.net', 'title' => 'X', 'messages' => [wa_msg('b1', $t, 'jantar secreto da Bea')]]]);
    $hits = Memory::search($a, 'JANTAR', 10);
    T::eq(2, count($hits), 'prefix match finds jantar and jantares');
    T::ok(!in_array('jantar secreto da Bea', array_column($hits, 'body'), true), 'other users are never searched');
    T::eq(1, count(Memory::search($a, 'sabado', 10)), 'accents are folded');
    T::eq([], Memory::search($a, 'o de que', 10), 'stop words alone search nothing');
    $ctx = Memory::context($hits[0]);
    T::ok(count($ctx) >= 1 && in_array($hits[0]['body'], array_column($ctx, 'body'), true), 'context includes the hit');
});

test('Memory: answers must cite real excerpts, excluded chats are not used, deletes leave the index', function () {
    Config::set('LLM_BASE_URL', fake_llm());
    Config::set('LLM_MODEL', 'fake');
    $u = sync_user('Cy');
    $t = time() - 86400;
    Sync::ingest($u, 'Cy', 'whatsapp', [['external_id' => 'c1@s.whatsapp.net', 'title' => 'Teo', 'messages' => [wa_msg('c1', $t, 'festa do Teo no sábado'), wa_msg('c2', $t + 9, 'lá estarei', true)]]]);
    $cid = (int) Database::pdo()->query("SELECT id FROM conversations WHERE user_id = {$u}")->fetchColumn();
    $r = Memory::ask(new Client(), $u, 'quando é a festa do Teo?');
    T::ok($r['found'], 'grounded answer is returned');
    T::eq(1, $r['sources'][0]['n']);
    T::eq($cid, $r['sources'][0]['conversation_id']);
    T::eq(false, Memory::ask(new Client(), $u, 'ghost festa Teo')['found'], 'citing a non-existent excerpt is rejected');
    Database::pdo()->exec("UPDATE conversations SET ai_policy = 'exclude' WHERE id = {$cid}");
    T::eq(0, Memory::ask(new Client(), $u, 'quando é a festa do Teo?')['excerpts'], 'excluded chats never reach the model');
    T::eq(1, count(Memory::search($u, 'festa', 5)), 'but you can still search them yourself');
    \ChatMind\Chat\Conversations::delete($u, $cid);
    T::eq(0, (int) Database::pdo()->query("SELECT COUNT(*) FROM messages_fts WHERE messages_fts MATCH 'festa'")->fetchColumn(), 'deleted text is gone from the index');
});
