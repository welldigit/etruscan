<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use WellDigit\Etruscan\Payloads\ReviewItem;
use WellDigit\Etruscan\Payloads\ScannedClass;

/**
 * The knowledge that waits for a person, in one list: entries an agent
 * drafted and nobody approved, entries whose code moved since a person
 * checked them, and entries naming code that is gone. Knowledge is only as
 * trustworthy as the people who review it, so the review has to be one
 * command away, not a search through check output.
 *
 * Broken entries come first, then drifted, then unapproved: the first two
 * mean words may already be wrong, the last only that nobody vouched yet.
 */
#[\EtruscanNode('knowledge-review-queue')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('knowledge')]
final readonly class KnowledgeReviewQueue
{
    public function __construct(private KnowledgeBase $knowledgeBase) {}

    /**
     * @param  list<ScannedClass>  $scannedClasses
     * @param  list<string>|null  $changedPaths  When given, only entries whose own file or whose code is in this list.
     * @return list<ReviewItem>
     */
    public function __invoke(array $scannedClasses, ?array $changedPaths = null): array
    {
        $resolver = ItemResolver::fromScan($scannedClasses);
        $changed = $changedPaths === null ? null : array_flip(array_map($this->real(...), $changedPaths));
        $items = [];

        foreach (($this->knowledgeBase)() as $entry) {
            $assessment = KnowledgeFreshness::assess($entry, $resolver);
            $reasons = array_values(array_filter([
                ! $entry->provenance->trusted() ? ReviewItem::UNAPPROVED : null,
                $assessment['drifted'] !== [] ? ReviewItem::DRIFTED : null,
                $assessment['broken'] !== [] ? ReviewItem::BROKEN : null,
                $assessment['unstamped'] !== [] ? ReviewItem::UNSTAMPED : null,
            ]));

            if ($reasons === []) {
                continue;
            }

            if ($changed !== null) {
                $touched = isset($changed[$this->real($entry->path)]);

                foreach ($entry->about as $reference) {
                    $source = $this->source($resolver, $reference);
                    $touched = $touched || ($source !== null && isset($changed[$this->real($source)]));
                }

                if (! $touched) {
                    continue;
                }
            }

            $drifted = [];

            foreach ($assessment['drifted'] as $reference) {
                $drifted[$reference] = $this->source($resolver, $reference) ?? '';
            }

            $items[] = new ReviewItem(
                entry: $entry,
                reasons: $reasons,
                status: $assessment['status'],
                drifted: $drifted,
                broken: $assessment['broken'],
                unstamped: $assessment['unstamped'],
            );
        }

        usort($items, static fn (ReviewItem $first, ReviewItem $second): int => [self::rank($first), $first->entry->id] <=> [self::rank($second), $second->entry->id]);

        return $items;
    }

    private static function rank(ReviewItem $item): int
    {
        return match (true) {
            $item->has(ReviewItem::BROKEN) => 0,
            $item->has(ReviewItem::DRIFTED) => 1,
            $item->has(ReviewItem::UNAPPROVED) => 2,
            default => 3,
        };
    }

    private function source(ItemResolver $resolver, string $reference): ?string
    {
        $source = $resolver->resolve($reference)['source'] ?? null;

        if (! is_string($source) || $source === '') {
            return null;
        }

        return str_starts_with($source, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $source) === 1 ? $source : base_path($source);
    }

    private function real(string $path): string
    {
        return realpath($path) ?: $path;
    }
}
