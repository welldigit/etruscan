<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Utilities;

/**
 * A class-name glob: `*` matches within one namespace segment, `**` across
 * segments. `App\Domain\Billing\**` takes everything under Billing;
 * `**\Actions\*` takes the direct children of any Actions namespace.
 * Matching ignores case, as PHP does for class names.
 */
#[\EtruscanNode('fqcn-pattern')]
#[\EtruscanLayer('utility')]
#[\EtruscanContext('inventory')]
final class FqcnPattern
{
    /** @var array<string, string> */
    private static array $compiled = [];

    public static function matches(string $pattern, string $fqcn): bool
    {
        return preg_match(self::compile($pattern), ltrim($fqcn, '\\')) === 1;
    }

    /**
     * How specific a pattern is: its literal characters. When several rules
     * match one class, the most specific one has the last word.
     */
    public static function specificity(string $pattern): int
    {
        return strlen(str_replace('*', '', $pattern));
    }

    private static function compile(string $pattern): string
    {
        return self::$compiled[$pattern] ??= '/^'.implode('', array_map(
            static fn (string $part): string => match ($part) {
                '**' => '.*',
                '*' => '[^\\\\]*',
                default => preg_quote($part, '/'),
            },
            preg_split('/(\*\*|\*)/', ltrim($pattern, '\\'), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [],
        )).'$/i';
    }
}
