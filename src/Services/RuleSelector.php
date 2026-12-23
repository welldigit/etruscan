<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use WellDigit\Etruscan\Utilities\FqcnPattern;

/**
 * Which classes a rule speaks about, written as a small map in the rule's
 * frontmatter: `{ kind: controller }`, `{ class: App\Legacy\** }`. Every key
 * must match; a list matches any of its values. `class` takes FQCN globs and
 * `kind` what the class is in Laravel; there are no other keys.
 *
 * @phpstan-type Selector array<string, list<string>>
 */
final class RuleSelector
{
    private const array KEYS = ['class', 'kind'];

    /**
     * @return Selector|null Null when the value is not a non-empty map of strings or string lists, or has a key other than class and kind.
     */
    public static function parse(mixed $value): ?array
    {
        if (! is_array($value) || $value === [] || array_is_list($value)) {
            return null;
        }

        $selector = [];

        foreach ($value as $key => $values) {
            $list = is_string($values) ? [$values] : (is_array($values) && array_is_list($values) ? $values : null);

            if (! in_array(strtolower((string) $key), self::KEYS, true)) {
                return null;
            }

            if ($list === null || $list === [] || array_filter($list, is_string(...)) !== $list) {
                return null;
            }

            // Brackets or a trailing comma left in a value mean the YAML was
            // not read as written; matching on it would silently match nothing.
            foreach ($list as $item) {
                if (preg_match('/[\[\]{}]|,\s*$/', $item) === 1) {
                    return null;
                }
            }

            /** @var list<string> $list */
            $selector[strtolower((string) $key)] = $list;
        }

        return $selector;
    }

    /**
     * @param  Selector  $selector
     */
    public static function matches(array $selector, string $fqcn, string $kind): bool
    {
        foreach ($selector as $key => $wanted) {
            $matched = match ($key) {
                'class' => array_any($wanted, static fn (string $pattern): bool => FqcnPattern::matches($pattern, $fqcn)),
                default => in_array(strtolower($kind), array_map(strtolower(...), $wanted), true),
            };

            if (! $matched) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  Selector  $selector
     */
    public static function describe(array $selector): string
    {
        return implode(', ', array_map(
            static fn (string $key, array $values): string => $key.' '.implode('|', $values),
            array_keys($selector),
            $selector,
        ));
    }
}
