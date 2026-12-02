<?php
declare(strict_types=1);

use ChatMind\Chat\Conversations;
use ChatMind\Chat\Media;
use ChatMind\Chat\Sync;
use ChatMind\Database;

/** Write a fake synced file under storage/ and return its relative path. */
function media_file(string $rel, string $bytes = 'data'): string
{
    $abs = Media::abs($rel);
    @mkdir(dirname($abs), 0775, true);
    file_put_contents($abs, $bytes);
    return $rel;
}

function media_user(): int
{
    $pdo = Database::pdo();
    $pdo->prepare('INSERT INTO users (name, email, password_hash, created_at) VALUES (?, ?, ?, ?)')
        ->execute(['Media Tester', bin2hex(random_bytes(4)) . '@media.test', 'x', Database::now()]);
    return (int) $pdo->lastInsertId();
}

test('Media: bridge-reported paths are validated strictly', function () {
    $uid = media_user();
    $good = media_file("media/{$uid}/2026-12/" . str_repeat('a', 32) . '.jpg');
    $avatar = media_file("avatars/{$uid}/" . str_repeat('b', 32) . '.jpg');
    T::ok(Media::valid($uid, $good, 'media'));
    T::ok(Media::valid($uid, $avatar, 'avatars'));
    T::eq(false, Media::valid($uid + 1, $good, 'media'), "another user's path is rejected");
    T::eq(false, Media::valid($uid, "media/{$uid}/2026-12/../../bridge.key", 'media'), 'traversal is rejected');
    T::eq(false, Media::valid($uid, '../app/Config.php', 'media'));
    T::eq(false, Media::valid($uid, "media/{$uid}/2026-12/" . str_repeat('c', 32) . '.jpg', 'media'), 'missing files are rejected');
    T::eq(false, Media::valid($uid, $good, 'avatars'), 'media paths are not avatars');
    Media::delete([$good, $avatar]);
});

test('Media: attach to synced messages, owner-only access, cleanup on delete', function () {
    $uid = media_user();
    $other = media_user();
    Sync::ingest($uid, 'Media Tester', 'whatsapp', [['external_id' => 'p@s.whatsapp.net', 'title' => 'Pat', 'messages' => [
        ['external_id' => 'IMG1', 'ts' => 1000, 'body' => '[photo]', 'kind' => 'media'],
        ['external_id' => 'TXT1', 'ts' => 1001, 'body' => 'nice pic', 'from_me' => true],
    ]]]);
    $c = Conversations::forUser($uid)[0];
    $rel = media_file("media/{$uid}/2026-12/" . str_repeat('d', 32) . '.jpg', 'jpegbytes');
    $avatar = media_file("avatars/{$uid}/" . str_repeat('e', 32) . '.jpg');

    T::eq(false, Media::attach($uid, 'whatsapp', 'p@s.whatsapp.net', 'NOPE', $rel, 'image/jpeg', 9, null), 'unknown message: retry later');
    T::ok(Media::attach($uid, 'whatsapp', 'p@s.whatsapp.net', 'IMG1', $rel, 'image/jpeg', 9, null));
    T::ok(Media::setAvatar($uid, 'whatsapp', 'p@s.whatsapp.net', $avatar));

    $msgs = Conversations::messages($c['id'], 10);
    T::eq(1, (int) $msgs[0]['has_media']);
    T::eq('image/jpeg', $msgs[0]['media_mime']);
    T::ok(!array_key_exists('media_path', $msgs[0]), 'file paths are never sent to the browser');
    T::eq(0, (int) $msgs[1]['has_media']);
    T::eq([(int) $msgs[0]['id']], array_map('intval', array_column(Conversations::mediaReady($c['id'], [$msgs[0]['id'], $msgs[1]['id']]), 'id')));

    T::ok(Conversations::mediaFile($uid, (int) $msgs[0]['id']) !== null);
    T::eq(null, Conversations::mediaFile($other, (int) $msgs[0]['id']), "other users can't fetch the file");
    T::ok(str_starts_with((string) Conversations::find($uid, $c['id'])['avatar_url'], '/avatar/' . $c['id']));

    Conversations::delete($uid, $c['id']);
    T::eq(false, is_file(Media::abs($rel)), 'media file removed with the conversation');
    T::eq(false, is_file(Media::abs($avatar)), 'avatar removed with the conversation');
});

test('Helpers: human_bytes', function () {
    T::eq('', human_bytes(0));
    T::eq('512 B', human_bytes(512));
    T::eq('1.5 KB', human_bytes(1536));
    T::eq('2 MB', human_bytes(2 * 1024 * 1024));
});
