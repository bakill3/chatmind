<?php
declare(strict_types=1);

use ChatMind\Chat\Outbox;
use ChatMind\Chat\Sync;
use ChatMind\Database;

test('Outbox: sends only when connected, rate-limited, attempted once, reported back', function () {
    $u = sync_user('Oz');
    Sync::ingest($u, 'Oz', 'whatsapp', [['external_id' => 'o1@s.whatsapp.net', 'title' => 'Pat', 'messages' => [wa_msg('o1', time() - 60, 'olá')]]]);
    $c = Database::pdo()->query("SELECT * FROM conversations WHERE user_id = {$u}")->fetch();
    $pdo = Database::pdo();
    $pdo->prepare('DELETE FROM connections WHERE user_id = ?')->execute([$u]);
    T::eq('send.offline', Outbox::queue($u, $c, 'oi'), 'not connected: refused');
    $pdo->prepare("INSERT INTO connections (user_id, provider, status, created_at, updated_at) VALUES (?, 'whatsapp', 'connected', ?, ?)")->execute([$u, Database::now(), Database::now()]);
    T::eq('send.invalid', Outbox::queue($u, $c, '   '));
    T::eq('send.unsupported', Outbox::queue($u, ['source' => 'upload'] + $c, 'oi'), 'uploaded chats cannot send');
    $id = Outbox::queue($u, $c, 'bora às 8');
    T::ok(is_int($id));
    T::eq([], Outbox::claim([$u + 999]), 'other users get nothing');
    $got = Outbox::claim([$u]);
    T::eq([['id' => $id, 'user_id' => $u, 'chat' => 'o1@s.whatsapp.net', 'body' => 'bora às 8']], $got);
    T::eq([], Outbox::claim([$u]), 'handed over once');
    Outbox::result($id, true, null);
    T::eq('sent', Outbox::status($u, $id)['status']);
    Outbox::result($id, false, 'late');
    T::eq('sent', Outbox::status($u, $id)['status'], 'a final state never changes');
    T::eq(null, Outbox::status($u + 999, $id), 'status is private');
    // A send the bridge never confirmed is failed, not retried.
    $id2 = Outbox::queue($u, $c, 'segunda');
    Outbox::claim([$u]);
    $pdo->prepare('UPDATE outbox SET updated_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 600), $id2]);
    Outbox::claim([$u]);
    T::eq('failed', Outbox::status($u, $id2)['status']);
    for ($i = 0; $i < Outbox::PER_MINUTE; $i++) {
        Outbox::queue($u, $c, "m{$i}");
    }
    T::eq('send.rate', Outbox::queue($u, $c, 'mais uma'), 'rate limited');
});
