<?php
declare(strict_types=1);

namespace ChatMind\Jobs;

use ChatMind\Database;

/**
 * Minimal durable job queue on the main database (no Redis, no extra service).
 * A single worker process claims jobs one at a time, which also keeps GPU work
 * serialized on small machines.
 */
final class Queue
{
    public const MAX_ATTEMPTS = 3;

    public static function push(int $userId, string $kind, array $payload, int $delaySeconds = 0): int
    {
        $pdo = Database::pdo();
        $now = Database::now();
        $pdo->prepare('INSERT INTO jobs (user_id, kind, payload, status, run_after, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$userId, $kind, json_encode($payload, JSON_UNESCAPED_UNICODE), 'queued', gmdate('Y-m-d H:i:s', time() + $delaySeconds), $now, $now]);
        return (int) $pdo->lastInsertId();
    }

    /** Queue a batch job unless one of that kind is already waiting or running for this user. */
    public static function once(int $userId, string $kind, int $delaySeconds = 0): void
    {
        $stmt = Database::pdo()->prepare("SELECT COUNT(*) FROM jobs WHERE user_id = ? AND kind = ? AND status IN ('queued', 'running')");
        $stmt->execute([$userId, $kind]);
        $busy = (int) $stmt->fetchColumn() > 0;
        $stmt->closeCursor();
        if (!$busy) {
            self::push($userId, $kind, [], $delaySeconds);
        }
    }

    /** Claim the oldest ready job, or null. The status update is conditional, so two workers never take the same job. */
    public static function claim(?array $kinds = null, array $skip = []): ?array
    {
        $pdo = Database::pdo();
        $in = $kinds ? ' AND kind IN (' . implode(',', array_fill(0, count($kinds), '?')) . ')' : '';
        $in .= $skip ? ' AND kind NOT IN (' . implode(',', array_fill(0, count($skip), '?')) . ')' : '';
        for ($try = 0; $try < 5; $try++) {
            $stmt = $pdo->prepare("SELECT * FROM jobs WHERE status = 'queued' AND run_after <= ?{$in} ORDER BY id LIMIT 1");
            $stmt->execute(array_merge([Database::now()], $kinds ?? [], array_values($skip)));
            $job = $stmt->fetch();
            $stmt->closeCursor();
            if (!$job) {
                return null;
            }
            $upd = $pdo->prepare("UPDATE jobs SET status = 'running', attempts = attempts + 1, updated_at = ? WHERE id = ? AND status = 'queued'");
            $upd->execute([Database::now(), $job['id']]);
            if ($upd->rowCount() === 1) {
                $job['payload'] = json_decode((string) $job['payload'], true) ?: [];
                $job['attempts'] = (int) $job['attempts'] + 1; // as stored after the claim
                return $job;
            }
        }
        return null;
    }

    public static function done(int $id): void
    {
        Database::pdo()->prepare("UPDATE jobs SET status = 'done', error = NULL, updated_at = ? WHERE id = ?")->execute([Database::now(), $id]);
    }

    /** Retry with backoff, or give up after MAX_ATTEMPTS. */
    public static function fail(array $job, string $error): void
    {
        $final = (int) $job['attempts'] >= self::MAX_ATTEMPTS;
        Database::pdo()->prepare('UPDATE jobs SET status = ?, error = ?, run_after = ?, updated_at = ? WHERE id = ?')->execute([
            $final ? 'failed' : 'queued', mb_substr($error, 0, 500),
            gmdate('Y-m-d H:i:s', time() + 30 * (2 ** (int) $job['attempts'])), Database::now(), $job['id'],
        ]);
    }

    /** Jobs left 'running' by a crashed worker go back to the queue. */
    public static function recover(int $staleSeconds = 600): int
    {
        $stmt = Database::pdo()->prepare("UPDATE jobs SET status = 'queued' WHERE status = 'running' AND updated_at < ?");
        $stmt->execute([gmdate('Y-m-d H:i:s', time() - $staleSeconds)]);
        return $stmt->rowCount();
    }

    /** Drop finished jobs older than a week. */
    public static function prune(): void
    {
        Database::pdo()->prepare("DELETE FROM jobs WHERE status IN ('done', 'failed') AND updated_at < ?")->execute([gmdate('Y-m-d H:i:s', time() - 7 * 86400)]);
    }

    public static function pending(?string $kind = null): int
    {
        $sql = "SELECT COUNT(*) FROM jobs WHERE status IN ('queued', 'running')" . ($kind ? ' AND kind = ?' : '');
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($kind ? [$kind] : []);
        return (int) $stmt->fetchColumn();
    }
}
