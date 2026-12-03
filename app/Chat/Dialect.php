<?php
declare(strict_types=1);

namespace ChatMind\Chat;

/**
 * Brazilian Portuguese slips in drafts for someone who writes European Portuguese.
 * Models trained mostly on Brazilian text drift into "a gente se fala", "te mando",
 * "estou fazendo". A style judge on character n-grams barely notices, a reader does.
 *
 * Markers only count when the user rarely writes them (see foreign()): someone who
 * does say "pra" or "você" keeps them.
 */
final class Dialect
{
    /** label => pattern, matched on lowercased text */
    private const BRAZILIAN = [
        'gerund' => '/\b(?:estou|est[aá]s?|estamos|estava|tava|t[oô]|t[aá])\s+\p{L}{2,}(?:ando|endo|indo)\b/u', // PT: "a fazer"
        'proclitic' => '/(?:^|[.!?\n]\s*)(?:me|te|nos)\s+(?:manda|mande|diz|fala|liga|avisa|passa|conta|envia|mando|falo|ligo|aviso|digo|passo|envio|conto)\b/u',
        'eu te' => '/\beu\s+te\s+\p{L}+/u',
        'a gente' => '/\ba gente\b/u',
        'você' => '/\bvoc[eê]s?\b/u',
        'pra' => '/\bpr[ao]s?\b/u',
        'oi' => '/(?:^|\s)oi(?:\s|[!,.]|$)/u',
        'tá bom' => '/\bt[aá] bom\b/u',
        'entendi' => '/\bentendi\b/u',
        'vocab' => '/\b(?:legal|beleza|rol[eê]|valeu|galera|bacana|grana|celular|[oô]nibus|meu rei|lance|cara,|n[eé]\?)/u',
    ];

    /** @return list<string> labels of the Brazilian markers in $text */
    public static function brazilian(string $text): array
    {
        $t = mb_strtolower($text);
        $hit = [];
        foreach (self::BRAZILIAN as $label => $re) {
            if (preg_match($re, $t)) {
                $hit[] = $label;
            }
        }
        return $hit;
    }

    /**
     * Share of the user's own messages that use each marker. Empty (check off) unless
     * the user writes Portuguese: "legal" or "pro" in English is not a slip.
     *
     * @param list<string> $mine
     * @return array<string,float>
     */
    public static function rates(array $mine): array
    {
        $pt = count(preg_grep('/\b(?:n[aã]o|que|isso|est[aá]|tou|fixe|bu[eé]|obrigad[oa]|tamb[eé]m|amanh[aã])\b/iu', $mine));
        if ($pt < 0.1 * count($mine) || count($mine) < 50) {
            return [];
        }
        $count = array_fill_keys(array_keys(self::BRAZILIAN), 0);
        foreach ($mine as $m) {
            foreach (self::brazilian($m) as $label) {
                $count[$label]++;
            }
        }
        $n = max(1, count($mine));
        return array_map(static fn ($c) => $c / $n, $count);
    }

    /** @return array<string,float> rates() over the user's latest 3000 typed messages */
    public static function forUser(int $userId): array
    {
        static $cache = [];
        if (!isset($cache[$userId])) {
            $stmt = \ChatMind\Database::pdo()->prepare(
                "SELECT m.body FROM messages m JOIN conversations c ON c.id = m.conversation_id
                  WHERE c.user_id = ? AND m.kind = 'text' AND m.sender = c.me ORDER BY m.id DESC LIMIT 3000"
            );
            $stmt->execute([$userId]);
            $cache[$userId] = self::rates($stmt->fetchAll(\PDO::FETCH_COLUMN));
        }
        return $cache[$userId];
    }

    /**
     * Markers in $text that the user almost never writes (under 0.3% of their messages).
     *
     * @param array<string,float> $rates from rates()
     * @return list<string>
     */
    public static function foreign(string $text, array $rates): array
    {
        if (!$rates) {
            return [];
        }
        return array_values(array_filter(self::brazilian($text), static fn ($l) => ($rates[$l] ?? 0.0) < 0.003));
    }
}
