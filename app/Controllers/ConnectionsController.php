<?php
declare(strict_types=1);

namespace ChatMind\Controllers;

use ChatMind\Chat\Media;
use ChatMind\Chat\Outbox;
use ChatMind\Chat\Profile;
use ChatMind\Chat\Sync;
use ChatMind\Database;
use ChatMind\Http\Auth;
use ChatMind\Http\Bridge;
use ChatMind\Http\Csrf;
use ChatMind\Http\Response;
use ChatMind\Llm\Client;
use RuntimeException;

/**
 * Live connections (WhatsApp via the local bridge).
 *  - /api/connections*        used by the browser (session + CSRF)
 *  - /api/bridge/*            used by bridge/whatsapp (bridge key)
 */
final class ConnectionsController
{
    private const PROVIDERS = ['whatsapp'];
    /** Statuses for which the bridge should keep a session running. */
    private const RUNNING = ['pending', 'qr', 'connecting', 'connected'];

    // ---- Browser API ----------------------------------------------------------

    public static function list(): void
    {
        $user = Auth::require();
        session_write_close();
        Bridge::key(); // a bridge started before ChatMind (e.g. Docker) waits for this file
        Response::json(['ok' => true, 'connections' => self::forUser($user['id'])]);
    }

    public static function connect(array $p): void
    {
        $user = Auth::require();
        Csrf::verify();
        $provider = self::provider($p);
        self::upsert($user['id'], $provider, ['status' => 'pending', 'qr' => null, 'error' => null, 'progress' => null]);
        Response::json(['ok' => true, 'connections' => self::forUser($user['id'])]);
    }

    public static function disconnect(array $p): void
    {
        $user = Auth::require();
        Csrf::verify();
        $provider = self::provider($p);
        // The bridge logs the linked device out, deletes its session files and reports 'disconnected'.
        self::upsert($user['id'], $provider, ['status' => Bridge::online($provider) ? 'logout' : 'disconnected', 'qr' => null]);
        Response::json(['ok' => true, 'connections' => self::forUser($user['id'])]);
    }

    /** AI read of the user's personality across all chats. */
    public static function persona(): void
    {
        $user = Auth::require();
        Csrf::verify();
        session_write_close();
        try {
            $persona = Profile::analyzePersona($user['id'], $user['name'], new Client($user['llm_model'] ?: null));
        } catch (RuntimeException $e) {
            $msg = $e->getMessage() === 'not_enough_messages' ? t('profile.not_enough') : ReplyController::errorMessage($e->getMessage());
            Response::json(['ok' => false, 'error' => $msg], 422);
        }
        Response::json(['ok' => true, 'persona' => $persona]);
    }

    // ---- Bridge API -------------------------------------------------------------

    /** Which sessions should be running. Doubles as the bridge heartbeat. */
    public static function poll(array $p): void
    {
        Bridge::verify();
        $provider = self::provider($p);
        Bridge::heartbeat($provider);
        $stmt = Database::pdo()->prepare(
            'SELECT c.user_id, c.status, u.name FROM connections c JOIN users u ON u.id = c.user_id WHERE c.provider = ?'
        );
        $stmt->execute([$provider]);
        $sessions = [];
        $known = [];
        $connected = [];
        foreach ($stmt->fetchAll() as $row) {
            $known[(int) $row['user_id']] = true;
            if ($row['status'] === 'connected') {
                $connected[] = (int) $row['user_id'];
            }
            $action = in_array($row['status'], self::RUNNING, true) ? 'run' : ($row['status'] === 'logout' ? 'logout' : null);
            if ($action !== null) {
                $sessions[] = ['user_id' => (int) $row['user_id'], 'action' => $action, 'user_name' => $row['name']];
            }
        }
        // Session folders without a connection (e.g. the account was deleted while linked):
        // tell the bridge to log them out so the linked device disappears from the phone too.
        foreach (glob(CM_ROOT . '/storage/' . $provider . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $id = basename($dir);
            if (ctype_digit($id) && !isset($known[(int) $id])) {
                $sessions[] = ['user_id' => (int) $id, 'action' => 'logout', 'user_name' => null];
            }
        }
        // Messages the user confirmed in ChatMind, for sessions that are connected.
        $outbox = $provider === 'whatsapp' ? Outbox::claim($connected) : [];
        Response::json(['ok' => true, 'sessions' => $sessions, 'outbox' => $outbox]);
    }

    /** Bridge: outcome of an outbox send. */
    public static function sent(array $p): void
    {
        Bridge::verify();
        self::provider($p);
        $in = Bridge::input();
        Outbox::result((int) ($in['id'] ?? 0), !empty($in['ok']), isset($in['error']) ? (string) $in['error'] : null);
        Response::json(['ok' => true]);
    }

    public static function state(array $p): void
    {
        Bridge::verify();
        $provider = self::provider($p);
        $in = Bridge::input();
        $userId = (int) ($in['user_id'] ?? 0);
        $status = (string) ($in['status'] ?? '');
        if ($userId <= 0 || !in_array($status, ['qr', 'connecting', 'connected', 'disconnected', 'error'], true)) {
            Response::json(['ok' => false, 'error' => 'bad_state'], 422);
        }
        $current = self::row($userId, $provider);
        if ($current === null) {
            Response::json(['ok' => false, 'error' => 'no_connection'], 404);
        }
        // A user's "disconnect" wins over late reconnect events from the bridge.
        if (in_array($current['status'], ['logout', 'disconnected'], true) && $status !== 'disconnected') {
            Response::json(['ok' => true, 'ignored' => true]);
        }
        $fields = ['status' => $status, 'error' => isset($in['error']) ? mb_substr((string) $in['error'], 0, 255) : null];
        if ($status === 'qr') {
            $fields['qr'] = mb_substr((string) ($in['qr'] ?? ''), 0, 60000);
        } else {
            $fields['qr'] = null;
        }
        if (isset($in['account_name'])) {
            $fields['account_name'] = mb_substr((string) $in['account_name'], 0, 255);
        }
        if (isset($in['account_id'])) {
            $fields['account_id'] = mb_substr((string) $in['account_id'], 0, 191);
        }
        if (array_key_exists('progress', $in)) {
            $fields['progress'] = $in['progress'] === null ? null : max(0, min(100, (int) $in['progress']));
        }
        self::upsert($userId, $provider, $fields);
        Response::json(['ok' => true]);
    }

    public static function messages(array $p): void
    {
        Bridge::verify();
        $provider = self::provider($p);
        $in = Bridge::input();
        $userId = (int) ($in['user_id'] ?? 0);
        $user = $userId > 0 ? self::user($userId) : null;
        if ($user === null || self::row($userId, $provider) === null) {
            Response::json(['ok' => false, 'error' => 'no_connection'], 404);
        }
        $result = Sync::ingest($userId, $user['name'], $provider, (array) ($in['chats'] ?? []));
        self::upsert($userId, $provider, ['last_sync_at' => Database::now()]);
        Response::json(['ok' => true, 'conversations' => $result['conversations'], 'messages' => $result['messages']]);
    }

    /** The bridge downloaded a message's attachment into storage/media/<user>/… */
    public static function media(array $p): void
    {
        Bridge::verify();
        $provider = self::provider($p);
        $in = Bridge::input();
        $userId = (int) ($in['user_id'] ?? 0);
        $rel = (string) ($in['file'] ?? '');
        if ($userId <= 0 || !Media::valid($userId, $rel, 'media')) {
            Response::json(['ok' => false, 'error' => 'bad_file'], 422);
        }
        $ok = Media::attach($userId, $provider, (string) ($in['chat'] ?? ''), (string) ($in['message'] ?? ''), $rel,
            (string) ($in['mime'] ?? 'application/octet-stream'), (int) ($in['size'] ?? 0), isset($in['name']) ? (string) $in['name'] : null);
        // 404 = message not imported yet; the bridge retries shortly.
        Response::json(['ok' => $ok], $ok ? 200 : 404);
    }

    /** The bridge saved a chat's profile picture into storage/avatars/<user>/… */
    public static function avatar(array $p): void
    {
        Bridge::verify();
        $provider = self::provider($p);
        $in = Bridge::input();
        $userId = (int) ($in['user_id'] ?? 0);
        $rel = (string) ($in['file'] ?? '');
        if ($userId <= 0 || !Media::valid($userId, $rel, 'avatars')) {
            Response::json(['ok' => false, 'error' => 'bad_file'], 422);
        }
        $ok = Media::setAvatar($userId, $provider, (string) ($in['chat'] ?? ''), $rel);
        Response::json(['ok' => $ok], $ok ? 200 : 404);
    }

    // ---- Helpers ----------------------------------------------------------------

    private static function forUser(int $userId): array
    {
        $out = [];
        foreach (self::PROVIDERS as $provider) {
            $row = self::row($userId, $provider);
            $counts = Database::pdo()->prepare('SELECT COUNT(*) AS c, COALESCE(SUM(message_count), 0) AS m FROM conversations WHERE user_id = ? AND source = ? AND external_id IS NOT NULL');
            $counts->execute([$userId, $provider]);
            $n = $counts->fetch();
            $out[] = [
                'provider' => $provider,
                'status' => $row['status'] ?? 'none',
                'qr' => $row['qr'] ?? null,
                'account_name' => $row['account_name'] ?? null,
                'progress' => isset($row['progress']) ? (int) $row['progress'] : null,
                'error' => $row['error'] ?? null,
                'last_sync_at' => $row['last_sync_at'] ?? null,
                'bridge_online' => Bridge::online($provider),
                'conversations' => (int) $n['c'],
                'messages' => (int) $n['m'],
            ];
        }
        return $out;
    }

    private static function provider(array $p): string
    {
        $provider = (string) ($p['provider'] ?? '');
        if (!in_array($provider, self::PROVIDERS, true)) {
            Response::error(404);
        }
        return $provider;
    }

    private static function row(int $userId, string $provider): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM connections WHERE user_id = ? AND provider = ?');
        $stmt->execute([$userId, $provider]);
        return $stmt->fetch() ?: null;
    }

    private static function user(int $userId): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT id, name FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        return $stmt->fetch() ?: null;
    }

    private static function upsert(int $userId, string $provider, array $fields): void
    {
        $allowed = array_intersect_key($fields, array_flip(['status', 'qr', 'account_name', 'account_id', 'progress', 'error', 'last_sync_at']));
        $pdo = Database::pdo();
        if (self::row($userId, $provider) === null) {
            $pdo->prepare('INSERT INTO connections (user_id, provider, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$userId, $provider, $allowed['status'] ?? 'pending', Database::now(), Database::now()]);
        }
        if (!$allowed) {
            return;
        }
        $sets = implode(', ', array_map(static fn ($k) => "{$k} = ?", array_keys($allowed)));
        $pdo->prepare("UPDATE connections SET {$sets}, updated_at = ? WHERE user_id = ? AND provider = ?")
            ->execute([...array_values($allowed), Database::now(), $userId, $provider]);
    }
}
