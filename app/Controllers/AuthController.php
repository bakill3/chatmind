<?php
declare(strict_types=1);

namespace ChatMind\Controllers;

use ChatMind\Config;
use ChatMind\Database;
use ChatMind\Http\Auth;
use ChatMind\Http\Csrf;
use ChatMind\Http\Response;
use ChatMind\I18n;
use ChatMind\View;

final class AuthController
{
    public static function landing(): void
    {
        Response::html(View::render('landing', ['user' => Auth::user()], 'layouts/landing'));
    }

    public static function showLogin(): void
    {
        if (Auth::user()) {
            Response::redirect('/app');
        }
        Response::html(View::render('auth/login', ['error' => null, 'email' => ''], 'layouts/auth'));
    }

    public static function login(): void
    {
        Csrf::verify();
        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        if (Auth::tooManyAttempts()) {
            Response::html(View::render('auth/login', ['error' => t('auth.too_many'), 'email' => $email], 'layouts/auth'), 429);
        }
        $id = Auth::attempt($email, $password);
        if ($id === null) {
            Auth::recordFailure();
            Response::html(View::render('auth/login', ['error' => t('auth.invalid'), 'email' => $email], 'layouts/auth'), 422);
        }
        Auth::clearFailures();
        Auth::login($id);
        \ChatMind\Support\Audit::log('login', $id);
        Response::redirect('/app');
    }

    public static function showRegister(): void
    {
        if (Auth::user()) {
            Response::redirect('/app');
        }
        if (!Config::bool('ALLOW_REGISTRATION', true) && self::hasUsers()) {
            Response::error(403, t('auth.registration_closed'));
        }
        Response::html(View::render('auth/register', ['error' => null, 'old' => []], 'layouts/auth'));
    }

    public static function register(): void
    {
        Csrf::verify();
        if (!Config::bool('ALLOW_REGISTRATION', true) && self::hasUsers()) {
            Response::error(403, t('auth.registration_closed'));
        }
        $name = trim((string) ($_POST['name'] ?? ''));
        $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $old = ['name' => $name, 'email' => $email];

        $error = match (true) {
            $name === '' || mb_strlen($name) > 120 => t('auth.name_required'),
            !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190 => t('auth.email_invalid'),
            mb_strlen($password) < 8 => t('auth.password_short'),
            default => null,
        };
        if ($error === null) {
            $stmt = Database::pdo()->prepare('SELECT 1 FROM users WHERE email = ?');
            $stmt->execute([$email]);
            if ($stmt->fetchColumn()) {
                $error = t('auth.email_taken');
            }
        }
        if ($error !== null) {
            Response::html(View::render('auth/register', ['error' => $error, 'old' => $old], 'layouts/auth'), 422);
        }

        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO users (name, email, password_hash, locale, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), I18n::locale(), Database::now()]);
        $newId = (int) $pdo->lastInsertId();
        \ChatMind\Support\Audit::log('account_created', $newId, ['email' => $email]);
        Auth::login($newId);
        Response::redirect('/app');
    }

    public static function logout(): void
    {
        Csrf::verify();
        Auth::logout();
        Response::redirect('/');
    }

    public static function setLocale(array $p): void
    {
        $code = $p['code'] ?? 'en';
        if (isset(I18n::LOCALES[$code])) {
            setcookie('cm_locale', $code, ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax', 'httponly' => true]);
            if ($user = Auth::user()) {
                Database::pdo()->prepare('UPDATE users SET locale = ? WHERE id = ?')->execute([$code, $user['id']]);
            }
        }
        $back = $_SERVER['HTTP_REFERER'] ?? '/';
        $path = parse_url($back, PHP_URL_PATH) ?: '/';
        Response::redirect(str_starts_with($path, '/') && !str_starts_with($path, '//') ? $path : '/');
    }

    private static function hasUsers(): bool
    {
        return (bool) Database::pdo()->query('SELECT 1 FROM users LIMIT 1')->fetchColumn();
    }
}
