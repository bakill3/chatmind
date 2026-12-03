<?php
declare(strict_types=1);

namespace ChatMind\Chat;

use ChatMind\Database;

/**
 * Synced media files and profile pictures. The bridge writes files straight into
 * storage/ (shared folder or Docker volume) and reports their relative paths.
 * Paths are only accepted when they match the expected layout for that user:
 *   media/<user id>/<yyyy-mm>/<hex>.<ext>     message attachments
 *   avatars/<user id>/<hex>.<ext>             profile pictures
 */
final class Media
{
    public static function root(): string
    {
        // CM_STORAGE_DIR lets the test suite use a throwaway folder.
        $dir = getenv('CM_STORAGE_DIR');
        return is_string($dir) && $dir !== '' ? rtrim($dir, '/\\') : CM_ROOT . '/storage';
    }

    public static function abs(string $rel): string
    {
        return self::root() . '/' . $rel;
    }

    /** Validate a bridge-reported path: right shape, right user, existing file inside storage/. */
    public static function valid(int $userId, string $rel, string $kind): bool
    {
        $pattern = $kind === 'avatars'
            ? '#^avatars/' . $userId . '/[a-f0-9]{16,64}\.(?:jpe?g|png|webp)$#'
            : '#^media/' . $userId . '/\d{4}-\d{2}/[a-f0-9]{16,64}\.[a-z0-9]{1,5}$#';
        if (!preg_match($pattern, $rel)) {
            return false;
        }
        $real = realpath(self::abs($rel));
        $root = realpath(self::root());
        return $real !== false && $root !== false && str_starts_with($real, $root . DIRECTORY_SEPARATOR) && is_file($real);
    }

    /** Attach a downloaded file to a synced message. Returns false if the message isn't stored yet. */
    public static function attach(int $userId, string $source, string $chatExt, string $msgExt, string $rel, string $mime, int $size, ?string $name): bool
    {
        $stmt = Database::pdo()->prepare(
            'UPDATE messages SET media_path = ?, media_mime = ?, media_size = ?, media_name = ?
             WHERE external_id = ? AND conversation_id = (SELECT id FROM conversations WHERE user_id = ? AND source = ? AND external_id = ?)'
        );
        $stmt->execute([$rel, mb_substr($mime, 0, 100), $size, $name !== null ? mb_substr($name, 0, 255) : null, $msgExt, $userId, $source, $chatExt]);
        $ok = $stmt->rowCount() > 0;
        if ($ok && str_starts_with($mime, 'audio/')) {
            Transcriber::schedule($userId);
        } elseif ($ok && in_array($mime, Describer::MIMES, true)) {
            Describer::schedule($userId);
        }
        return $ok;
    }

    public static function setAvatar(int $userId, string $source, string $chatExt, string $rel): bool
    {
        $pdo = Database::pdo();
        $find = $pdo->prepare('SELECT id, avatar_path FROM conversations WHERE user_id = ? AND source = ? AND external_id = ?');
        $find->execute([$userId, $source, $chatExt]);
        $row = $find->fetch();
        if (!$row) {
            return false;
        }
        if ($row['avatar_path'] && $row['avatar_path'] !== $rel) {
            self::delete([$row['avatar_path']]);
        }
        $pdo->prepare('UPDATE conversations SET avatar_path = ? WHERE id = ?')->execute([$rel, $row['id']]);
        return true;
    }

    /** @param list<?string> $paths relative paths */
    public static function delete(array $paths): void
    {
        foreach ($paths as $rel) {
            if (is_string($rel) && $rel !== '' && preg_match('#^(?:media|avatars)/\d+/#', $rel) && !str_contains($rel, '..')) {
                @unlink(self::abs($rel));
            }
        }
    }

    /** Public URL for an avatar, cache-busted by path. */
    public static function avatarUrl(int $conversationId, ?string $rel): ?string
    {
        return $rel ? '/avatar/' . $conversationId . '?v=' . substr(md5($rel), 0, 8) : null;
    }
}
