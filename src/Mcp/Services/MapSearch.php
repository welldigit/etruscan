<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Mcp\Services;

use WellDigit\Etruscan\Enums\IdentityFrontmatterKey;
use WellDigit\Etruscan\Payloads\ParsedNote;
use WellDigit\Etruscan\Payloads\SearchQuery;
use WellDigit\Etruscan\Services\RelevanceRanker;
use WellDigit\Etruscan\Utilities\EtruscanConfig;

#[\EtruscanNode('map-search')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('mcp')]
final readonly class MapSearch
{
    public const int RESULT_LIMIT = 10;

    public function __construct(private RelevanceRanker $relevanceRanker) {}

    /**
     * Ranks notes against the query: an exact alias first, then the alias,
     * class/fqcn, axis values, description and human notes in falling worth.
     * How words match and add up is RelevanceRanker's: a whole sentence is a
     * fine query, and a note needs one of its words, not all of them.
     *
     * @param  array<string, ParsedNote>  $notesByAlias
     * @return list<ParsedNote>
     */
    public function __invoke(array $notesByAlias, string $query): array
    {
        $searchQuery = SearchQuery::parse($query);
        $markerKey = EtruscanConfig::markerKey();
        $documents = [];
        $exact = [];

        foreach ($notesByAlias as $alias => $parsedNote) {
            $documents[$alias] = $this->fields((string) $alias, $parsedNote, $markerKey);

            if ($searchQuery->phrase !== '' && SearchQuery::normalize((string) $alias) === $searchQuery->phrase) {
                $exact[] = $alias;
            }
        }

        $ranked = ($this->relevanceRanker)($documents, $searchQuery, self::RESULT_LIMIT);

        return array_map(
            static fn (int|string $alias): ParsedNote => $notesByAlias[$alias],
            array_slice(array_values(array_unique([...$exact, ...$ranked])), 0, self::RESULT_LIMIT),
        );
    }

    /**
     * @return list<array{string, int}>
     */
    private function fields(string $alias, ParsedNote $parsedNote, string $markerKey): array
    {
        $fields = [[$alias, 50], [$parsedNote->description, 10], [$parsedNote->manual, 5]];

        foreach ($parsedNote->frontmatter as $key => $value) {
            if (in_array($key, [IdentityFrontmatterKey::ClassShortName->value, IdentityFrontmatterKey::Fqcn->value], true)) {
                if (is_string($value)) {
                    $fields[] = [$value, 30];
                }

                continue;
            }

            if (IdentityFrontmatterKey::isReserved($key) || $key === $markerKey) {
                continue;
            }

            foreach (is_array($value) ? $value : [$value] as $axisValue) {
                $fields[] = [$axisValue, 20];
            }
        }

        return $fields;
    }
}
