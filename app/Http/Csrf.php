<?php
declare(strict_types=1);

namespace ChatMind\Http;

final class Csrf
{
    public static function token(): string
    {
        if (empty($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf'];
    }

    public static function valid(): bool
    {
        $sent = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        return is_string($sent) && $sent !== '' && hash_equals(self::token(), $sent);
    }

    /** Abort with 419 unless the request carries a valid token. */
    public static function verify(): void
    {
        if (!self::valid()) {
            Response::error(419, t('error.419'));
        }
    }
}
