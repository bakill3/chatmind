<?php
declare(strict_types=1);

use ChatMind\I18n;

/** HTML-escape for templates. */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Translate a key with optional :placeholder replacements. */
function t(string $key, array $replace = []): string
{
    return I18n::get($key, $replace);
}

/** Inline SVG icon from the built-in icon set. */
function icon(string $name, string $class = ''): string
{
    return ChatMind\Support\Icons::svg($name, $class);
}

/** Versioned asset URL so browsers pick up changes after upgrades. */
function asset(string $path): string
{
    $file = CM_ROOT . '/public/assets/' . ltrim($path, '/');
    $v = is_file($file) ? substr(md5((string) filemtime($file)), 0, 8) : CM_VERSION;
    return '/assets/' . ltrim($path, '/') . '?v=' . $v;
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(ChatMind\Http\Csrf::token()) . '">';
}

/** Human-friendly relative date for lists ("2 days ago"). */
function human_date(?string $datetime, bool $utc = false): string
{
    if (!$datetime) {
        return '';
    }
    // App timestamps (created_at) are stored in UTC; chat timestamps are local wall time.
    $ts = strtotime($datetime . ($utc ? ' UTC' : ''));
    if ($ts === false) {
        return '';
    }
    $diff = time() - $ts;
    if ($diff < 60) {
        return t('time.just_now');
    }
    $units = [
        ['year', 31536000], ['month', 2592000], ['week', 604800],
        ['day', 86400], ['hour', 3600], ['minute', 60],
    ];
    foreach ($units as [$unit, $secs]) {
        if ($diff >= $secs) {
            $n = intdiv($diff, $secs);
            return t('time.ago', ['n' => $n, 'unit' => t('time.' . $unit . ($n === 1 ? '' : 's'))]);
        }
    }
    return '';
}

/**
 * Locale-aware date. Styles: day ("Mon, 3 Feb 2025"), month ("Feb 2025"), short ("3 Feb 2025").
 * Uses ext-intl when available, otherwise falls back to English formats.
 */
function local_date(?string $datetime, string $style = 'short'): string
{
    $ts = $datetime ? strtotime($datetime) : false;
    if ($ts === false) {
        return '';
    }
    $patterns = ['day' => ['EEE, d MMM y', 'D, j M Y'], 'month' => ['MMM y', 'M Y'], 'short' => ['d MMM y', 'j M Y']];
    [$icu, $php] = $patterns[$style] ?? $patterns['short'];
    if (class_exists(IntlDateFormatter::class)) {
        $fmt = new IntlDateFormatter(I18n::locale(), IntlDateFormatter::NONE, IntlDateFormatter::NONE, date_default_timezone_get(), null, $icu);
        $out = $fmt->format($ts);
        if (is_string($out)) {
            return $out;
        }
    }
    return date($php, $ts);
}

/** Compact number formatting: 1234 -> 1.2k */
function compact_number(int|float $n): string
{
    if ($n >= 1_000_000) {
        return rtrim(rtrim(number_format($n / 1_000_000, 1), '0'), '.') . 'M';
    }
    if ($n >= 10_000) {
        return rtrim(rtrim(number_format($n / 1000, 1), '0'), '.') . 'k';
    }
    return number_format($n);
}

/** 1536 -> "1.5 KB" */
function human_bytes(int $bytes): string
{
    if ($bytes <= 0) {
        return '';
    }
    $units = ['B', 'KB', 'MB', 'GB'];
    $i = min(3, (int) floor(log($bytes, 1024)));
    return round($bytes / (1024 ** $i), $i ? 1 : 0) . ' ' . $units[$i];
}

/** Format seconds as "3m", "1h 20m", "2d". */
function human_duration(?float $seconds): string
{
    if ($seconds === null) {
        return '—';
    }
    $s = (int) round($seconds);
    if ($s < 60) {
        return $s . 's';
    }
    if ($s < 3600) {
        return intdiv($s, 60) . 'm';
    }
    if ($s < 86400) {
        $h = intdiv($s, 3600);
        $m = intdiv($s % 3600, 60);
        return $h . 'h' . ($m ? ' ' . $m . 'm' : '');
    }
    return round($s / 86400, 1) . 'd';
}

/** Two-letter initials for avatars. */
function initials(string $name): string
{
    $parts = preg_split('/\s+/u', trim($name)) ?: [];
    $parts = array_values(array_filter($parts, static fn ($p) => $p !== ''));
    if (!$parts) {
        return '?';
    }
    $first = mb_substr($parts[0], 0, 1);
    $last = count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '';
    return mb_strtoupper($first . $last);
}

/** Deterministic hue (0-359) from a string, for avatar colors. */
function name_hue(string $name): int
{
    return (int) (hexdec(substr(md5($name), 0, 6)) % 360);
}
