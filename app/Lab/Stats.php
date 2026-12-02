<?php
declare(strict_types=1);

namespace ChatMind\Lab;

/**
 * Small statistics kit for the lab. Every headline number is reported with a
 * 95% interval so that a 2-point "improvement" on 100 cases is not mistaken for
 * progress. Bootstraps are seeded, so the same run gives the same interval.
 */
final class Stats
{
    private const B = 2000;

    /** @param list<float> $xs @return array{mean:float, lo:float, hi:float, n:int} */
    public static function mean(array $xs, int $seed = 1): array
    {
        $n = count($xs);
        if ($n === 0) {
            return ['mean' => 0.0, 'lo' => 0.0, 'hi' => 0.0, 'n' => 0];
        }
        mt_srand($seed);
        $means = [];
        for ($b = 0; $b < self::B; $b++) {
            $s = 0.0;
            for ($i = 0; $i < $n; $i++) {
                $s += $xs[mt_rand(0, $n - 1)];
            }
            $means[] = $s / $n;
        }
        return ['mean' => array_sum($xs) / $n] + self::interval($means) + ['n' => $n];
    }

    /**
     * Paired difference b - a over the same cases (same order). The interval is what
     * decides whether a change helped: if it contains 0, it did not, measurably.
     *
     * @param list<float> $a @param list<float> $b
     */
    public static function pairedDiff(array $a, array $b, int $seed = 1): array
    {
        return self::mean(array_map(static fn ($x, $y) => $y - $x, $a, $b), $seed);
    }

    /**
     * Area under the ROC curve: the chance that a random positive scores above a
     * random negative. 0.5 means the two sets cannot be told apart.
     *
     * @param list<float> $pos @param list<float> $neg
     */
    public static function auc(array $pos, array $neg): float
    {
        if (!$pos || !$neg) {
            return 0.5;
        }
        $all = [];
        foreach ($pos as $s) {
            $all[] = [$s, 1];
        }
        foreach ($neg as $s) {
            $all[] = [$s, 0];
        }
        usort($all, static fn ($x, $y) => $x[0] <=> $y[0]);
        // Average ranks for ties.
        $ranks = [];
        $n = count($all);
        for ($i = 0; $i < $n;) {
            $j = $i;
            while ($j + 1 < $n && $all[$j + 1][0] === $all[$i][0]) {
                $j++;
            }
            for ($k = $i; $k <= $j; $k++) {
                $ranks[$k] = ($i + $j) / 2 + 1;
            }
            $i = $j + 1;
        }
        $sum = 0.0;
        foreach ($all as $k => $row) {
            if ($row[1] === 1) {
                $sum += $ranks[$k];
            }
        }
        $np = count($pos);
        $nn = count($neg);
        return ($sum - $np * ($np + 1) / 2) / ($np * $nn);
    }

    /**
     * AUC with a paired bootstrap: cases are resampled together, so each draft is
     * always compared against the real reply it replaces.
     *
     * @param list<float> $pos @param list<float> $neg same length, index-aligned
     */
    public static function pairedAuc(array $pos, array $neg, int $seed = 1): array
    {
        $n = min(count($pos), count($neg));
        mt_srand($seed);
        $vals = [];
        for ($b = 0; $b < 400; $b++) {
            $p = $q = [];
            for ($i = 0; $i < $n; $i++) {
                $k = mt_rand(0, $n - 1);
                $p[] = $pos[$k];
                $q[] = $neg[$k];
            }
            $vals[] = self::auc($p, $q);
        }
        return ['mean' => self::auc($pos, $neg)] + self::interval($vals) + ['n' => $n];
    }

    /** Wilson score interval for k successes out of n. */
    public static function wilson(int $k, int $n): array
    {
        if ($n === 0) {
            return ['mean' => 0.0, 'lo' => 0.0, 'hi' => 0.0, 'n' => 0];
        }
        $z = 1.96;
        $p = $k / $n;
        $den = 1 + $z * $z / $n;
        $mid = ($p + $z * $z / (2 * $n)) / $den;
        $half = $z * sqrt($p * (1 - $p) / $n + $z * $z / (4 * $n * $n)) / $den;
        return ['mean' => $p, 'lo' => max(0.0, $mid - $half), 'hi' => min(1.0, $mid + $half), 'n' => $n];
    }

    public static function median(array $xs): float
    {
        if (!$xs) {
            return 0.0;
        }
        sort($xs);
        $n = count($xs);
        return $n % 2 ? (float) $xs[intdiv($n, 2)] : ($xs[$n / 2 - 1] + $xs[$n / 2]) / 2;
    }

    /** @return array{lo:float, hi:float} the 2.5% and 97.5% percentiles */
    private static function interval(array $vals): array
    {
        sort($vals);
        $n = count($vals);
        return ['lo' => (float) $vals[(int) floor(0.025 * ($n - 1))], 'hi' => (float) $vals[(int) ceil(0.975 * ($n - 1))]];
    }
}
