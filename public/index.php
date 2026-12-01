<?php
declare(strict_types=1);

/*
 * ChatMind front controller.
 *   php -S 127.0.0.1:8000 -t public public/index.php
 */

// Let the built-in dev server serve static files directly.
if (PHP_SAPI === 'cli-server') {
    $file = __DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($file !== __FILE__ && is_file($file)) {
        return false;
    }
}

require dirname(__DIR__) . '/app/bootstrap.php';

use ChatMind\Controllers\AppController;
use ChatMind\Controllers\AuthController;
use ChatMind\Controllers\ConversationController;
use ChatMind\Controllers\ReplyController;
use ChatMind\Http\Auth;
use ChatMind\Http\Response;
use ChatMind\Http\Router;
use ChatMind\I18n;

Response::securityHeaders();
I18n::setLocale(I18n::detect(Auth::user()));

$r = new Router();

// Public
$r->get('/', [AuthController::class, 'landing']);
$r->get('/login', [AuthController::class, 'showLogin']);
$r->post('/login', [AuthController::class, 'login']);
$r->get('/register', [AuthController::class, 'showRegister']);
$r->post('/register', [AuthController::class, 'register']);
$r->post('/logout', [AuthController::class, 'logout']);
$r->get('/lang/{code}', [AuthController::class, 'setLocale']);

// App
$r->get('/app', [AppController::class, 'dashboard']);
$r->post('/app/import', [AppController::class, 'import']);
$r->post('/app/demo', [AppController::class, 'demo']);
$r->get('/app/settings', [AppController::class, 'settings']);
$r->post('/app/settings', [AppController::class, 'saveSettings']);
$r->get('/app/settings/export', [AppController::class, 'export']);
$r->post('/app/settings/delete-account', [AppController::class, 'deleteAccount']);
$r->get('/app/c/{id}', [ConversationController::class, 'show']);
$r->post('/app/c/{id}/delete', [ConversationController::class, 'delete']);

// JSON / streaming API
$r->get('/api/llm/status', [AppController::class, 'llmStatus']);
$r->get('/api/search', [AppController::class, 'search']);
$r->get('/api/c/{id}/messages', [ConversationController::class, 'messages']);
$r->post('/api/c/{id}/update', [ConversationController::class, 'update']);
$r->post('/api/c/{id}/profile', [ConversationController::class, 'profile']);
$r->post('/api/c/{id}/reply', [ReplyController::class, 'generate']);
$r->post('/api/c/{id}/replies', [ReplyController::class, 'save']);
$r->post('/api/replies/{id}/delete', [ReplyController::class, 'delete']);

$r->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');
