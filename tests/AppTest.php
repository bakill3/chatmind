<?php
declare(strict_types=1);

use ChatMind\Chat\Conversations;
use ChatMind\Chat\Parser;
use ChatMind\Database;
use ChatMind\Http\Router;

function fresh_user(string $name = 'Alex Morgan'): int
{
    $pdo = Database::pdo();
    $pdo->prepare('INSERT INTO users (name, email, password_hash, created_at) VALUES (?, ?, ?, ?)')
        ->execute([$name, bin2hex(random_bytes(4)) . '@test.local', password_hash('secret123', PASSWORD_DEFAULT), Database::now()]);
    return (int) $pdo->lastInsertId();
}

test('App: schema migrates on an empty in-memory database', function () {
    $tables = Database::pdo()->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['conversations', 'login_attempts', 'messages', 'replies', 'users'] as $t) {
        T::ok(in_array($t, $tables, true), "table {$t} exists");
    }
});

test('App: importing the demo stores messages, stats and detects "me" from the filename', function () {
    $uid = fresh_user('Someone Else');
    $parsed = Parser::parseFile(CM_ROOT . '/samples/WhatsApp Chat with Sam Rivera.txt', 'WhatsApp Chat with Sam Rivera.txt');
    $id = Conversations::import($uid, 'Someone Else', $parsed);
    $c = Conversations::find($uid, $id);
    T::eq('Alex Morgan', $c['me'], 'the 1:1 export is named after the other person');
    T::eq('Sam Rivera', $c['title']);
    T::eq(count($parsed['messages']), $c['message_count']);
    T::eq(count($parsed['messages']), (int) Database::pdo()->query("SELECT COUNT(*) FROM messages WHERE conversation_id = {$id}")->fetchColumn());
    T::ok(isset($c['stats']['people']['Alex Morgan']), 'stats stored');
    T::eq(250, count(Conversations::messages($id, 250)));
    $page = Conversations::messages($id, 250);
    T::ok($page[0]['id'] < $page[249]['id'], 'pages are oldest-first');
});

test('App: guessMe fuzzy-matches the registered name', function () {
    T::eq('Gabi Brandão', Conversations::guessMe(['Diogo', 'Gabi Brandão'], 'Gabi Brandao', null));
    T::eq('Ana', Conversations::guessMe(['Ana', 'Rui', 'Tó'], 'Ana Sousa', null), 'first-name match');
    T::eq('Pat', Conversations::guessMe(['Pat', 'Lee'], 'Zed', null), 'falls back to first participant');
});

test('App: data is scoped per user, search and replies work, delete cascades', function () {
    $owner = fresh_user();
    $intruder = fresh_user('Mallory');
    $parsed = Parser::parseText("01/01/2024, 10:00 - Alex Morgan: the secret word is pineapple\n01/01/2024, 10:01 - Sam: noted\n");
    $id = Conversations::import($owner, 'Alex Morgan', $parsed);

    T::eq(null, Conversations::find($intruder, $id), 'other users cannot load it');
    T::eq([], Conversations::search($intruder, 'pineapple'), 'other users cannot search it');
    T::eq(1, count(Conversations::search($owner, 'pineapple')));
    T::eq([], Conversations::search($owner, '%'), 'LIKE wildcards are escaped');
    T::eq([], Conversations::search($owner, 'pine_pple'), 'underscore is literal');
    T::eq(1, count(Conversations::search($owner, 'is pine')), 'plain substrings still match');

    $rid = Conversations::saveReply($id, 'hi', 'hello there', 'approved', 'match', 'test');
    T::eq(1, count(Conversations::replies($id, 'approved')));
    T::eq(false, Conversations::deleteReply($intruder, $rid), 'cannot delete someone else’s reply');

    Conversations::update($intruder, $id, ['title' => 'hacked']);
    T::eq('Sam', Conversations::find($owner, $id)['title'], 'cannot rename someone else’s chat');
    Conversations::update($owner, $id, ['title' => 'Renamed', 'user_id' => $intruder]);
    $c = Conversations::find($owner, $id);
    T::eq('Renamed', $c['title']);
    T::eq($owner, (int) $c['user_id'], 'non-whitelisted fields are ignored');

    Conversations::delete($owner, $id);
    T::eq(null, Conversations::find($owner, $id));
    T::eq(0, (int) Database::pdo()->query("SELECT COUNT(*) FROM messages WHERE conversation_id = {$id}")->fetchColumn());
    T::eq(0, (int) Database::pdo()->query("SELECT COUNT(*) FROM replies WHERE conversation_id = {$id}")->fetchColumn());
});

test('Router: placeholders, numeric ids and method mismatch', function () {
    $r = new Router();
    $r->get('/app/c/{id}', fn () => 'show');
    $r->post('/api/c/{id}/reply', fn () => 'reply');
    $r->get('/lang/{code}', fn () => 'lang');
    [$h, $p] = $r->match('GET', '/app/c/42');
    T::eq('show', $h());
    T::eq(['id' => '42'], $p);
    T::eq(null, $r->match('GET', '/app/c/abc')[0], '{id} only matches digits');
    T::eq(['code' => 'pt'], $r->match('GET', '/lang/pt')[1]);
    [$h, , $mismatch] = $r->match('GET', '/api/c/1/reply');
    T::eq(null, $h);
    T::eq(true, $mismatch);
    T::eq('show', $r->match('GET', '/app/c/42/')[0](), 'trailing slash tolerated');
});

test('i18n: every key in en.php exists in pt.php', function () {
    $en = require CM_ROOT . '/lang/en.php';
    $pt = require CM_ROOT . '/lang/pt.php';
    $missing = array_diff(array_keys($en), array_keys($pt));
    // Brand names that are identical in both languages may be omitted from pt.php.
    $missing = array_values(array_diff($missing, ['source.whatsapp', 'source.telegram']));
    T::eq([], $missing, 'untranslated keys');
});

test('i18n: every t() key used in views and controllers is defined', function () {
    $en = require CM_ROOT . '/lang/en.php';
    $files = array_merge(glob(CM_ROOT . '/views/*/*.php'), glob(CM_ROOT . '/views/*.php'), glob(CM_ROOT . '/app/*/*.php'), glob(CM_ROOT . '/app/*.php'));
    $missing = [];
    foreach ($files as $f) {
        // Only literal keys: t('a.b') or t('a.b', [...]). Concatenated keys are skipped.
        preg_match_all("/\\bt\\('([a-z_]+\\.[a-z0-9_]+)'\\s*[,)]/", (string) file_get_contents($f), $m);
        foreach ($m[1] as $key) {
            if (!isset($en[$key])) {
                $missing[] = basename($f) . ': ' . $key;
            }
        }
    }
    T::eq([], array_values(array_unique($missing)));
});
