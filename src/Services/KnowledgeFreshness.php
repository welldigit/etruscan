<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use WellDigit\Etruscan\Payloads\KnowledgeEntry;

/**
 * Whether the words in a knowledge entry still describe the code they are
 * about. Each `about` item carries a witness — the item's hash when a person
 * last checked the words — and a differing hash means the code moved since.
 *
 * - current: every item resolves and matches its witness
 * - drifted: at least one item changed since its witness was stamped
 * - unstamped: an item has no witness yet, or its witness was stamped under
 *   another hashing (strict switched on or off, or an older surface hash);
 *   etruscan:generate stamps it
 * - broken: an item no longer exists (often a rename)
 * - unbound: the entry names no items at all
 *
 * @phpstan-type Assessment array{status: string, broken: list<string>, drifted: list<string>, unstamped: list<string>}
 */
#[\EtruscanNode('knowledge-freshness')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('knowledge')]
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

        foreach ($entry->about as $reference) {
            $hash = $resolver->hash($reference, $entry->strict);

            if ($hash === null) {
                $broken[] = $reference;
            } elseif (! isset($entry->witness[$reference]) || $resolver->restampable($reference, $entry->strict, $entry->witness[$reference])) {
                $unstamped[] = $reference;
            } elseif ($entry->witness[$reference] !== $hash) {
                $drifted[] = $reference;
            }
        }

        $status = match (true) {
            $entry->about === [] => 'unbound',
            $broken !== [] => 'broken',
            $drifted !== [] => 'drifted',
            $unstamped !== [] => 'unstamped',
            default => 'current',
        };

        return ['status' => $status, 'broken' => $broken, 'drifted' => $drifted, 'unstamped' => $unstamped];
    }

    /**
     * The one line every served entry ends with, so an agent knows how far
     * to trust the words before repeating them.
     */
    public static function trustLine(KnowledgeEntry $entry, string $status): string
    {
        $advice = match (true) {
            ! $entry->provenance->trusted() => 'drafted by an agent and not yet approved by a person: verify in source before relying on it',
            $status === 'drifted' => 'the code it describes changed since a person last checked it: verify in source',
            $status === 'broken' => 'it names code that no longer exists: verify in source',
            $status === 'current' && ! $entry->strict => 'human knowledge about intent; current covers signatures and constants, not method bodies: on anything checkable the source is the authority',
            default => 'human knowledge about intent; on anything checkable the source is the authority',
        };

        return sprintf('Trust: %s · %s · %s — %s.', $entry->id, $entry->provenance->value, $status, $advice);
    }
}
