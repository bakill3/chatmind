<?php
declare(strict_types=1);

namespace ChatMind\Chat;

/**
 * Masks personal details before text leaves its own conversation (cross-chat style
 * examples, training datasets). Style survives; facts that could leak do not.
 */
final class Privacy
{
    private const RULES = [
        // URLs and emails first, so their digits are not split into phone numbers.
        '~\bhttps?://\S+|\bwww\.\S+~iu' => '[link]',
        '~[\w.+-]+@[\w-]+\.[\w.-]+~u' => '[email]',
        // IBAN-like and card-like long digit runs.
        '~\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]{4}){3,7}\b~' => '[iban]',
        '~(?<!\w)\+?\d[\d \-().]{7,}\d(?!\w)~u' => '[number]',
        // Street addresses (EN/PT): "Rua X 12", "12 Baker Street".
        '~\b(?:rua|avenida|av\.|travessa|largo|praça)\s+[\p{L} ]{2,40}\s*,?\s*\d+\w?\b~iu' => '[address]',
        '~\b\d+\w?\s+[\p{Lu}][\p{L}]+\s+(?:street|st\.|road|rd\.|avenue|ave\.|lane)\b~u' => '[address]',
    ];

    public static function mask(string $text): string
    {
        foreach (self::RULES as $re => $tag) {
            $text = preg_replace($re, $tag, $text) ?? $text;
        }
        return $text;
    }
}
