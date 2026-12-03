<?php
declare(strict_types=1);

namespace ChatMind\Chat;

use ChatMind\Config;
use ChatMind\Database;
use ChatMind\Jobs\Queue;

/**
 * Voice notes to text, locally (tools/transcribe.py, faster-whisper). Transcripts
 * are stored next to the message, never in its body, so style learning keeps using
 * only what the user typed. Prompts, memory search and exports read them.
 */
final class Transcriber
{
    public const BATCH = 25;
    private const TIMEOUT = 180; // seconds without a result before giving up on the batch

    /** The Python that has faster-whisper: WHISPER_PYTHON, or the local venv. */
    public static function python(): ?string
    {
        $env = (string) (Config::get('WHISPER_PYTHON') ?? '');
        if ($env !== '') {
            return is_file($env) ? $env : null;
        }
        foreach (['/storage/py/venv/Scripts/python.exe', '/storage/py/venv/bin/python'] as $p) {
            if (is_file(CM_ROOT . $p)) {
                return CM_ROOT . $p;
            }
        }
        return null;
    }

    public static function available(): bool
    {
        return self::python() !== null;
    }

    /** Queue one transcription job for the user unless one is already waiting. */
    public static function schedule(int $userId): void
    {
        if (!self::available()) {
            return;
        }
        $stmt = Database::pdo()->prepare("SELECT COUNT(*) FROM jobs WHERE user_id = ? AND kind = 'media.transcribe' AND status IN ('queued', 'running')");
        $stmt->execute([$userId]);
        if ((int) $stmt->fetchColumn() === 0) {
            Queue::push($userId, 'media.transcribe', [], 5);
        }
    }

    /** Voice notes not transcribed yet, newest first. Chats with AI turned off are skipped. */
    public static function pending(int $userId, int $limit = self::BATCH): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT m.id, m.media_path FROM messages m JOIN conversations c ON c.id = m.conversation_id
              WHERE c.user_id = ? AND c.ai_policy <> 'exclude' AND m.transcript IS NULL
                AND m.media_path IS NOT NULL AND m.media_mime LIKE 'audio/%'
              ORDER BY m.id DESC LIMIT " . (int) $limit
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }

    /**
     * Transcribe a batch. Returns [done, failed]. Unreadable files are marked with an
     * empty transcript so they are not retried forever.
     *
     * @return array{0:int,1:int}
     */
    public static function run(array $rows): array
    {
        $python = self::python();
        $items = [];
        foreach ($rows as $r) {
            $abs = Media::abs((string) $r['media_path']);
            if (is_file($abs)) {
                $items[] = ['id' => (int) $r['id'], 'path' => $abs];
            } else {
                self::save((int) $r['id'], '');
            }
        }
        if (!$items || $python === null) {
            return [0, count($rows) - count($items)];
        }
        $env = getenv();
        foreach (['WHISPER_MODEL', 'WHISPER_DEVICE'] as $k) {
            if ((string) (Config::get($k) ?? '') !== '') {
                $env[$k] = (string) Config::get($k);
            }
        }
        // Output goes to files that are polled: non-blocking pipes are unreliable on Windows.
        $outFile = tempnam(sys_get_temp_dir(), 'cmw');
        $errFile = tempnam(sys_get_temp_dir(), 'cmw');
        $proc = proc_open([$python, CM_ROOT . '/tools/transcribe.py'], [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']], $pipes, null, $env);
        if (!is_resource($proc)) {
            throw new \RuntimeException('could not start the transcriber');
        }
        fwrite($pipes[0], json_encode($items));
        fclose($pipes[0]);
        $done = $failed = 0;
        $offset = 0;
        $deadline = time() + self::TIMEOUT; // per result, so a hung model never blocks the worker
        $collect = static function () use ($outFile, &$offset, &$done, &$failed, &$deadline): void {
            $data = (string) @file_get_contents($outFile, false, null, $offset);
            $end = strrpos($data, "\n");
            if ($end === false) {
                return;
            }
            $offset += $end + 1;
            foreach (explode("\n", substr($data, 0, $end)) as $line) {
                $row = json_decode($line, true);
                if (is_array($row) && isset($row['id'])) {
                    self::save((int) $row['id'], isset($row['error']) ? '' : trim((string) $row['text']));
                    isset($row['error']) ? $failed++ : $done++;
                    $deadline = time() + self::TIMEOUT;
                }
            }
        };
        while (proc_get_status($proc)['running'] && time() < $deadline) {
            usleep(300000);
            $collect();
        }
        $timedOut = proc_get_status($proc)['running'];
        if ($timedOut) {
            proc_terminate($proc);
        }
        $code = proc_close($proc);
        $collect();
        $err = trim((string) @file_get_contents($errFile));
        @unlink($outFile);
        @unlink($errFile);
        if ($done + $failed === 0 && ($timedOut || $code !== 0)) {
            throw new \RuntimeException($timedOut ? 'transcriber timed out' : 'transcriber failed: ' . mb_substr($err, -300));
        }
        return [$done, $failed];
    }

    public static function save(int $messageId, string $text): void
    {
        Database::pdo()->prepare('UPDATE messages SET transcript = ? WHERE id = ?')->execute([mb_substr($text, 0, 8000), $messageId]);
        if ($text !== '') {
            Memory::addTranscript($messageId, $text);
        }
    }
}
