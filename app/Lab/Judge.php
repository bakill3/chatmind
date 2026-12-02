<?php
declare(strict_types=1);

namespace ChatMind\Lab;

/**
 * Authorship judge: "did the user write this?"
 *
 * Logistic regression over hashed character 1-4 grams (case, punctuation and emoji
 * kept: they carry style), lowercase word uni/bigrams and a few shape features
 * (length, line count). Character n-grams are the standard strong baseline for
 * short-text authorship verification and need no GPU or model download.
 *
 * Independence rules, so the judge is not grading its own homework:
 *  - trained only on messages sent before the evaluation cutoff
 *  - negatives are other people's messages and drafts from a deliberately naive
 *    generator, never drafts from the pipeline being evaluated
 *  - its accuracy on held-out real messages is reported with every run
 */
final class Judge
{
    private const DIM = 1 << 20;
    private const EPOCHS = 8;

    /** @var array<int,float> */
    private array $w = [];
    private float $b = 0.0;

    /**
     * @param list<array{0:string,1:int,2:float}> $samples [text, label 1=user, weight]
     */
    public static function train(array $samples, int $seed = 1): self
    {
        $j = new self();
        $g2 = [];
        $gb = 0.0;
        $lr = 0.2;
        $l2 = 1e-6;
        $order = array_keys($samples);
        mt_srand($seed);
        for ($e = 0; $e < self::EPOCHS; $e++) {
            // Seeded Fisher-Yates so training is reproducible.
            for ($i = count($order) - 1; $i > 0; $i--) {
                $k = mt_rand(0, $i);
                [$order[$i], $order[$k]] = [$order[$k], $order[$i]];
            }
            foreach ($order as $i) {
                // Features are rebuilt per step: slower, but memory stays flat for large histories.
                [$text, $y, $wt] = $samples[$i];
                $x = self::features($text);
                $g = ($j->score($x) - $y) * $wt;
                foreach ($x as $f => $v) {
                    $w = $j->w[$f] ?? 0.0;
                    $grad = $g * $v + $l2 * $w;
                    $g2[$f] = ($g2[$f] ?? 0.0) + $grad * $grad;
                    $j->w[$f] = $w - $lr * $grad / sqrt($g2[$f] + 1e-8);
                }
                $gb += $g * $g;
                $j->b -= $lr * $g / sqrt($gb + 1e-8);
            }
        }
        return $j;
    }

    /** Probability that the user wrote $text. */
    public function prob(string $text): float
    {
        return $this->score(self::features($text));
    }

    /** @param array<int,float> $x */
    private function score(array $x): float
    {
        $z = $this->b;
        foreach ($x as $f => $v) {
            $z += ($this->w[$f] ?? 0.0) * $v;
        }
        return 1.0 / (1.0 + exp(-max(-30.0, min(30.0, $z))));
    }

    /** @return array<int,float> hashed, L2-normalised binary features */
    public static function features(string $text): array
    {
        $keys = [];
        $chars = mb_str_split("\x02" . $text . "\x03");
        $n = count($chars);
        for ($i = 0; $i < $n; $i++) {
            $g = '';
            for ($k = 0; $k < 4 && $i + $k < $n; $k++) {
                $g .= $chars[$i + $k];
                $keys['c' . $g] = true;
            }
        }
        preg_match_all('/[\p{L}\p{N}\']+|[^\s\p{L}\p{N}]/u', mb_strtolower($text), $m);
        $prev = '^';
        foreach ($m[0] as $w) {
            $keys['w' . $w] = true;
            $keys['b' . $prev . ' ' . $w] = true;
            $prev = $w;
        }
        $keys['len' . min(14, (int) floor(log(1 + mb_strlen($text), 1.5)))] = true;
        $keys['lines' . min(5, substr_count($text, "\n") + 1)] = true;
        $x = [];
        foreach ($keys as $k => $_) {
            $x[crc32((string) $k) % self::DIM] = 1.0;
        }
        $norm = 1 / sqrt(max(1, count($x)));
        foreach ($x as $f => $_) {
            $x[$f] = $norm;
        }
        return $x;
    }
}
