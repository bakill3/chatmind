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

test('Transcripts: voice notes become searchable and answerable, but never style examples', function () {
    $u = sync_user('Vi');
    $t = time() - 86400;
    Sync::ingest($u, 'Vi', 'whatsapp', [['external_id' => 'v1@s.whatsapp.net', 'title' => 'Ze', 'messages' => [
        wa_msg('v1', $t, 'oi', true), ['external_id' => 'v2', 'sender' => 'Ze', 'body' => '[voice note]', 'kind' => 'media', 'sent_at' => gmdate('Y-m-d H:i:s', $t + 5)],
    ]]]);
    $id = (int) Database::pdo()->query("SELECT m.id FROM messages m JOIN conversations c ON c.id = m.conversation_id WHERE c.user_id = {$u} AND m.kind = 'media'")->fetchColumn();
    T::eq([], Memory::search($u, 'piscina', 5));
    \ChatMind\Chat\Transcriber::save($id, 'amanhã vamos à piscina às dez');
    $hits = Memory::search($u, 'piscina', 5);
    T::eq(1, count($hits), 'transcript is indexed');
    T::eq('[voice note] amanhã vamos à piscina às dez', $hits[0]['body']);
    $cid = $hits[0]['conversation_id'];
    $all = \ChatMind\Chat\Conversations::allMessages($cid);
    $d = \ChatMind\Chat\Drafter::prepare(['me' => 'Vi', 'others' => ['Ze'], 'history' => $all, 'all' => $all, 'incoming' => '']);
    T::eq('[voice note] amanhã vamos à piscina às dez', $d['answering'], 'drafts answer what the voice note says');
    T::ok(str_contains(json_encode($d['prompt'], JSON_UNESCAPED_UNICODE), 'piscina'), 'prompt includes the transcript');
    T::eq([], \ChatMind\Chat\Examples::pairs($all, 'Ze'), 'spoken words are not used as typed style');
    Memory::rebuild();
    T::eq(1, count(Memory::search($u, 'piscina', 5)), 'rebuild keeps transcripts');
});

test('Photos: described by the vision model, searchable by their text, labelled as photos', function () {
    Config::set('LLM_BASE_URL', fake_llm());
    $u = sync_user('Fi');
    $t = time() - 86400;
    Sync::ingest($u, 'Fi', 'whatsapp', [['external_id' => 'f1@s.whatsapp.net', 'title' => 'Rita', 'messages' => [
        ['external_id' => 'p1', 'sender' => 'Rita', 'body' => '[image]', 'kind' => 'media', 'sent_at' => gmdate('Y-m-d H:i:s', $t)],
    ]]]);
    $rel = "media/{$u}/p1.jpg";
    @mkdir(dirname(\ChatMind\Chat\Media::abs($rel)), 0775, true);
    file_put_contents(\ChatMind\Chat\Media::abs($rel), "\xFF\xD8\xFFfake");
    T::ok(\ChatMind\Chat\Media::attach($u, 'whatsapp', 'f1@s.whatsapp.net', 'p1', $rel, 'image/jpeg', 7, null));
    $queued = (int) Database::pdo()->query("SELECT COUNT(*) FROM jobs WHERE user_id = {$u} AND kind = 'media.describe'")->fetchColumn();
    T::eq(1, $queued, 'attaching a photo queues a description');
    $rows = \ChatMind\Chat\Describer::pending($u);
    T::eq(1, count($rows));
    T::eq([1, 0], \ChatMind\Chat\Describer::run($rows, new Client('fake')));
    T::eq([], \ChatMind\Chat\Describer::pending($u), 'done photos are not described again');
    $hits = Memory::search($u, 'imperiais', 5);
    T::eq(1, count($hits), 'text read from the photo is searchable');
    T::ok(str_starts_with($hits[0]['body'], '[photo] A receipt'), 'got: ' . $hits[0]['body']);
});

test('Semantic search: finds a message by meaning, keeps exclusions, survives a missing model', function () {
    Config::set('LLM_BASE_URL', fake_llm());
    Config::set('EMBED_MODEL', 'fake-embed');
    $u = sync_user('Se');
    $t = time() - 86400;
    Sync::ingest($u, 'Se', 'whatsapp', [
        ['external_id' => 's1@s.whatsapp.net', 'title' => 'Rui', 'messages' => [wa_msg('s1', $t, 'as férias no Algarve foram ótimas'), wa_msg('s2', $t + 5, 'reunião amanhã cedo no escritório', true)]],
        ['external_id' => 's2@s.whatsapp.net', 'title' => 'Eva', 'messages' => [wa_msg('s3', $t, 'férias secretas do grupo')]],
    ]);
    $queued = (int) Database::pdo()->query("SELECT COUNT(*) FROM jobs WHERE user_id = {$u} AND kind = 'memory.embed'")->fetchColumn();
    T::eq(1, $queued, 'new messages queue one embedding job');
    T::eq([], Memory::search($u, 'vacation', 5), 'before embedding: no shared word, nothing found');
    $n = 0;
    while ($rows = \ChatMind\Chat\Embeddings::pending($u)) {
        $n += \ChatMind\Chat\Embeddings::run($rows);
    }
    T::eq(3, $n);
    $hits = Memory::search($u, 'vacation', 5);
    T::eq(2, count($hits), 'both holiday messages, not the meeting');
    T::ok(!in_array('reunião amanhã cedo no escritório', array_column($hits, 'body'), true), 'unrelated messages stay out');
    $eva = (int) Database::pdo()->query("SELECT id FROM conversations WHERE user_id = {$u} AND title = 'Eva'")->fetchColumn();
    Database::pdo()->exec("UPDATE conversations SET ai_policy = 'exclude' WHERE id = {$eva}");
    T::eq(1, count(Memory::search($u, 'vacation', 5, null, true)), 'excluded chats never reach the AI');
    T::eq('reunião amanhã cedo no escritório', Memory::search($u, 'escritório', 5)[0]['body'], 'full-text hits still come first');
    Config::set('LLM_BASE_URL', 'http://127.0.0.1:1/v1');
    T::eq(1, count(Memory::search($u, 'algarve', 5)), 'model down: full-text alone still works');
    Config::set('LLM_BASE_URL', fake_llm());
    \ChatMind\Chat\Conversations::delete($u, $eva);
    T::eq(0, (int) Database::pdo()->query("SELECT COUNT(*) FROM message_vectors v LEFT JOIN messages m ON m.id = v.message_id WHERE m.id IS NULL")->fetchColumn(), 'deleted messages take their vectors along');
});

test('Time Machine: one day across chats, cited summary, on this day, exclusions respected', function () {
    Config::set('LLM_BASE_URL', fake_llm());
    $u = sync_user('Tm');
    $day = strtotime('2025-06-14 12:00:00');
    Sync::ingest($u, 'Tm', 'whatsapp', [
        ['external_id' => 't1@s.whatsapp.net', 'title' => 'Rita', 'messages' => [wa_msg('t1', $day, 'jantar sábado às 8?'), wa_msg('t2', $day + 60, 'bora', true), wa_msg('t3', $day + 86400 * 2, 'outro dia')]],
        ['external_id' => 't2@s.whatsapp.net', 'title' => 'Segredo', 'messages' => [wa_msg('t4', $day + 30, 'coisa privada')]],
        ['external_id' => 't3@s.whatsapp.net', 'title' => 'Velho', 'messages' => [wa_msg('t5', strtotime('2023-06-14 09:00:00'), 'há dois anos')]],
    ]);
    $chats = \ChatMind\Chat\TimeMachine::day($u, '2025-06-14');
    T::eq(['Rita', 'Segredo'], array_column($chats, 'title'), 'busiest chat first, other days left out');
    T::eq(2, $chats[0]['count']);
    Database::pdo()->exec("UPDATE conversations SET ai_policy = 'exclude' WHERE user_id = {$u} AND title = 'Segredo'");
    T::eq(['Rita'], array_column(\ChatMind\Chat\TimeMachine::day($u, '2025-06-14', true), 'title'), 'excluded chats never reach the model');
    $s = \ChatMind\Chat\TimeMachine::summary(new Client('fake'), $u, '2025-06-14');
    T::ok($s['found'] && $s['sources'][0]['title'] === 'Rita', 'summary cites the chat it comes from');
    T::eq([['date' => '2023-06-14', 'messages' => 1, 'chats' => 1]], \ChatMind\Chat\TimeMachine::onThisDay($u, '2025-06-14'), 'earlier years only');
    T::eq([], \ChatMind\Chat\TimeMachine::day($u, '2025-02-30'), 'invalid dates are refused');
    T::eq(2, count(\ChatMind\Chat\TimeMachine::month($u, '2025-06')), 'calendar counts days with messages');
});

test('Photos: animated stickers are skipped instead of stalling the vision queue', function () {
    $dir = sys_get_temp_dir() . '/cm-anim-' . getmypid();
    @mkdir($dir);
    $webp = static fn (int $flags) => 'RIFF' . pack('V', 30) . 'WEBPVP8X' . pack('V', 10) . chr($flags) . str_repeat("\0", 9);
    file_put_contents("{$dir}/a.webp", $webp(0x12)); // animation + alpha
    file_put_contents("{$dir}/s.webp", $webp(0x10)); // alpha only, still image
    file_put_contents("{$dir}/p.jpg", "\xFF\xD8\xFF\xE0fake");
    T::ok(\ChatMind\Chat\Describer::animated("{$dir}/a.webp"), 'animated sticker');
    T::ok(!\ChatMind\Chat\Describer::animated("{$dir}/s.webp"), 'still WebP is described');
    T::ok(!\ChatMind\Chat\Describer::animated("{$dir}/p.jpg"), 'JPEG is described');
    array_map('unlink', glob("{$dir}/*"));
    rmdir($dir);
});
