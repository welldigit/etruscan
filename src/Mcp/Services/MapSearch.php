<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Mcp\Services;

use WellDigit\Etruscan\Enums\IdentityFrontmatterKey;
use WellDigit\Etruscan\Payloads\ParsedNote;
use WellDigit\Etruscan\Utilities\EtruscanConfig;

#[\EtruscanNode('map-search')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('mcp')]
final readonly class MapSearch
{
    public const int RESULT_LIMIT = 10;

    /**
     * Ranks notes against the query: alias match first, then class/fqcn,
     * then axis values, then description text. A word counts in full where
     * it is a whole word, a little less as the start of one ("monitor" in
     * "monitors"), and a token for presence only inside another word, so
     * "ping" ranks the note about pings above the ones about shipping.
     * CamelCase class names split into words first.
     *
     * The query is split into words — hyphens, underscores, backslashes and
     * dots count as spaces, so "monitor create", "monitor-create" and
     * "Monitor\\Create" all ask the same thing — and every word must match
     * somewhere on a note for it to rank at all.
     *
     * @param  array<string, ParsedNote>  $notesByAlias
     * @return list<ParsedNote>
     */
    public function __invoke(array $notesByAlias, string $query): array
    {
        $phrase = $this->normalize($query);

        if ($phrase === '') {
            return [];
        }

        $tokens = explode(' ', $phrase);
        $markerKey = EtruscanConfig::markerKey();

        $scores = [];

        foreach ($notesByAlias as $alias => $parsedNote) {
            $score = $this->score(parsedNote: $parsedNote, tokens: $tokens, phrase: $phrase, alias: (string) $alias, markerKey: $markerKey);

            if ($score > 0) {
                $scores[$alias] = $score;
            }
        }

        arsort($scores);

        return array_map(
            static fn (string $alias): ParsedNote => $notesByAlias[$alias],
            array_slice(array_map(strval(...), array_keys($scores)), 0, self::RESULT_LIMIT),
        );
    }

    /**
     * @param  list<string>  $tokens
     */
    private function score(ParsedNote $parsedNote, array $tokens, string $phrase, string $alias, string $markerKey): int
    {
        $normalizedAlias = $this->normalize($alias);

        $identities = [];

        foreach ([IdentityFrontmatterKey::ClassShortName->value, IdentityFrontmatterKey::Fqcn->value] as $key) {
            $value = $parsedNote->frontmatter[$key] ?? null;

            if (is_string($value)) {
                $identities[] = $this->normalize($value);
            }
        }

        $axisValues = [];

        foreach ($parsedNote->frontmatter as $key => $value) {
            if (IdentityFrontmatterKey::isReserved($key) || $key === $markerKey) {
                continue;
            }

            foreach (is_array($value) ? $value : [$value] as $axisValue) {
                $axisValues[] = $this->normalize($axisValue);
            }
        }

        $description = $this->normalize($parsedNote->description);
        $manual = $this->normalize($parsedNote->manual);

        $score = $normalizedAlias === $phrase ? 100 : 0;

        foreach ($tokens as $token) {
            $tokenScore = $this->weigh($normalizedAlias, $token, 50);

            foreach ($identities as $identity) {
                $tokenScore += $this->weigh($identity, $token, 30);
            }

            foreach ($axisValues as $axisValue) {
                $tokenScore += $this->weigh($axisValue, $token, 20);
            }

            $tokenScore += $this->weigh($description, $token, 10);
            $tokenScore += $this->weigh($manual, $token, 5);

            if ($tokenScore === 0) {
                return 0;
            }

            $score += $tokenScore;
        }

        return $score;
    }

    /**
     * The weight a token earns in a normalized text: full for a whole word,
     * three fifths for the start of a word, one point anywhere else (enough
     * to be found, never enough to outrank a real word), nothing when absent.
     */
    private function weigh(string $text, string $token, int $weight): int
    {
        if (! str_contains($text, $token)) {
            return 0;
        }

        $quoted = preg_quote($token, '/');

        return match (true) {
            preg_match('/(?:^| )'.$quoted.'(?: |$)/', $text) === 1 => $weight,
            preg_match('/(?:^| )'.$quoted.'/', $text) === 1 => intdiv($weight * 3, 5),
            default => 1,
        };
    }

    private function normalize(string $text): string
    {
        $words = (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', $text);

        return trim((string) preg_replace('/[\s\-_\\\\\/.:]+/', ' ', strtolower($words)));
    }
}
