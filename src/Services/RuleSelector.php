<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use WellDigit\Etruscan\Utilities\FqcnPattern;

/**
 * Which inventory items a rule speaks about, written as a small map in the
 * rule's frontmatter: `{ kind: controller }`, `{ domain: [billing, payments] }`,
 * `{ class: App\Legacy\** }`. Every key must match; a list matches any of its
 * values. `class` takes FQCN globs, `kind` the item's kind, and any other key
 * names an axis.
 *
 * @phpstan-type Selector array<string, list<string>>
 */
#[\EtruscanNode('rule-selector')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('knowledge')]
final class RuleSelector
{
    /**
     * @return Selector|null Null when the value is not a non-empty map of strings or string lists.
     */
    public static function parse(mixed $value): ?array
    {
        if (! is_array($value) || $value === [] || array_is_list($value)) {
            return null;
        }

        $selector = [];

        foreach ($value as $key => $values) {
            $list = is_string($values) ? [$values] : (is_array($values) && array_is_list($values) ? $values : null);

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
     * @param  array<string, list<string>>  $axes
     */
    public static function matches(array $selector, string $fqcn, string $kind, array $axes): bool
    {
        foreach ($selector as $key => $wanted) {
            $matched = match ($key) {
                'class' => array_any($wanted, static fn (string $pattern): bool => FqcnPattern::matches($pattern, $fqcn)),
                'kind' => in_array(strtolower($kind), array_map(strtolower(...), $wanted), true),
                default => array_intersect(array_map(strtolower(...), $axes[$key] ?? []), array_map(strtolower(...), $wanted)) !== [],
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
