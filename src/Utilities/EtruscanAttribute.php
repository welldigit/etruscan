<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Utilities;

use WellDigit\Etruscan\Attributes\EtruscanSpec;

/**
 * Tells Etruscan's attributes apart by name, without loading them. One is
 * left in 2.0: `#[\EtruscanSpec]`, which links code to its page. Any other
 * `Etruscan…` attribute marked the class for the 1.x map.
 */
final class EtruscanAttribute
{
    public const string LINK = 'EtruscanSpec';

    public static function isEtruscan(string $name): bool
    {
        return preg_match('/^Etruscan[A-Z]/', self::shortName($name)) === 1;
    }

    public static function isMapAttribute(string $name): bool
    {
        return self::isEtruscan($name) && strcasecmp(self::shortName($name), self::LINK) !== 0;
    }

    /**
     * A link attribute that resolves to neither of the two that exist, the
     * global one and its namespaced twin.
     */
    public static function isUnresolvedLink(string $fqcn): bool
    {
        $fqcn = ltrim($fqcn, '\\');

        return strcasecmp(self::shortName($fqcn), self::LINK) === 0
            && strcasecmp($fqcn, self::LINK) !== 0
            && strcasecmp($fqcn, EtruscanSpec::class) !== 0;
    }

    private static function shortName(string $name): string
    {
        $position = strrpos($name, '\\');

        return $position === false ? $name : substr($name, $position + 1);
    }
}
