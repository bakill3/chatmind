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
use ChatMind\Controllers\ConnectionsController;
use ChatMind\Controllers\ConversationController;
use ChatMind\Controllers\LabController;
use ChatMind\Controllers\TimeController;
use ChatMind\Controllers\MediaController;
use ChatMind\Controllers\MemoryController;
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
$r->get('/app/lab', [LabController::class, 'page']);
$r->get('/app/time', [TimeController::class, 'page']);
$r->post('/api/time/summary', [TimeController::class, 'summary']);
$r->get('/app/memory', [MemoryController::class, 'page']);
$r->post('/api/memory/ask', [MemoryController::class, 'ask']);
$r->get('/api/lab/next', [LabController::class, 'next']);
$r->post('/api/lab/judge', [LabController::class, 'judge']);
$r->post('/api/lab/rate', [LabController::class, 'rate']);
$r->get('/api/lab/duel', [LabController::class, 'duel']);
$r->post('/api/lab/duel', [LabController::class, 'duelPick']);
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
$r->post('/api/c/{id}/send', [ReplyController::class, 'send']);
$r->get('/api/outbox/{id}', [ReplyController::class, 'sendStatus']);
$r->post('/api/c/{id}/replies', [ReplyController::class, 'save']);
$r->post('/api/replies/{id}/delete', [ReplyController::class, 'delete']);

// Live connections (browser) and the local bridge (bridge key auth)
$r->get('/api/connections', [ConnectionsController::class, 'list']);
$r->post('/api/connections/{provider}/connect', [ConnectionsController::class, 'connect']);
$r->post('/api/connections/{provider}/disconnect', [ConnectionsController::class, 'disconnect']);
$r->post('/api/profile/persona', [ConnectionsController::class, 'persona']);
$r->post('/api/bridge/{provider}/poll', [ConnectionsController::class, 'poll']);
$r->post('/api/bridge/{provider}/state', [ConnectionsController::class, 'state']);
$r->post('/api/bridge/{provider}/messages', [ConnectionsController::class, 'messages']);
$r->post('/api/bridge/{provider}/media', [ConnectionsController::class, 'media']);
$r->post('/api/bridge/{provider}/avatar', [ConnectionsController::class, 'avatar']);
$r->post('/api/bridge/{provider}/sent', [ConnectionsController::class, 'sent']);

// Synced files (owner only) and the live sidebar feed
$r->get('/media/{id}', [MediaController::class, 'media']);
$r->get('/avatar/{id}', [MediaController::class, 'avatar']);
$r->get('/api/conversations', [AppController::class, 'conversationsFeed']);

$r->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');
