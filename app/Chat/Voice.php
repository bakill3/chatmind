<?php
declare(strict_types=1);

namespace ChatMind\Chat;

use ChatMind\Database;
use ChatMind\Lab\Judge;

/**
 * The user's production voice model: a character-level authorship classifier used to
 * rank reply candidates. Trained on everything the user wrote against what other
 * people wrote, plus hard negatives: shadow drafts that lost to the real reply.
 *
 * Stored in storage/lab/voice-<user>.json (outside the web root, git-ignored) and
 * retrained when enough new messages arrived, so it follows the user's style drift.
 */
final class Voice
{
    private const RETRAIN_AFTER = 300;   // new messages from the user
    private const MAX_PER_CLASS = 12000; // most recent messages per class

    /** @var array<int, Judge|null> */
    private static array $cache = [];

    public static function file(int $userId): string
    {
        $base = getenv('CM_STORAGE_DIR') ?: CM_ROOT . '/storage';
        return rtrim($base, '/\\') . "/lab/voice-{$userId}.json";
    }

    /** The trained model, training it on first use. Null when there is too little data. */
    public static function model(int $userId): ?Judge
    {
        if (array_key_exists($userId, self::$cache)) {
            return self::$cache[$userId];
        }
        $meta = self::meta($userId);
        $mine = self::countMine($userId);
        $j = Judge::load(self::file($userId));
        if ($j === null || $meta === null || $mine - (int) $meta['mine'] >= self::RETRAIN_AFTER) {
            $j = self::train($userId);
        }
        return self::$cache[$userId] = $j;
    }

    public static function train(int $userId): ?Judge
    {
        $pdo = Database::pdo();
        $q = static function (string $cond) use ($pdo, $userId): array {
            $stmt = $pdo->prepare(
                "SELECT m.body FROM messages m JOIN conversations c ON c.id = m.conversation_id
                  WHERE c.user_id = ? AND m.kind = 'text' AND c.ai_policy <> 'exclude' AND {$cond}
                  ORDER BY m.id DESC LIMIT " . self::MAX_PER_CLASS
            );
            $stmt->execute([$userId]);
            return array_values(array_filter(array_column($stmt->fetchAll(), 'body'), static fn ($t) => trim((string) $t) !== ''));
        };
        $mine = $q('m.sender = c.me');
        $others = $q('m.sender <> c.me');
        if (count($mine) < 50 || count($others) < 50) {
            @unlink(self::file($userId));
            return null;
        }
        // Hard negatives: drafts the user did not send. They carry the model's habits,
        // which is exactly what the ranker must learn to push down.
        $stmt = $pdo->prepare(
            'SELECT s.draft FROM shadow_drafts s JOIN conversations c ON c.id = s.conversation_id
              WHERE c.user_id = ? AND s.matched_at IS NOT NULL ORDER BY s.id DESC LIMIT 2000'
        );
        $stmt->execute([$userId]);
        $hard = array_column($stmt->fetchAll(), 'draft');
        $rej = $pdo->prepare("SELECT r.reply FROM replies r JOIN conversations c ON c.id = r.conversation_id WHERE c.user_id = ? AND r.status = 'rejected'");
        $rej->execute([$userId]);
        $hard = array_merge($hard, array_column($rej->fetchAll(), 'reply'));

        $nm = count($mine);
        $samples = [];
        foreach ($mine as $t) {
            $samples[] = [$t, 1, 1.0];
        }
        $wo = $hard ? 0.7 : 1.0;
        foreach ($others as $t) {
            $samples[] = [$t, 0, $wo * $nm / count($others)];
        }
        foreach ($hard as $t) {
            $samples[] = [$t, 0, 0.3 * $nm / count($hard)];
        }
        $j = Judge::train($samples, 23, ['c', 's']);
        $j->save(self::file($userId));
        file_put_contents(self::file($userId) . '.meta', json_encode(['mine' => self::countMine($userId), 'hard' => count($hard), 'trained_at' => Database::now()]));
        unset(self::$cache[$userId]);
        return $j;
    }

    /** Retrain when missing, or once the user has sent 10% more messages (min 200). */
    public static function stale(int $userId): bool
    {
        $meta = self::meta($userId);
        if ($meta === null) {
            return true;
        }
        $now = self::countMine($userId);
        return $now - (int) $meta['mine'] >= max(200, (int) ($meta['mine'] * 0.1));
    }

    public static function meta(int $userId): ?array
    {
        $f = self::file($userId) . '.meta';
        return is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    }

    public static function forget(int $userId): void
    {
        @unlink(self::file($userId));
        @unlink(self::file($userId) . '.meta');
        unset(self::$cache[$userId]);
    }

    private static function countMine(int $userId): int
    {
        $stmt = Database::pdo()->prepare("SELECT COUNT(*) FROM messages m JOIN conversations c ON c.id = m.conversation_id WHERE c.user_id = ? AND m.sender = c.me AND m.kind = 'text'");
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }
}
