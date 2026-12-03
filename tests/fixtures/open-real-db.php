<?php
// Child process for AccountSafetyTest: tries to open the real database under CM_TESTING=1.
putenv('DB_PATH=storage/chatmind.sqlite');
putenv('CM_TESTING=1');
require dirname(__DIR__, 2) . '/app/bootstrap.php';
try {
    ChatMind\Database::pdo();
    echo 'OPENED';
} catch (Throwable $e) {
    echo 'REFUSED';
}
