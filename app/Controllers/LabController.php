<?php
declare(strict_types=1);

namespace ChatMind\Controllers;

use ChatMind\Chat\Conversations;
use ChatMind\Database;
use ChatMind\Http\Auth;
use ChatMind\Http\Csrf;
use ChatMind\Http\Response;
use ChatMind\Lab\Runner;
use ChatMind\Lab\Stats;
use ChatMind\View;

/**
 * "Spot the real one": blind human evaluation of benchmark runs.
 *
 * The client never learns which option is real before answering: the side is
 * drawn here and kept in the session, and correctness is computed here.
 */
final class LabController
{
    public static function page(): void
    {
        $user = Auth::require();
        Response::html(View::render('app/lab', [
            'user' => $user,
            'conversations' => Conversations::forUser($user['id']),
            'active' => null,
            'runs' => self::runs($user['id']),
        ]));
    }

    public static function next(): void
    {
        $user = Auth::require();
        $run = self::run($user['id'], (int) ($_GET['run'] ?? 0));
        $track = ($_GET['track'] ?? 'open') === 'intent' ? 'intent' : 'open';
        // An unjudged case with a usable draft that differs from the real reply.
        $stmt = Database::pdo()->prepare(
            "SELECT c.* FROM eval_cases c LEFT JOIN eval_judgments j ON j.case_id = c.id
              WHERE c.run_id = ? AND c.track = ? AND j.id IS NULL AND c.draft <> '' AND c.draft <> c.real_reply
              ORDER BY " . (Database::driver() === 'sqlite' ? 'RANDOM()' : 'RAND()') . ' LIMIT 1'
        );
        $stmt->execute([$run['id'], $track]);
        $case = $stmt->fetch();
        $score = self::score($run['id'], $track);
        if (!$case) {
            Response::json(['ok' => true, 'done' => true, 'score' => $score]);
        }
        $realFirst = random_int(0, 1) === 1;
        $_SESSION['lab'][(int) $case['id']] = $realFirst ? 'a' : 'b';
        $context = json_decode($case['context_json'], true) ?: [];
        // Drop the final turn from context: it is the message being answered, shown separately.
        $tail = array_reverse($context);
        while ($tail && !$tail[0]['mine']) {
            array_shift($tail);
        }
        Response::json([
            'ok' => true,
            'done' => false,
            'case' => (int) $case['id'],
            'context' => array_slice(array_reverse($tail), -4),
            'them' => $case['them'],
            'a' => $realFirst ? $case['real_reply'] : $case['draft'],
            'b' => $realFirst ? $case['draft'] : $case['real_reply'],
            'score' => $score,
        ]);
    }

    public static function judge(): void
    {
        $user = Auth::require();
        Csrf::verify();
        $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
        $caseId = (int) ($in['case'] ?? 0);
        $pick = (string) ($in['pick'] ?? '');
        $realSide = $_SESSION['lab'][$caseId] ?? null;
        if ($realSide === null || !in_array($pick, ['a', 'b', 'unsure'], true)) {
            Response::json(['ok' => false, 'error' => 'stale'], 422);
        }
        $stmt = Database::pdo()->prepare('SELECT c.id, c.run_id, c.track, c.real_reply, c.draft FROM eval_cases c JOIN eval_runs r ON r.id = c.run_id WHERE c.id = ? AND r.user_id = ?');
        $stmt->execute([$caseId, $user['id']]);
        $case = $stmt->fetch();
        if (!$case) {
            Response::json(['ok' => false, 'error' => 'not_found'], 404);
        }
        unset($_SESSION['lab'][$caseId]);
        $choice = $pick === 'unsure' ? 'unsure' : ($pick === $realSide ? 'real' : 'draft');
        Database::pdo()->prepare(Database::insertIgnore() . ' INTO eval_judgments (case_id, choice, correct, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$caseId, $choice, $choice === 'unsure' ? null : (int) ($choice === 'real'), Database::now()]);
        Response::json(['ok' => true, 'choice' => $choice, 'real_side' => $realSide, 'score' => self::score((int) $case['run_id'], $case['track'])]);
    }

    /** @return list<array> runs with their stored summary and human accuracy */
    private static function runs(int $userId): array
    {
        $stmt = Database::pdo()->prepare('SELECT id, variant, model, dataset, summary_json, created_at FROM eval_runs WHERE user_id = ? AND summary_json IS NOT NULL ORDER BY id DESC');
        $stmt->execute([$userId]);
        return array_map(static fn ($r) => $r + ['summary' => json_decode($r['summary_json'], true), 'human' => Runner::human((int) $r['id'])], $stmt->fetchAll());
    }

    private static function run(int $userId, int $runId): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM eval_runs WHERE id = ? AND user_id = ?');
        $stmt->execute([$runId, $userId]);
        $run = $stmt->fetch();
        if (!$run) {
            Response::json(['ok' => false, 'error' => 'not_found'], 404);
        }
        return $run;
    }

    private static function score(int $runId, string $track): array
    {
        $stmt = Database::pdo()->prepare('SELECT j.correct FROM eval_judgments j JOIN eval_cases c ON c.id = j.case_id WHERE c.run_id = ? AND c.track = ?');
        $stmt->execute([$runId, $track]);
        $rows = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        $decided = array_values(array_filter($rows, static fn ($c) => $c !== null));
        $right = count(array_filter($decided, static fn ($c) => (int) $c === 1));
        return ['judged' => count($rows), 'unsure' => count($rows) - count($decided), 'right' => $right, 'accuracy' => Stats::wilson($right, count($decided))];
    }
}
