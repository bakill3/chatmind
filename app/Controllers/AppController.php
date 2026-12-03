<?php
declare(strict_types=1);

namespace ChatMind\Controllers;

use ChatMind\Chat\Conversations;
use ChatMind\Chat\Parser;
use ChatMind\Config;
use ChatMind\Database;
use ChatMind\Http\Auth;
use ChatMind\Http\Csrf;
use ChatMind\Http\Response;
use ChatMind\I18n;
use ChatMind\Llm\Client;
use ChatMind\View;
use RuntimeException;

final class AppController
{
    public static function dashboard(): void
    {
        $user = Auth::require();
        $conversations = Conversations::forUser($user['id']);
        Response::html(View::render('app/dashboard', [
            'user' => $user,
            'conversations' => $conversations,
            'totals' => Conversations::totals($user['id']),
            'waiting' => \ChatMind\Chat\Copilot::waiting($user['id']),
            'promises' => \ChatMind\Chat\Copilot::promises($user['id']),
            'flash' => self::pullFlash(),
            'active' => null,
        ]));
    }

    /**
     * Live feed for the sidebar and dashboard. The signature changes whenever a
     * conversation is added, grows, is renamed or gets a profile picture; the
     * client swaps in the server-rendered HTML only then.
     */
    public static function conversationsFeed(): void
    {
        $user = Auth::require();
        session_write_close();
        $conversations = Conversations::forUser($user['id']);
        $signature = md5(json_encode(array_map(
            static fn ($c) => [$c['id'], $c['title'], $c['folder'], $c['message_count'], $c['last_at'], $c['avatar_path']],
            $conversations
        )));
        if (($_GET['sig'] ?? '') === $signature) {
            Response::json(['ok' => true, 'changed' => false, 'signature' => $signature]);
        }
        $active = (int) ($_GET['active'] ?? 0) ?: null;
        Response::json([
            'ok' => true,
            'changed' => true,
            'signature' => $signature,
            'totals' => Conversations::totals($user['id']),
            'sidebar' => View::partial('conv-items', ['conversations' => $conversations, 'active' => $active]),
            'grid' => View::partial('conv-grid', ['conversations' => $conversations]),
            'palette' => array_map(static fn ($c) => ['id' => $c['id'], 'title' => $c['title'], 'count' => $c['message_count']], $conversations),
        ]);
    }

    public static function import(): void
    {
        $user = Auth::require();
        // Bodies over post_max_size arrive with $_POST and $_FILES emptied (CSRF token included).
        if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            self::fail('import.too_big');
        }
        Csrf::verify();
        $file = $_FILES['chat'] ?? null;
        $maxBytes = Config::int('UPLOAD_MAX_MB', 30) * 1024 * 1024;

        $error = match (true) {
            !is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE => 'import.no_file',
            in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $file['size'] > $maxBytes => 'import.too_big',
            $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) => 'import.failed',
            !in_array(strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)), ['txt', 'zip', 'json'], true) => 'import.bad_type',
            default => null,
        };
        if ($error !== null) {
            self::fail($error);
        }

        try {
            // Parsed straight from PHP's temp file. The raw export is never stored:
            // only the parsed messages live in the database, which you can delete anytime.
            $account = Parser::telegramAccount($file['tmp_name'], (string) $file['name']);
            if ($account !== null) {
                // Full Telegram export: every chat, through the sync path (re-importing adds only new messages).
                $touched = \ChatMind\Chat\Sync::ingest($user['id'], $user['name'], 'telegram', $account)['touched'];
                $id = $touched ? (int) max($touched) : 0;
                if ($id === 0) {
                    throw new RuntimeException('parse_failed');
                }
            } else {
                $parsed = Parser::parseFile($file['tmp_name'], (string) $file['name']);
                $id = Conversations::import($user['id'], $user['name'], $parsed);
            }
        } catch (RuntimeException $e) {
            self::fail($e->getMessage() === 'zip_unsupported' ? 'import.zip_unsupported' : 'import.parse_failed');
        } finally {
            if (is_array($file) && is_file($file['tmp_name'] ?? '')) {
                @unlink($file['tmp_name']);
            }
        }

        if (self::wantsJson()) {
            Response::json(['ok' => true, 'id' => $id, 'url' => '/app/c/' . $id]);
        }
        Response::redirect('/app/c/' . $id);
    }

    public static function demo(): void
    {
        $user = Auth::require();
        Csrf::verify();
        $parsed = Parser::parseFile(CM_ROOT . '/samples/WhatsApp Chat with Sam Rivera.txt', 'WhatsApp Chat with Sam Rivera.txt');
        $id = Conversations::import($user['id'], $user['name'], $parsed, 'Alex Morgan');
        Conversations::update($user['id'], $id, ['folder' => 'friends']);
        Response::redirect('/app/c/' . $id);
    }

    public static function settings(): void
    {
        $user = Auth::require();
        Response::html(View::render('app/settings', [
            'user' => $user,
            'conversations' => Conversations::forUser($user['id']),
            'active' => null,
            'flash' => self::pullFlash(),
            'profile' => \ChatMind\Chat\Profile::summary($user['id']),
            'shadow' => \ChatMind\Chat\Shadow::stats($user['id']),
            'llm' => [
                'base_url' => (string) Config::get('LLM_BASE_URL'),
                'default_model' => (string) Config::get('LLM_MODEL'),
            ],
        ]));
    }

    public static function saveSettings(): void
    {
        $user = Auth::require();
        Csrf::verify();
        $locale = (string) ($_POST['locale'] ?? $user['locale']);
        $model = trim((string) ($_POST['llm_model'] ?? ''));
        $name = trim((string) ($_POST['name'] ?? $user['name']));
        if (!isset(I18n::LOCALES[$locale])) {
            $locale = 'en';
        }
        Database::pdo()->prepare('UPDATE users SET locale = ?, llm_model = ?, name = ?, shadow_mode = ? WHERE id = ?')
            ->execute([$locale, $model !== '' ? mb_substr($model, 0, 120) : null, $name !== '' ? mb_substr($name, 0, 120) : $user['name'], isset($_POST['shadow_mode']) ? 1 : 0, $user['id']]);
        setcookie('cm_locale', $locale, ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax', 'httponly' => true]);
        I18n::setLocale($locale);
        $_SESSION['flash'] = ['type' => 'success', 'message' => t('settings.saved')];
        Response::redirect('/app/settings');
    }

    /** GDPR-style export of everything we hold about the user. */
    public static function export(): void
    {
        $user = Auth::require();
        $out = ['exported_at' => gmdate('c'), 'app' => 'ChatMind ' . CM_VERSION, 'user' => $user, 'conversations' => []];
        foreach (Conversations::forUser($user['id']) as $c) {
            $full = Conversations::find($user['id'], $c['id']);
            $out['conversations'][] = [
                'title' => $full['title'],
                'source' => $full['source'],
                'folder' => $full['folder'],
                'me' => $full['me'],
                'participants' => $full['participants'],
                'profile' => $full['profile'],
                'messages' => Conversations::allMessages($c['id']),
                'replies' => Conversations::replies($c['id'], null, 500),
            ];
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="chatmind-export-' . date('Y-m-d') . '.json"');
        echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public static function deleteAccount(): void
    {
        $user = Auth::require();
        Csrf::verify();
        if (!password_verify((string) ($_POST['password'] ?? ''), self::passwordHash($user['id']))) {
            \ChatMind\Support\Audit::log('delete_refused', $user['id'], ['why' => 'password']);
            $_SESSION['flash'] = ['type' => 'error', 'message' => t('settings.delete_wrong_password')];
            Response::redirect('/app/settings');
        }
        // Typing the account email is a second, deliberate step: no autofill or misclick can do it.
        if (mb_strtolower(trim((string) ($_POST['confirm_email'] ?? ''))) !== mb_strtolower((string) $user['email'])) {
            \ChatMind\Support\Audit::log('delete_refused', $user['id'], ['why' => 'email']);
            $_SESSION['flash'] = ['type' => 'error', 'message' => t('settings.delete_wrong_email')];
            Response::redirect('/app/settings');
        }
        // Always recoverable: a full snapshot first. If it fails, nothing is deleted.
        try {
            $backup = \ChatMind\Support\Backup::snapshot('before-delete-user' . $user['id']);
        } catch (\Throwable $e) {
            error_log('pre-delete backup failed: ' . $e->getMessage());
            $_SESSION['flash'] = ['type' => 'error', 'message' => t('settings.delete_backup_failed')];
            Response::redirect('/app/settings');
        }
        \ChatMind\Support\Audit::log('account_deleted', $user['id'], [
            'email' => $user['email'], 'backup' => $backup ? basename($backup) : null,
            'conversations' => count(Conversations::forUser($user['id'])),
        ]);
        foreach (Conversations::forUser($user['id']) as $c) {
            Conversations::delete($user['id'], $c['id']);
        }
        Database::pdo()->prepare('DELETE FROM jobs WHERE user_id = ?')->execute([$user['id']]);
        Database::pdo()->prepare('DELETE FROM users WHERE id = ?')->execute([$user['id']]);
        // Derived files on disk: voice model, example pool, frozen eval datasets.
        \ChatMind\Chat\Voice::forget($user['id']);
        \ChatMind\Chat\Examples::forget($user['id']);
        \ChatMind\Lab\Dataset::forget($user['id']);
        \ChatMind\Chat\Memory::rebuild();
        Auth::logout();
        Response::redirect('/');
    }

    public static function llmStatus(): void
    {
        $user = Auth::require();
        session_write_close();
        $client = new Client($user['llm_model'] ?: null);
        try {
            $models = $client->models();
            $available = !$models || in_array($client->model(), $models, true)
                || in_array($client->model() . ':latest', $models, true);
            Response::json(['ok' => true, 'model' => $client->model(), 'model_available' => $available, 'models' => $models]);
        } catch (RuntimeException $e) {
            Response::json(['ok' => false, 'model' => $client->model(), 'error' => $e->getMessage()]);
        }
    }

    public static function search(): void
    {
        $user = Auth::require();
        $q = trim((string) ($_GET['q'] ?? ''));
        if (mb_strlen($q) < 2) {
            Response::json(['ok' => true, 'results' => []]);
        }
        $results = array_map(static function ($r) use ($q) {
            return [
                'conversation_id' => (int) $r['conversation_id'],
                'message_id' => (int) $r['id'],
                'title' => $r['title'],
                'sender' => $r['sender'],
                'sent_at' => $r['sent_at'],
                'snippet' => self::snippet($r['body'], $q),
            ];
        // Ranked full-text first (any word, accents ignored); substring scan for fragments like numbers.
        }, \ChatMind\Chat\Memory::search($user['id'], $q, 30) ?: Conversations::search($user['id'], $q));
        Response::json(['ok' => true, 'results' => $results]);
    }

    private static function snippet(string $body, string $q): string
    {
        $pos = mb_stripos($body, $q);
        if ($pos === false || mb_strlen($body) <= 140) {
            return mb_substr($body, 0, 140);
        }
        $start = max(0, $pos - 50);
        return ($start > 0 ? '…' : '') . mb_substr($body, $start, 140) . '…';
    }

    private static function passwordHash(int $userId): string
    {
        $stmt = Database::pdo()->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        return (string) $stmt->fetchColumn();
    }

    private static function fail(string $key): never
    {
        if (self::wantsJson()) {
            Response::json(['ok' => false, 'error' => t($key)], 422);
        }
        $_SESSION['flash'] = ['type' => 'error', 'message' => t($key)];
        Response::redirect('/app');
    }

    private static function wantsJson(): bool
    {
        return str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
    }

    private static function pullFlash(): ?array
    {
        $f = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        return $f;
    }
}
