<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Utilities;

/**
 * Clips text to a character budget, never through a multibyte character: a
 * byte-based cut through an em dash leaves invalid UTF-8. The ellipsis is
 * spent from inside the budget.
 */
final class TextClipper
{
    public const string ELLIPSIS = '...';

    /**
     * Hard clip to $limit characters, ellipsis included.
     */
    public static function clip(string $text, int $limit): string
    {
        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        $keep = $limit - mb_strlen(self::ELLIPSIS);

        return $keep < 1
            ? mb_substr($text, 0, max($limit, 0))
            : mb_substr($text, 0, $keep).self::ELLIPSIS;
    }
}
