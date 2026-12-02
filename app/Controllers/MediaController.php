<?php
declare(strict_types=1);

namespace ChatMind\Controllers;

use ChatMind\Chat\Conversations;
use ChatMind\Chat\Media;
use ChatMind\Http\Auth;
use ChatMind\Http\Response;

/** Serves synced attachments and profile pictures to their owner only. */
final class MediaController
{
    private const INLINE = ['image/', 'video/', 'audio/'];

    public static function media(array $p): void
    {
        $user = Auth::require();
        $file = Conversations::mediaFile($user['id'], (int) $p['id']);
        if (!$file) {
            Response::error(404);
        }
        session_write_close();
        $mime = (string) ($file['media_mime'] ?: 'application/octet-stream');
        $inline = !isset($_GET['download']) && self::isInline($mime);
        self::send(Media::abs($file['media_path']), $mime, $file['media_name'] ?: basename($file['media_path']), $inline);
    }

    public static function avatar(array $p): void
    {
        $user = Auth::require();
        $c = Conversations::find($user['id'], (int) $p['id']);
        if (!$c || empty($c['avatar_path'])) {
            Response::error(404);
        }
        session_write_close();
        $ext = strtolower(pathinfo($c['avatar_path'], PATHINFO_EXTENSION));
        $mime = ['png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'image/jpeg';
        self::send(Media::abs($c['avatar_path']), $mime, 'avatar.' . $ext, true);
    }

    private static function isInline(string $mime): bool
    {
        foreach (self::INLINE as $prefix) {
            if (str_starts_with($mime, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /** Stream a file with single-range support so video and audio can seek. */
    private static function send(string $path, string $mime, string $name, bool $inline): never
    {
        if (!is_file($path)) {
            Response::error(404);
        }
        $size = (int) filesize($path);
        $start = 0;
        $end = $size - 1;
        $status = 200;
        if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', (string) $_SERVER['HTTP_RANGE'], $m)) {
            if ($m[1] === '' && $m[2] !== '') {
                $start = max(0, $size - (int) $m[2]);
            } else {
                $start = (int) $m[1];
                $end = $m[2] !== '' ? min((int) $m[2], $size - 1) : $end;
            }
            if ($start > $end || $start >= $size) {
                header('Content-Range: bytes */' . $size);
                http_response_code(416);
                exit;
            }
            $status = 206;
            header("Content-Range: bytes {$start}-{$end}/{$size}");
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code($status);
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . ($end - $start + 1));
        header('Accept-Ranges: bytes');
        header('Cache-Control: private, max-age=86400');
        $safe = preg_replace('/[^\w.\- ]+/u', '_', $name) ?: 'file';
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $safe . '"');
        $fh = fopen($path, 'rb');
        fseek($fh, $start);
        $left = $end - $start + 1;
        while ($left > 0 && !feof($fh)) {
            $chunk = fread($fh, (int) min(65536, $left));
            if ($chunk === false) {
                break;
            }
            echo $chunk;
            $left -= strlen($chunk);
            flush();
        }
        fclose($fh);
        exit;
    }
}
