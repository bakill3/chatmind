<?php
declare(strict_types=1);

namespace ChatMind;

final class I18n
{
    public const LOCALES = ['en' => 'English', 'pt' => 'Português'];

    private static string $locale = 'en';
    /** @var array<string,array<string,string>> */
    private static array $cache = [];

    public static function setLocale(string $locale): void
    {
        self::$locale = isset(self::LOCALES[$locale]) ? $locale : 'en';
    }

    public static function locale(): string
    {
        return self::$locale;
    }

    /** Pick the locale from: user preference > cookie > browser > config. */
    public static function detect(?array $user): string
    {
        $candidates = [
            $user['locale'] ?? null,
            $_COOKIE['cm_locale'] ?? null,
            substr((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''), 0, 2),
            (string) Config::get('APP_LOCALE', 'en'),
        ];
        foreach ($candidates as $c) {
            if (is_string($c) && isset(self::LOCALES[$c])) {
                return $c;
            }
        }
        return 'en';
    }

    public static function get(string $key, array $replace = []): string
    {
        $text = self::table(self::$locale)[$key] ?? self::table('en')[$key] ?? $key;
        foreach ($replace as $k => $v) {
            $text = str_replace(':' . $k, (string) $v, $text);
        }
        return $text;
    }

    /** Keys with a given prefix, for shipping strings to the browser. */
    public static function group(string $prefix): array
    {
        $out = [];
        foreach (self::table('en') as $k => $_) {
            if (str_starts_with($k, $prefix)) {
                $out[substr($k, strlen($prefix))] = self::get($k);
            }
        }
        return $out;
    }

    private static function table(string $locale): array
    {
        if (!isset(self::$cache[$locale])) {
            $file = CM_ROOT . '/lang/' . $locale . '.php';
            self::$cache[$locale] = is_file($file) ? (array) require $file : [];
        }
        return self::$cache[$locale];
    }
}
