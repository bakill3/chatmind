<?php
declare(strict_types=1);

namespace ChatMind\Support;

use ChatMind\Chat\Media;
use ChatMind\Config;
use ChatMind\Database;

/**
 * Consistent snapshots of the SQLite database in storage/backups/ (git-ignored).
 * Taken daily when the server starts, and always before anything destructive
 * (deleting an account, restoring). VACUUM INTO is safe while the app is running.
 */
final class Backup
{
    private const KEEP_DAILY = 7;
    private const KEEP_SAFETY_DAYS = 30;

    public static function dir(): string
    {
        return Media::root() . '/backups';
    }

    /** Snapshot now. Returns the file, or null when not possible (MySQL, in-memory). */
    public static function snapshot(string $reason): ?string
    {
        if (Database::driver() !== 'sqlite' || (string) Config::get('DB_PATH') === ':memory:') {
            return null;
        }
        $reason = preg_replace('/[^a-z0-9-]/', '', strtolower($reason)) ?: 'manual';
        @mkdir(self::dir(), 0700, true);
        $file = self::dir() . '/chatmind-' . gmdate('Ymd-His') . "-{$reason}.sqlite";
        Database::pdo()->prepare('VACUUM INTO ?')->execute([$file]);
        @chmod($file, 0600);
        Audit::log('backup', null, ['file' => basename($file), 'reason' => $reason]);
        self::rotate();
        return $file;
    }

    /** Daily snapshot, if the newest one is older than a day. */
    public static function daily(): ?string
    {
        $daily = glob(self::dir() . '/chatmind-*-daily.sqlite') ?: [];
        $newest = $daily ? max(array_map('filemtime', $daily)) : 0;
        return time() - $newest > 86400 ? self::snapshot('daily') : null;
    }

    /** @return list<array{file:string,size:int,time:int}> newest first */
    public static function all(): array
    {
        $out = [];
        foreach (glob(self::dir() . '/chatmind-*.sqlite') ?: [] as $f) {
            $out[] = ['file' => $f, 'size' => (int) filesize($f), 'time' => (int) filemtime($f)];
        }
        usort($out, static fn ($a, $b) => $b['time'] <=> $a['time']);
        return $out;
    }

    /** Keep the last 7 daily snapshots; keep safety snapshots (pre-delete, pre-restore) 30 days. */
    private static function rotate(): void
    {
        $daily = array_values(array_filter(self::all(), static fn ($b) => str_ends_with($b['file'], '-daily.sqlite')));
        foreach (array_slice($daily, self::KEEP_DAILY) as $b) {
            @unlink($b['file']);
        }
        foreach (self::all() as $b) {
            if (!str_ends_with($b['file'], '-daily.sqlite') && time() - $b['time'] > self::KEEP_SAFETY_DAYS * 86400) {
                @unlink($b['file']);
            }
        }
    }
}
