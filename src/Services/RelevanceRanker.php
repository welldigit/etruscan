<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use WellDigit\Etruscan\Payloads\SearchQuery;

/**
 * Ranks documents against a query of any length, from one word to the title
 * of a task. A document needs one of the words, not all of them: the ones
 * matching every word come first, then the rest by how much of the query they
 * answer, where a word few documents have counts for more than one that is
 * everywhere ("subscriber" over "create").
 *
 * Shared by the notes, the inventory and the knowledge, so the three lists in
 * one search answer cannot disagree about what the query means.
 */
#[\EtruscanNode('relevance-ranker')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('mcp')]
final readonly class RelevanceRanker
{
    /**
     * A partial match scoring under this share of the best one is left out:
     * it shares a common word with the query and costs the reader a line.
     */
    private const float RELEVANCE_FLOOR = 0.25;

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, list<array{string, int}>>  $documents  Per document, its texts and what a whole-word match in each is worth.
     * @return list<TKey> Best first.
     */
    public function __invoke(array $documents, SearchQuery $query, int $limit): array
    {
        if ($query->terms === [] || $limit <= 0) {
            return [];
        }

        $weights = [];
        $frequency = [];

        foreach ($documents as $key => $fields) {
            $fields = array_map(static fn (array $field): array => [SearchQuery::normalize($field[0]), $field[1]], $fields);

            foreach ($query->terms as $word => $stem) {
                $weight = 0;

                foreach ($fields as [$text, $worth]) {
                    $weight += $this->weigh($text, (string) $word, $stem, $worth);
                }

                if ($weight > 0) {
                    $weights[$key][$word] = $weight;
                    $frequency[$word] = ($frequency[$word] ?? 0) + 1;
                }
            }
        }

        $scores = [];

        foreach ($weights as $key => $byWord) {
            // One point per match means every hit was buried inside another
            // word. That is worth finding when the whole query matches, and
            // noise when it is one word of a sentence.
            $complete = count($byWord) === count($query->terms);

            if (! $complete && max($byWord) <= count($documents[$key])) {
                continue;
            }

            $score = 0.0;

            foreach ($byWord as $word => $weight) {
                $score += $weight * log(1 + count($documents) / $frequency[$word]);
            }

            $scores[$key] = [$complete, $score * count($byWord) / count($query->terms)];
        }

        $floor = self::RELEVANCE_FLOOR * max([0.0, ...array_column($scores, 1)]);
        $scores = array_filter($scores, static fn (array $score): bool => $score[0] || $score[1] >= $floor);

        // Stable, so equal scores keep the order the documents came in.
        uasort($scores, static fn (array $first, array $second): int => $second <=> $first);

        return array_slice(array_keys($scores), 0, $limit);
    }

    /**
     * The weight a word earns in a normalized text: full for the whole word
     * (or its stem), three fifths for the start of a word, one point anywhere
     * else (enough to be found, never enough to outrank a real word), nothing
     * when absent.
     */
    private function weigh(string $text, string $word, string $stem, int $worth): int
    {
        if (! str_contains($text, $stem)) {
            return 0;
        }

        $padded = ' '.$text.' ';

        return match (true) {
            str_contains($padded, ' '.$word.' '), str_contains($padded, ' '.$stem.' ') => $worth,
            str_contains($padded, ' '.$stem) => intdiv($worth * 3, 5),
            default => 1,
        };
    }
}
