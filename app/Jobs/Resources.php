<?php
declare(strict_types=1);

namespace ChatMind\Jobs;

use ChatMind\Chat\Media;
use ChatMind\Config;

/**
 * Resource-aware scheduling for background jobs. Interactive work (Reply Studio, Ask
 * your chats) is never throttled and never uses a smaller model: only the background
 * queue waits, so the chat model keeps the GPU and the machine keeps its memory.
 *
 * Why: Ollama died twice with "VirtualAlloc failed, errno=1455" (Windows commit limit
 * reached). The page file lives on a nearly full C: and cannot grow, and llama-server
 * also keeps a host-RAM prompt cache (up to 8 GB). Background jobs that load a second
 * model (vision, embeddings) or run Whisper on top of that tipped it over.
 *
 * Rules, checked before each job is claimed:
 *  - free commit memory (RAM + page file) below BG_MIN_MEMORY_MB, or free disk on the
 *    storage drive below 2 GB: every model-using background job waits;
 *  - someone used Reply Studio or Ask your chats in the last 2 minutes: jobs that load
 *    another model or hog the CPU wait, so the user's model is not evicted mid-session.
 * Jobs that wait stay queued and run once the condition clears; nothing is dropped.
 */
final class Resources
{
    /** Load a model other than the chat model, or hog the CPU (Whisper). */
    public const SWAPPING = ['media.describe', 'memory.embed', 'media.transcribe'];
    /** Every background job that runs a model. */
    public const MODEL_JOBS = ['media.describe', 'memory.embed', 'media.transcribe', 'shadow.draft'];
    public const QUIET_SECONDS = 120;
    private const MIN_DISK_MB = 2048;
    private const CACHE_SECONDS = 30;

    private static ?array $cache = null;

    /** Mark interactive use (a reply being drafted, a question asked). */
    public static function touch(): void
    {
        @touch(self::marker());
    }

    /**
     * Job kinds to hold back right now, with the reason (for the worker log).
     *
     * @param array{commit_mb:?int,disk_mb:?int,idle_s:int}|null $state for tests; measured when null
     * @return array{kinds:list<string>,reason:?string}
     */
    public static function held(?array $state = null): array
    {
        $s = $state ?? self::measure();
        $min = (int) (Config::get('BG_MIN_MEMORY_MB') ?: 3072);
        if ($s['commit_mb'] !== null && $s['commit_mb'] < $min) {
            return ['kinds' => self::MODEL_JOBS, 'reason' => "low memory ({$s['commit_mb']} MB free, need {$min})"];
        }
        if ($s['disk_mb'] !== null && $s['disk_mb'] < self::MIN_DISK_MB) {
            return ['kinds' => self::MODEL_JOBS, 'reason' => "low disk ({$s['disk_mb']} MB free): the page file cannot grow"];
        }
        if ($s['idle_s'] < self::QUIET_SECONDS) {
            return ['kinds' => self::SWAPPING, 'reason' => 'in use: keeping the GPU for replies'];
        }
        return ['kinds' => [], 'reason' => null];
    }

    /** @return array{commit_mb:?int,disk_mb:?int,idle_s:int} */
    public static function measure(): array
    {
        if (self::$cache === null || time() - self::$cache['at'] >= self::CACHE_SECONDS) {
            $disk = @disk_free_space(Media::root());
            self::$cache = ['at' => time(), 'commit_mb' => self::commitFreeMb(), 'disk_mb' => $disk === false ? null : (int) ($disk / 1048576)];
        }
        $t = @filemtime(self::marker());
        return ['commit_mb' => self::$cache['commit_mb'], 'disk_mb' => self::$cache['disk_mb'], 'idle_s' => $t ? max(0, time() - $t) : PHP_INT_MAX];
    }

    /** Memory that can still be allocated (RAM + page file), in MB; null if unknown. */
    private static function commitFreeMb(): ?int
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $out = @shell_exec('powershell -NoProfile -NonInteractive -Command "(Get-CimInstance Win32_OperatingSystem).FreeVirtualMemory" 2>NUL');
            return is_string($out) && ctype_digit(trim($out)) ? (int) ((int) trim($out) / 1024) : null;
        }
        $info = @file_get_contents('/proc/meminfo');
        if (is_string($info) && preg_match('/^MemAvailable:\s+(\d+)/m', $info, $m)) {
            return (int) ((int) $m[1] / 1024);
        }
        return null;
    }

    private static function marker(): string
    {
        return Media::root() . '/.interactive';
    }
}
