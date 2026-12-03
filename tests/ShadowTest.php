<?php
declare(strict_types=1);

use ChatMind\Chat\Shadow;
use ChatMind\Chat\Sync;
use ChatMind\Config;
use ChatMind\Database;
use ChatMind\Jobs\Queue;

/** Start the fake LLM once per test run; returns its base URL. */
function fake_llm(): string
{
    static $url = null, $proc = null;
    if ($url === null) {
        $port = 18000 + random_int(0, 900);
        $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", CM_ROOT . '/tests/fixtures/fake-llm.php'], [1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes);
        $url = "http://127.0.0.1:{$port}/v1";
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(50000);
        }
        register_shutdown_function(static fn () => proc_terminate($proc));
    }
    return $url;
}

test('Queue: jobs are delayed, claimed once and retried on failure', function () {
    $uid = sync_user();
    $id = Queue::push($uid, 'x.test', ['a' => 1], 3600);
    T::eq(null, Queue::claim(), 'delayed job is not ready');
    Database::pdo()->prepare('UPDATE jobs SET run_after = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 1), $id]);
    $job = Queue::claim();
    T::eq($id, (int) $job['id']);
    T::eq(['a' => 1], $job['payload']);
    T::eq(null, Queue::claim(), 'a running job is not handed out twice');
    Queue::fail($job, 'boom');
    T::eq('queued', Database::pdo()->query("SELECT status FROM jobs WHERE id = {$id}")->fetchColumn(), 'retried with backoff');
});

test('Shadow: drafts live incoming messages and pairs them with the real reply', function () {
    // Earlier tests may leave jobs behind: this one counts and claims only its own.
    $mine = static fn (int $uid) => (int) Database::pdo()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'shadow.draft' AND status = 'queued' AND user_id = {$uid}")->fetchColumn();
    Config::set('LLM_BASE_URL', fake_llm());
    Config::set('LLM_MODEL', 'fake');
    $uid = sync_user('Jo');
    Database::pdo()->prepare('UPDATE users SET shadow_mode = 1 WHERE id = ?')->execute([$uid]);
    $t = time();
    $chat = static fn (array $m) => [['external_id' => 's@s.whatsapp.net', 'title' => 'Sam', 'messages' => $m]];
    // History is old: no drafts for it.
    Sync::ingest($uid, 'Jo', 'whatsapp', $chat([wa_msg('h1', $t - 86400, 'old msg'), wa_msg('h2', $t - 86300, 'old reply', true)]));
    T::eq(0, $mine($uid), 'history sync does not trigger drafts');
    Sync::ingest($uid, 'Jo', 'whatsapp', $chat([wa_msg('l1', $t - 5, 'bora jantar?')]));
    T::eq(1, $mine($uid), 'a fresh incoming message queues one draft');
    Database::pdo()->exec("UPDATE jobs SET status = 'done' WHERE user_id <> {$uid}");
    Database::pdo()->exec("UPDATE jobs SET run_after = '2000-01-01 00:00:00'");
    $job = Queue::claim(['shadow.draft']);
    $sid = Shadow::draft($uid, (int) $job['payload']['conversation'], (int) $job['payload']['trigger']);
    Queue::done((int) $job['id']);
    T::ok($sid > 0, 'draft stored');
    T::eq('bora ya', Database::pdo()->query("SELECT draft FROM shadow_drafts WHERE id = {$sid}")->fetchColumn());
    // The user answers from the phone: the draft is paired with the whole reply burst.
    Sync::ingest($uid, 'Jo', 'whatsapp', $chat([wa_msg('r1', $t - 2, 'siga', true), wa_msg('r2', $t - 1, 'às 8?', true)]));
    $row = Database::pdo()->query("SELECT real_reply, matched_at FROM shadow_drafts WHERE id = {$sid}")->fetch();
    T::eq("siga\nàs 8?", $row['real_reply']);
    T::ok($row['matched_at'] !== null);
    T::eq(1, Shadow::stats($uid)['drafts']);
});

test('Shadow: can be switched off, and excluded chats are never drafted', function () {
    $uid = sync_user('Kim');
    Database::pdo()->prepare('UPDATE users SET shadow_mode = 0 WHERE id = ?')->execute([$uid]);
    Sync::ingest($uid, 'Kim', 'whatsapp', [['external_id' => 'k@s.whatsapp.net', 'title' => 'K', 'messages' => [wa_msg('k1', time() - 3, 'hey')]]]);
    T::eq(0, (int) Database::pdo()->query("SELECT COUNT(*) FROM jobs WHERE user_id = {$uid} AND kind = 'shadow.draft'")->fetchColumn(), 'switched off: nothing is queued');
    Database::pdo()->prepare("UPDATE users SET shadow_mode = 1 WHERE id = ?")->execute([$uid]);
    Database::pdo()->prepare("UPDATE conversations SET ai_policy = 'exclude' WHERE user_id = ?")->execute([$uid]);
    Sync::ingest($uid, 'Kim', 'whatsapp', [['external_id' => 'k@s.whatsapp.net', 'title' => 'K', 'messages' => [wa_msg('k2', time() - 1, 'hey?')]]]);
    T::eq(0, (int) Database::pdo()->query("SELECT COUNT(*) FROM jobs WHERE user_id = {$uid} AND kind = 'shadow.draft'")->fetchColumn(), 'excluded chats are ignored');
});

test('AI policy: changing it drops cached pools, deleting a chat drops its shadow drafts', function () {
    $uid = sync_user('Lu');
    Sync::ingest($uid, 'Lu', 'whatsapp', [['external_id' => 'l@s.whatsapp.net', 'title' => 'L', 'messages' => [wa_msg('p1', time() - 99999, 'oi'), wa_msg('p2', time() - 99990, 'olá', true)]]]);
    $cid = (int) Database::pdo()->query("SELECT id FROM conversations WHERE user_id = {$uid}")->fetchColumn();
    \ChatMind\Chat\Examples::pool($uid, 0);
    $file = (getenv('CM_STORAGE_DIR') ?: CM_ROOT . '/storage') . "/lab/pool-{$uid}.json";
    T::ok(is_file($file), 'pool cached');
    \ChatMind\Chat\Conversations::update($uid, $cid, ['ai_policy' => 'isolated']);
    T::ok(!is_file($file), 'policy change drops the cache');
    T::eq('isolated', \ChatMind\Chat\Conversations::find($uid, $cid)['ai_policy']);
    T::eq([], \ChatMind\Chat\Examples::pool($uid, 0), 'isolated chats lend no examples');
    Database::pdo()->prepare('INSERT INTO shadow_drafts (conversation_id, trigger_id, draft, model, created_at) VALUES (?, ?, ?, ?, ?)')->execute([$cid, 999000 + $uid, 'x', 'm', Database::now()]);
    \ChatMind\Chat\Conversations::delete($uid, $cid);
    T::eq(0, (int) Database::pdo()->query("SELECT COUNT(*) FROM shadow_drafts WHERE conversation_id = {$cid}")->fetchColumn());
});

test('Shadow: a different decision is told apart from a style miss', function () {
    $same = static fn (string $a, string $b) => \ChatMind\Chat\Shadow::intent($a, $b)['same'];
    T::eq(false, $same('bora, às 8 lá estou', 'não posso hoje'), 'yes vs no is a different decision');
    T::eq(true, $same('siiim bora', 'claro'), 'two short yeses mean the same');
    T::eq(true, $same('n consigo', 'nao dá mesmo'), 'two short noes mean the same');
    T::eq(false, $same('ok', 'a que horas?'), 'an answer is not a question');
    T::eq(true, $same('o jantar de sábado ficou marcado para as oito', 'jantar sabado as 8 ta marcado'), 'shared content words, accents folded');
    T::eq(false, $same('o jantar de sábado ficou marcado', 'amanhã vou ao ginásio com a Rita'), 'different topics');
});

test('Resources: background jobs wait for memory, disk and the user, nothing is dropped', function () {
    $held = static fn (?int $mem, ?int $disk, int $idle) => \ChatMind\Jobs\Resources::held(['commit_mb' => $mem, 'disk_mb' => $disk, 'idle_s' => $idle])['kinds'];
    T::eq([], $held(8000, 50000, 9999), 'plenty of everything: all jobs run');
    T::eq([], $held(null, null, 9999), 'unknown platform: never blocks');
    T::eq(\ChatMind\Jobs\Resources::MODEL_JOBS, \ChatMind\Jobs\Resources::held(['commit_mb' => 9000, 'disk_mb' => 90000, 'idle_s' => 9999, 'training' => true])['kinds'], 'fine-tuning owns the GPU');
    T::eq(\ChatMind\Jobs\Resources::MODEL_JOBS, $held(1500, 50000, 9999), 'low memory: every model job waits');
    T::eq(\ChatMind\Jobs\Resources::MODEL_JOBS, $held(8000, 900, 9999), 'low disk (page file cannot grow): every model job waits');
    T::eq(\ChatMind\Jobs\Resources::SWAPPING, $held(8000, 50000, 30), 'user drafting: jobs that swap models wait, shadow drafts go on');
    $uid = sync_user('Res');
    $a = Queue::push($uid, 'media.describe', []);
    $b = Queue::push($uid, 'shadow.draft', ['conversation' => 1, 'trigger' => 1]);
    $job = Queue::claim(null, \ChatMind\Jobs\Resources::SWAPPING);
    T::ok($job !== null && (int) $job['id'] !== $a, 'held kinds are skipped, not claimed');
    T::eq('queued', Database::pdo()->query("SELECT status FROM jobs WHERE id = {$a}")->fetchColumn(), 'and stay queued for later');
    Database::pdo()->exec("DELETE FROM jobs WHERE id IN ({$a}, {$b})");
});
