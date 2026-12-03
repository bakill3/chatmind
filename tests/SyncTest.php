<?php
declare(strict_types=1);

use ChatMind\Chat\Conversations;
use ChatMind\Chat\Profile;
use ChatMind\Chat\PromptBuilder;
use ChatMind\Chat\Sync;
use ChatMind\Database;

function sync_user(string $name = 'Alex Morgan'): int
{
    $pdo = Database::pdo();
    $pdo->prepare('INSERT INTO users (name, email, password_hash, created_at) VALUES (?, ?, ?, ?)')
        ->execute([$name, bin2hex(random_bytes(4)) . '@sync.test', 'x', Database::now()]);
    return (int) $pdo->lastInsertId();
}

function wa_msg(string $id, int $ts, string $body, bool $fromMe = false, string $sender = ''): array
{
    return ['external_id' => $id, 'ts' => $ts, 'body' => $body, 'from_me' => $fromMe, 'sender' => $sender, 'kind' => 'text'];
}

test('Sync: creates conversations, dedupes resent messages and keeps chronological order', function () {
    $uid = sync_user();
    $chat = fn (array $msgs, string $title = '+351 912 345 678') => [['external_id' => '351912345678@s.whatsapp.net', 'title' => $title, 'messages' => $msgs]];

    // History arrives newest chunk first, then an older chunk, then a live message.
    $r1 = Sync::ingest($uid, 'Alex Morgan', 'whatsapp', $chat([wa_msg('C', 3000, 'third', true), wa_msg('D', 4000, 'fourth')]));
    $r2 = Sync::ingest($uid, 'Alex Morgan', 'whatsapp', $chat([wa_msg('A', 1000, 'first'), wa_msg('B', 2000, 'second', true)], 'Sam Rivera'));
    $r3 = Sync::ingest($uid, 'Alex Morgan', 'whatsapp', $chat([wa_msg('D', 4000, 'fourth'), wa_msg('E', 5000, 'fifth')]));

    T::eq([1, 2], [$r1['conversations'], $r1['messages']]);
    T::eq([0, 2], [$r2['conversations'], $r2['messages']]);
    T::eq(1, $r3['messages'], 'already-imported message D is ignored');

    $convs = Conversations::forUser($uid);
    T::eq(1, count($convs));
    $c = Conversations::find($uid, $convs[0]['id']);
    T::eq('Sam Rivera', $c['title'], 'phone-number title upgraded once the contact name is known');
    T::eq('Alex Morgan', $c['me']);
    T::eq(5, $c['message_count']);
    $all = Conversations::messages($c['id'], 50);
    T::eq(['first', 'second', 'third', 'fourth', 'fifth'], array_column($all, 'body'), 'ordered by time, not arrival');
    T::eq('Alex Morgan', $all[1]['sender'], 'from_me messages are attributed to the user');

    // Paging and live cursors follow time order too.
    T::eq(['first', 'second'], array_column(Conversations::messages($c['id'], 50, (int) $all[2]['id']), 'body'));
    T::eq(['fourth', 'fifth'], array_column(Conversations::after($c['id'], (int) $all[2]['id']), 'body'));
    T::ok(Conversations::hasMoreBefore($c['id'], (int) $all[1]['id']));
    T::eq(false, Conversations::hasMoreAfter($c['id'], (int) $all[4]['id']));

    // Stats are recomputed lazily.
    T::eq('1', (string) $c['stats_stale']);
    $fresh = Conversations::ensureStats($uid, $c);
    T::eq(5, $fresh['stats']['total']);
    T::eq('0', (string) $fresh['stats_stale']);
});

test('Sync: messages without an explicit kind are stored as text, unknown kinds too', function () {
    $uid = sync_user();
    $r = Sync::ingest($uid, 'Alex Morgan', 'whatsapp', [['external_id' => 'k@s.whatsapp.net', 'title' => 'K', 'messages' => [
        ['external_id' => 'n1', 'ts' => 10, 'body' => 'no kind field'],
        ['external_id' => 'n2', 'ts' => 11, 'body' => 'weird kind', 'kind' => 'hologram'],
        ['external_id' => 'n3', 'ts' => 12, 'body' => '[photo]', 'kind' => 'media'],
    ]]]);
    T::eq(3, $r['messages'], 'nothing silently dropped');
    $msgs = Conversations::messages(Conversations::forUser($uid)[0]['id'], 10);
    T::eq(['text', 'text', 'media'], array_column($msgs, 'kind'));
});

test('Sync: renaming by the user is not overwritten, other users are isolated', function () {
    $a = sync_user();
    $b = sync_user('Someone Else');
    $msgs = [['external_id' => 'g1@g.us', 'title' => 'Trip', 'is_group' => true, 'messages' => [wa_msg('x1', 100, 'hi', false, 'Lee')]]];
    Sync::ingest($a, 'Alex Morgan', 'whatsapp', $msgs);
    $cid = Conversations::forUser($a)[0]['id'];
    Conversations::update($a, $cid, ['title' => 'Lisbon trip']);
    Sync::ingest($a, 'Alex Morgan', 'whatsapp', [['external_id' => 'g1@g.us', 'title' => 'Trip 2026', 'messages' => [wa_msg('x2', 200, 'yo', true)]]]);
    T::eq('Lisbon trip', Conversations::find($a, $cid)['title']);
    T::eq([], Conversations::forUser($b), 'user B sees nothing');
    Sync::ingest($b, 'Someone Else', 'whatsapp', $msgs);
    T::eq(1, count(Conversations::forUser($b)), 'same WhatsApp chat id is a separate conversation per user');
});

test('Profile: learns from every conversation and feeds thin chats', function () {
    $uid = sync_user('Jo');
    $msgs = [];
    for ($i = 0; $i < 30; $i++) {
        $msgs[] = wa_msg("m{$i}", 1000 + $i * 60, 'haha ok see u ' . $i, true);
        $msgs[] = wa_msg("t{$i}", 1030 + $i * 60, 'Sounds good!');
    }
    Sync::ingest($uid, 'Jo', 'whatsapp', [['external_id' => 'a@s.whatsapp.net', 'title' => 'A', 'messages' => array_slice($msgs, 0, 30)]]);
    Sync::ingest($uid, 'Jo', 'whatsapp', [['external_id' => 'b@s.whatsapp.net', 'title' => 'B', 'messages' => array_slice($msgs, 30)]]);

    $fp = Profile::fingerprint($uid);
    T::eq(30, $fp['messages'], 'my messages from both chats');
    T::eq('haha', $fp['laugh']);
    T::eq(2, Profile::summary($uid)['profile']['conversations']);

    [$sys] = PromptBuilder::build(ctx([
        'fingerprint' => null,
        'global_fingerprint' => $fp,
        'persona' => ['summary' => 'Easygoing and funny.', 'quirks' => ['says "see u"']],
        'approved' => [],
        'approved_elsewhere' => [['incoming' => 'lunch?', 'reply' => 'always down']],
    ]));
    T::contains('across all their chats', $sys['content'], 'thin chats use the global profile');
    T::contains('Easygoing and funny.', $sys['content']);
    T::contains('says "see u"', $sys['content']);
    T::contains('always down', $sys['content'], 'approved replies from other chats are used as examples');

    Sync::ingest($uid, 'Jo', 'whatsapp', [['external_id' => 'a@s.whatsapp.net', 'title' => 'A', 'messages' => [wa_msg('new1', 99999, 'brand new', true)]]]);
    T::eq(null, Database::pdo()->query("SELECT profile_json FROM users WHERE id = {$uid}")->fetchColumn(), 'new messages invalidate the cached profile');
});

test('Database: an existing 2.0.0 database is upgraded in place', function () {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    // Base schema only, no cm_meta table, existing data: what 2.0.0 created.
    foreach (array_filter(array_map('trim', explode(';', (string) file_get_contents(CM_ROOT . '/database/schema.sqlite.sql')))) as $sql) {
        $pdo->exec($sql);
    }
    $pdo->exec("INSERT INTO users (name, email, password_hash, created_at) VALUES ('Old', 'old@x.io', 'h', '2025-01-01')");
    $previous = Database::pdo();
    Database::use($pdo);
    try {
        $cols = array_column($pdo->query('PRAGMA table_info(messages)')->fetchAll(), 'name');
        T::ok(in_array('external_id', $cols, true), 'messages.external_id added');
        T::ok(in_array('media_path', $cols, true), 'messages.media_path added');
        T::ok((bool) $pdo->query("SELECT 1 FROM sqlite_master WHERE name = 'connections'")->fetchColumn(), 'connections table created');
        T::eq('Old', $pdo->query('SELECT name FROM users')->fetchColumn(), 'existing data kept');
        T::eq('11', $pdo->query("SELECT meta_value FROM cm_meta WHERE meta_key = 'schema_version'")->fetchColumn());
        Database::use($pdo); // running again is a no-op
        T::eq('11', $pdo->query("SELECT meta_value FROM cm_meta WHERE meta_key = 'schema_version'")->fetchColumn());
    } finally {
        Database::use($previous);
    }
});

test('Profile: bursts and reply times are measured per chat, not pooled', function () {
    $uid = sync_user('Jo');
    // Two chats, each: them, me, me (bursts of 2), repeated.
    foreach (['a', 'b'] as $c) {
        $msgs = [];
        for ($i = 0; $i < 10; $i++) {
            $t = 5000 + $i * 600;
            $msgs[] = wa_msg("{$c}t{$i}", $t, 'question ' . $i);
            $msgs[] = wa_msg("{$c}m{$i}", $t + 60, 'ok', true);
            $msgs[] = wa_msg("{$c}n{$i}", $t + 70, 'sure', true);
        }
        Sync::ingest($uid, 'Jo', 'whatsapp', [['external_id' => "{$c}@s.whatsapp.net", 'title' => strtoupper($c), 'messages' => $msgs]]);
    }
    $fp = Profile::fingerprint($uid);
    T::eq(40, $fp['messages']);
    T::eq(2.0, (float) $fp['avg_burst'], 'two messages per turn, not one giant burst');
    T::eq(60.0, (float) $fp['median_reply_s']);
});
