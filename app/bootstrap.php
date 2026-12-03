<?php
declare(strict_types=1);

/**
 * ChatMind bootstrap: autoloading, configuration, error handling, session.
 * Every entry point (web, CLI, tests) requires this file first.
 */

define('CM_ROOT', dirname(__DIR__));
define('CM_VERSION', '2.0.0');

spl_autoload_register(static function (string $class): void {
    $prefix = 'ChatMind\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $path = CM_ROOT . '/app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($path)) {
        require $path;
    }
});

require CM_ROOT . '/app/helpers.php';

ChatMind\Config::load(CM_ROOT . '/.env');

date_default_timezone_set((string) ChatMind\Config::get('APP_TIMEZONE', 'UTC'));

$debug = ChatMind\Config::bool('APP_DEBUG', false);
error_reporting(E_ALL);
ini_set('display_errors', $debug ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', CM_ROOT . '/storage/logs/php-error.log');

if (PHP_SAPI !== 'cli') {
    set_exception_handler(static function (Throwable $e) use ($debug): void {
        error_log((string) $e);
        if (!headers_sent()) {
            http_response_code(500);
        }
        $wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
            || str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/api/');
        if ($wantsJson) {
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode(['ok' => false, 'error' => $debug ? $e->getMessage() : 'server_error']);
            return;
        }
        echo ChatMind\View::render('error', [
            'code' => 500,
            'message' => $debug ? $e->getMessage() : t('error.generic'),
        ], 'layouts/bare');
    });

    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('chatmind_sid');
    ini_set('session.use_strict_mode', '1'); // never adopt a session id the server did not issue
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}
