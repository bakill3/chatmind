<?php
declare(strict_types=1);

/**
 * End to end against a real HTTP server, on a throwaway database and storage folder
 * (never the real one): account deletion needs the password AND the typed email,
 * always takes a backup first, and leaves an audit trail.
 */
test('Account safety: deletion is guarded, backed up and audited', function () {
    $tmp = sys_get_temp_dir() . '/cm-acct-' . getmypid() . '-' . random_int(1000, 9999);
    @mkdir($tmp . '/storage', 0775, true);
    $db = $tmp . '/test.sqlite';
    $real = realpath(CM_ROOT . '/storage/chatmind.sqlite');
    T::ok($real === false || realpath(dirname($db)) !== dirname($real), 'never the real database');
    $port = 19000 + random_int(0, 900);
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $env = array_merge(getenv(), ['DB_PATH' => $db, 'CM_STORAGE_DIR' => $tmp . '/storage', 'DB_DRIVER' => 'sqlite']);
    $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', CM_ROOT . '/public', CM_ROOT . '/public/index.php'],
        [1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, CM_ROOT, $env);
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
        usleep(50000);
    }
    $cookie = '';
    $req = static function (string $method, string $path, array $form = []) use ($port, &$cookie): array {
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'ignore_errors' => true, 'follow_location' => 0,
            'header' => "Content-Type: application/x-www-form-urlencoded\r\nCookie: {$cookie}\r\n",
            'content' => http_build_query($form),
        ]]);
        $body = (string) @file_get_contents("http://127.0.0.1:{$port}{$path}", false, $ctx);
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('/^Set-Cookie:\s*([^;]+)/i', $h, $m)) {
                $cookie = $m[1];
            }
        }
        preg_match('/name="_csrf" value="([^"]+)"/', $body, $c);
        return ['body' => $body, 'csrf' => $c[1] ?? null, 'headers' => $http_response_header ?? []];
    };
    try {
        $r = $req('GET', '/register');
        $req('POST', '/register', ['_csrf' => $r['csrf'], 'name' => 'Safe', 'email' => 'safe@example.test', 'password' => 'correct horse']);
        $s = $req('GET', '/app/settings');
        T::ok(str_contains($s['body'], 'confirm_email'), 'the form asks for the email');
        $req('POST', '/app/settings/delete-account', ['_csrf' => $s['csrf'], 'password' => 'correct horse', 'confirm_email' => 'wrong@example.test']);
        $req('POST', '/app/settings/delete-account', ['_csrf' => $s['csrf'], 'password' => 'nope', 'confirm_email' => 'safe@example.test']);
        $pdo = new PDO('sqlite:' . $db);
        T::eq(1, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(), 'wrong email or password deletes nothing');
        $req('POST', '/app/settings/delete-account', ['_csrf' => $s['csrf'], 'password' => 'correct horse', 'confirm_email' => 'SAFE@example.test']);
        T::eq(0, (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(), 'right password and email delete the account');
        $backups = glob($tmp . '/storage/backups/*before-delete*.sqlite') ?: [];
        T::eq(1, count($backups), 'a backup was taken first');
        $restored = new PDO('sqlite:' . $backups[0]);
        T::eq('safe@example.test', $restored->query('SELECT email FROM users')->fetchColumn(), 'the backup still has the account');
        $events = $pdo->query('SELECT event FROM security_events ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        T::eq(['account_created', 'delete_refused', 'delete_refused', 'backup', 'account_deleted'], $events, 'every step is in the audit trail');
    } finally {
        proc_terminate($proc);
        $pdo = $restored = null;
    }
});

test('Safety: with CM_TESTING=1 the real database can never be opened', function () {
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(CM_ROOT . '/tests/fixtures/open-real-db.php') . ' 2>&1');
    T::ok(str_contains((string) $out, 'REFUSED'), 'got: ' . trim((string) $out));
});
