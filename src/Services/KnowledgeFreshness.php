<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use WellDigit\Etruscan\Payloads\KnowledgeEntry;

/**
 * Whether the words in a knowledge entry still describe the code they are
 * about. Each linked item (see ItemResolver::links) carries a witness — the
 * item's hash when a person last checked the words — and a differing hash
 * means the code moved since.
 *
 * - current: every item resolves and matches its witness
 * - drifted: at least one item changed since its witness was stamped, or is
 *   gone: witnessed once, but renamed or deleted since and no longer linked
 * - unstamped: an item has no witness yet, or its witness was stamped under
 *   another hashing (strict switched on or off, or an earlier version);
 *   etruscan:verify --unstamped stamps it
 * - broken: an item no longer exists (often a rename)
 * - unbound: the entry is linked to no code at all
 *
 * @phpstan-type Assessment array{status: string, broken: list<string>, drifted: list<string>, gone: list<string>, unstamped: list<string>}
 */
final readonly class KnowledgeFreshness
{
    /**
     * @return Assessment
     */
    public static function assess(KnowledgeEntry $entry, ItemResolver $resolver): array
    {
        $broken = [];
        $drifted = [];
        $unstamped = [];

        $links = $resolver->links($entry);

        foreach ($links as $reference) {
            $hash = $resolver->hash($reference, $entry->strict);

            if ($hash === null) {
                $broken[] = $reference;
            } elseif (! isset($entry->witness[$reference]) || $resolver->restampable($reference, $entry->strict, $entry->witness[$reference])) {
                $unstamped[] = $reference;
            } elseif ($entry->witness[$reference] !== $hash) {
                $drifted[] = $reference;
            }
        }

        // A class linked by its attribute takes the link along when it is
        // deleted or renamed; its witness is what still remembers it.
        $gone = array_values(array_filter(
            array_map(strval(...), array_keys($entry->witness)),
            static fn (string $reference): bool => ! in_array($reference, $links, true) && $resolver->resolve($reference) === null,
        ));

        $status = match (true) {
            $links === [] && $gone === [] => 'unbound',
            $broken !== [] => 'broken',
            $drifted !== [], $gone !== [] => 'drifted',
            $unstamped !== [] => 'unstamped',
            default => 'current',
        };

        return ['status' => $status, 'broken' => $broken, 'drifted' => $drifted, 'gone' => $gone, 'unstamped' => $unstamped];
    }
}
