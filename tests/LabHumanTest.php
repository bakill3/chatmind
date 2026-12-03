<?php
declare(strict_types=1);

/**
 * Human evaluation end to end, on a throwaway server and database: after a blind pick
 * the draft can be rated, duels keep sides hidden and count wins, and nobody can rate
 * or duel another user's runs.
 */
test('Lab: blind pick, rating and head-to-head duels', function () {
    $tmp = sys_get_temp_dir() . '/cm-labh-' . getmypid() . '-' . random_int(1000, 9999);
    @mkdir($tmp . '/storage', 0775, true);
    $db = $tmp . '/test.sqlite';
    $port = 19000 + random_int(0, 900);
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $env = array_merge(getenv(), ['DB_PATH' => $db, 'CM_STORAGE_DIR' => $tmp . '/storage', 'DB_DRIVER' => 'sqlite']);
    $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', CM_ROOT . '/public', CM_ROOT . '/public/index.php'],
        [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, CM_ROOT, $env);
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
        usleep(50000);
    }
    $cookie = '';
    $csrf = '';
    $req = static function (string $method, string $path, $body = null) use ($port, &$cookie, &$csrf): array {
        $json = is_array($body) && !isset($body['_csrf']);
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'ignore_errors' => true, 'follow_location' => 0,
            'header' => 'Content-Type: ' . ($json ? 'application/json' : 'application/x-www-form-urlencoded') . "\r\nCookie: {$cookie}\r\nX-CSRF-Token: {$csrf}\r\n",
            'content' => $body === null ? '' : ($json ? json_encode($body) : http_build_query($body)),
        ]]);
        $raw = (string) @file_get_contents("http://127.0.0.1:{$port}{$path}", false, $ctx);
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('/^Set-Cookie:\s*([^;]+)/i', $h, $m)) {
                $cookie = $m[1];
            }
        }
        if (preg_match('/name="csrf-token" content="([^"]+)"/', $raw, $c) || preg_match('/name="_csrf" value="([^"]+)"/', $raw, $c)) {
            $csrf = $c[1];
        }
        return json_decode($raw, true) ?? ['raw' => $raw];
    };
    try {
        $req('GET', '/register');
        $req('POST', '/register', ['_csrf' => $csrf, 'name' => 'Lab', 'email' => 'lab@example.test', 'password' => 'correct horse']);
        $req('GET', '/app/lab');
        $pdo = new PDO('sqlite:' . $db);
        $uid = (int) $pdo->query('SELECT id FROM users')->fetchColumn();
        $pdo->exec("INSERT INTO users (name, email, password_hash, created_at) VALUES ('Other', 'o@example.test', 'x', '2026-01-01')");
        $other = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO conversations (user_id, title, created_at) VALUES ({$uid}, 'C', '2026-01-01')");
        $cid = (int) $pdo->lastInsertId();
        $runs = [];
        foreach ([[$uid, 'qwen3:8b'], [$uid, 'qwen3.5:9b'], [$other, 'x']] as [$owner, $model]) {
            $pdo->exec("INSERT INTO eval_runs (user_id, dataset, variant, model, config_json, summary_json, created_at) VALUES ({$owner}, 'd', 'v3-rerank', '{$model}', '{}', '{}', '2026-01-01')");
            $runs[] = (int) $pdo->lastInsertId();
        }
        foreach ($runs as $k => $run) {
            foreach ([1, 2, 3] as $m) {
                $pdo->exec("INSERT INTO eval_cases (run_id, conversation_id, message_id, track, stratum, them, real_reply, draft, context_json, metrics_json)
                    VALUES ({$run}, {$cid}, {$m}, 'open', 'rich', 'vens?', 'bora', 'draft {$k} {$m}', '[]', '{}')");
            }
        }
        $n = $req('GET', "/api/lab/next?run={$runs[0]}&track=open");
        T::ok(!isset($n['real']) && in_array('bora', [$n['a'], $n['b']], true), 'the real side is not sent to the client');
        T::eq(404, (int) (($req('POST', '/api/lab/rate', ['case' => $n['case'], 'sendable' => 'as_is'])['ok'] ?? true) ? 200 : 404), 'no rating before the pick');
        $req('POST', '/api/lab/judge', ['case' => $n['case'], 'pick' => 'a']);
        T::ok($req('POST', '/api/lab/rate', ['case' => $n['case'], 'sendable' => 'edits', 'issues' => ['splitting', 'invented', 'nonsense']])['ok']);
        T::eq('splitting,invented', $pdo->query("SELECT issues FROM eval_judgments WHERE case_id = {$n['case']}")->fetchColumn(), 'unknown issues are dropped');
        $foreign = (int) $pdo->query("SELECT id FROM eval_cases WHERE run_id = {$runs[2]} LIMIT 1")->fetchColumn();
        $pdo->exec("INSERT INTO eval_judgments (case_id, choice, correct, created_at) VALUES ({$foreign}, 'real', 1, '2026-01-01')");
        T::ok(!($req('POST', '/api/lab/rate', ['case' => $foreign, 'sendable' => 'no'])['ok'] ?? false), "another user's case cannot be rated");
        $x = $req('GET', "/api/lab/duel?a={$runs[0]}&b={$runs[2]}");
        T::ok(!isset($x['key']) && !isset($x['left']), "no duels against another user's run");
        $wins = 0;
        for ($i = 0; $i < 3; $i++) {
            $d = $req('GET', "/api/lab/duel?a={$runs[1]}&b={$runs[0]}");
            T::ok(!$d['done'] && !isset($d['flip']), 'sides stay on the server');
            $pickLeft = str_starts_with($d['left'], 'draft 1'); // always pick run B (qwen3.5)
            $r = $req('POST', '/api/lab/duel', ['key' => $d['key'], 'pick' => $pickLeft ? 'left' : 'right']);
            T::eq('b', $r['winner'], 'the pick is mapped back to the right run');
            $wins = $r['score']['b'];
        }
        T::eq(3, $wins);
        T::ok($req('GET', "/api/lab/duel?a={$runs[0]}&b={$runs[1]}")['done'], 'each pair is judged once');
        T::eq(422, (int) (($req('POST', '/api/lab/duel', ['key' => $d['key'], 'pick' => 'left'])['error'] ?? '') === 'stale' ? 422 : 0), 'a pick cannot be replayed');
    } finally {
        proc_terminate($proc);
        $pdo = null;
    }
});
