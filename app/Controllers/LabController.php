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
        Response::json([
            'ok' => true,
            'done' => false,
            'case' => (int) $case['id'],
            'context' => self::context($case['context_json']),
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

    public const SENDABLE = ['as_is', 'edits', 'no'];
    /** What can be wrong with a draft, beyond "it did not sound like me". */
    public const ISSUES = ['decision', 'tone', 'humor', 'length', 'splitting', 'invented', 'dialect', 'robotic', 'context'];

    /** After a blind pick: would you send the draft, and what is wrong with it? */
    public static function rate(): void
    {
        $user = Auth::require();
        Csrf::verify();
        $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
        $sendable = (string) ($in['sendable'] ?? '');
        $issues = array_values(array_intersect(self::ISSUES, (array) ($in['issues'] ?? [])));
        if (!in_array($sendable, self::SENDABLE, true)) {
            Response::json(['ok' => false, 'error' => 'invalid'], 422);
        }
        // Only an already judged case of this user's own runs (the real reply was revealed first).
        $stmt = Database::pdo()->prepare('UPDATE eval_judgments SET sendable = ?, issues = ?
            WHERE case_id = ? AND case_id IN (SELECT c.id FROM eval_cases c JOIN eval_runs r ON r.id = c.run_id WHERE r.user_id = ?)');
        $stmt->execute([$sendable, implode(',', $issues), (int) ($in['case'] ?? 0), $user['id']]);
        Response::json(['ok' => $stmt->rowCount() === 1], $stmt->rowCount() === 1 ? 200 : 404);
    }

    /** Head-to-head: two runs' drafts for the same message, sides drawn here. */
    public static function duel(): void
    {
        $user = Auth::require();
        $a = self::run($user['id'], (int) ($_GET['a'] ?? 0));
        $b = self::run($user['id'], (int) ($_GET['b'] ?? 0));
        if ((int) $a['id'] === (int) $b['id']) {
            Response::json(['ok' => false, 'error' => 'same_run'], 422);
        }
        [$a, $b] = (int) $a['id'] < (int) $b['id'] ? [$a, $b] : [$b, $a];
        $stmt = Database::pdo()->prepare(
            "SELECT ca.id AS ida, cb.id AS idb, ca.them, ca.context_json, ca.draft AS da, cb.draft AS db
               FROM eval_cases ca JOIN eval_cases cb ON cb.message_id = ca.message_id AND cb.track = ca.track AND cb.run_id = ?
               LEFT JOIN eval_duels d ON d.case_a = ca.id AND d.case_b = cb.id
              WHERE ca.run_id = ? AND d.id IS NULL AND ca.draft <> '' AND cb.draft <> '' AND ca.draft <> cb.draft
              ORDER BY " . (Database::driver() === 'sqlite' ? 'RANDOM()' : 'RAND()') . ' LIMIT 1'
        );
        $stmt->execute([$b['id'], $a['id']]);
        $pair = $stmt->fetch();
        $score = Runner::duels((int) $a['id'], (int) $b['id']);
        if (!$pair) {
            Response::json(['ok' => true, 'done' => true, 'score' => $score]);
        }
        $flip = random_int(0, 1) === 1; // left/right drawn here, never sent to the client
        $_SESSION['duel'][$pair['ida'] . ':' . $pair['idb']] = $flip;
        Response::json([
            'ok' => true, 'done' => false, 'key' => $pair['ida'] . ':' . $pair['idb'],
            'context' => self::context($pair['context_json']), 'them' => $pair['them'],
            'left' => $flip ? $pair['db'] : $pair['da'], 'right' => $flip ? $pair['da'] : $pair['db'],
            'score' => $score,
        ]);
    }

    public static function duelPick(): void
    {
        $user = Auth::require();
        Csrf::verify();
        $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
        $key = (string) ($in['key'] ?? '');
        $pick = (string) ($in['pick'] ?? '');
        $flip = $_SESSION['duel'][$key] ?? null;
        if ($flip === null || !in_array($pick, ['left', 'right', 'tie'], true) || !preg_match('/^(\d+):(\d+)$/', $key, $m)) {
            Response::json(['ok' => false, 'error' => 'stale'], 422);
        }
        unset($_SESSION['duel'][$key]);
        $own = Database::pdo()->prepare('SELECT COUNT(*) FROM eval_cases c JOIN eval_runs r ON r.id = c.run_id WHERE c.id IN (?, ?) AND r.user_id = ?');
        $own->execute([(int) $m[1], (int) $m[2], $user['id']]);
        if ((int) $own->fetchColumn() !== 2) {
            Response::json(['ok' => false, 'error' => 'not_found'], 404);
        }
        $winner = $pick === 'tie' ? 'tie' : (($pick === 'left') !== $flip ? 'a' : 'b');
        Database::pdo()->prepare(Database::insertIgnore() . ' INTO eval_duels (case_a, case_b, winner, created_at) VALUES (?, ?, ?, ?)')
            ->execute([(int) $m[1], (int) $m[2], $winner, Database::now()]);
        $runs = Database::pdo()->prepare('SELECT run_id FROM eval_cases WHERE id IN (?, ?) ORDER BY run_id');
        $runs->execute([(int) $m[1], (int) $m[2]]);
        [$ra, $rb] = array_map('intval', $runs->fetchAll(\PDO::FETCH_COLUMN));
        Response::json(['ok' => true, 'winner' => $winner, 'left_was' => $flip ? 'b' : 'a', 'score' => Runner::duels($ra, $rb)]);
    }

    /** The turns before the message being answered (that one is shown separately). */
    private static function context(string $json): array
    {
        $tail = array_reverse(json_decode($json, true) ?: []);
        while ($tail && !$tail[0]['mine']) {
            array_shift($tail);
        }
        return array_slice(array_reverse($tail), -4);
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
