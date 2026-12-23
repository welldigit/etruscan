<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use WellDigit\Etruscan\Mcp\Services\MapOverviewBuilder;
use WellDigit\Etruscan\Payloads\ParsedNote;
use WellDigit\Etruscan\Payloads\ScannedClass;
use WellDigit\Etruscan\Utilities\EtruscanConfig;
use WellDigit\Etruscan\Utilities\NodeSummaryLine;
use WellDigit\Etruscan\Utilities\TokenEstimator;

/**
 * Renders the whole map as one compact markdown index, meant to be imported
 * into CLAUDE.md so it loads at session start.
 *
 * The vault's notes are served a few at a time through the map tools, which is
 * right for detail and wrong for orientation: a tool result arrives at the end
 * of the conversation, costs a round trip, and only exists if the agent thought
 * to ask. The index is small, changes only when the code does, and is the same
 * for every task — the shape a cached prefix is built for. So it is emitted
 * once and read for free thereafter.
 *
 * The index is capped by the orientation budget: when the full listing would
 * cost more tokens than allowed, descriptions are shortened first; then each
 * group keeps full lines for its most-referenced landmarks only and names
 * the next ones by alias, and the file says what was cut.
 *
 * Deliberately deterministic: no timestamp, no counts that move on their own.
 * Re-exporting an unchanged map must produce a byte-identical file, or every
 * export dirties a diff and invalidates the prefix cache it exists to fill.
 */
#[\EtruscanNode('map-digest-renderer')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('export')]
final readonly class MapDigestRenderer
{
    public function __construct(
        private MapOverviewBuilder $mapOverviewBuilder,
    ) {}

    /**
     * Description lengths tried in turn when the index is over budget.
     */
    private const array DESCRIPTION_LIMITS = [80, 0];

    /**
     * Past that, each group lists its most important landmarks on full lines
     * and names the next ones on one line, by alias only. Each step is
     * [full lines per group, description length, aliases named per group
     * (null for all the rest)], tried in order until one fits. A few full
     * lines are kept as long as possible, since the file path is what gets
     * an agent to the code; beyond them breadth wins, because an alias is
     * the key every map tool takes and costs a few tokens.
     */
    private const array RANKED_STEPS = [
        [10, 80, null], [5, 80, null], [5, 0, null], [3, 0, null],
        [3, 80, 40], [3, 0, 40], [2, 0, 40],
        [3, 0, 25], [2, 0, 25], [1, 0, 25],
        [2, 0, 15], [1, 0, 15], [1, 0, 10], [1, 0, 5],
        [0, 0, 10], [0, 0, 5], [0, 0, 0],
    ];

    /**
     * How much a human description adds to a landmark's importance, counted
     * like that many classes referencing it.
     */
    private const int DESCRIBED_WEIGHT = 5;

    /**
     * @param  array<string, ParsedNote>  $notesByAlias
     * @param  list<ScannedClass>|null  $inventory  The Code Inventory from a scan, summarised at the top when given.
     * @param  int|null  $budget  Token cap; null reads the configured orientation budget, 0 or less means none.
     */
    public function __invoke(array $notesByAlias, string $axis, string $markerKey, ?array $inventory = null, ?int $budget = null): string
    {
        $overview = ($this->mapOverviewBuilder)($notesByAlias, $axis, $markerKey);
        $budget ??= EtruscanConfig::orientationBudget();

        $render = fn (int $limit): string => $this->render($notesByAlias, $overview, $inventory, $limit, null, null, $budget);

        $digest = $render(NodeSummaryLine::DESCRIPTION_LIMIT);

        if ($budget <= 0 || $this->fits($digest, $budget)) {
            return $digest;
        }

        foreach (self::DESCRIPTION_LIMITS as $limit) {
            $digest = $render($limit);

            if ($this->fits($digest, $budget)) {
                return $digest;
            }
        }

        $ranked = $overview;
        $ranked['groups'] = array_map(fn (array $aliases): array => $this->ranked($aliases, $notesByAlias), $overview['groups']);

        foreach (self::RANKED_STEPS as [$perGroup, $limit, $named]) {
            $digest = $this->render($notesByAlias, $ranked, $inventory, $limit, $perGroup, $named, $budget);

            if ($this->fits($digest, $budget)) {
                return $digest;
            }
        }

        return $digest;
    }

    /**
     * A group's aliases, most important first: the landmarks the most
     * classes reference, with a human description counting extra, then by
     * alias so the order never moves on its own.
     *
     * @param  list<string>  $aliases
     * @param  array<string, ParsedNote>  $notesByAlias
     * @return list<string>
     */
    private function ranked(array $aliases, array $notesByAlias): array
    {
        $score = static fn (string $alias): int => count($notesByAlias[$alias]->referencedBy)
            + (trim($notesByAlias[$alias]->description) === '' ? 0 : self::DESCRIBED_WEIGHT);

        usort($aliases, static fn (string $first, string $second): int => [$score($second), $first] <=> [$score($first), $second]);

        return $aliases;
    }

    /**
     * @param  array<string, ParsedNote>  $notesByAlias
     * @param  array{axis: string, available: list<string>, groups: array<string, list<string>>}  $overview
     * @param  list<ScannedClass>|null  $inventory
     * @param  int|null  $perGroup  Full lines per group, or null for every landmark.
     * @param  int|null  $named  Further landmarks per group named by alias, or null for all the rest.
     */
    private function render(array $notesByAlias, array $overview, ?array $inventory, int $limit, ?int $perGroup, ?int $named, int $budget): string
    {
        $lines = $this->header(count($notesByAlias), $overview['axis']);

        if ($limit < NodeSummaryLine::DESCRIPTION_LIMIT || $perGroup !== null) {
            $lines[] = '';
            $lines[] = sprintf(
                'Shortened to fit the %s-token orientation budget: %s. The map tools serve the rest.',
                number_format($budget),
                $perGroup === null
                    ? ($limit === 0 ? 'descriptions left out' : 'descriptions clipped to '.$limit.' characters')
                    : $this->rankedSummary($limit, $perGroup, $named),
            );
        }

        if ($inventory !== null && $inventory !== []) {
            $lines = [...$lines, '', ...$this->inventorySummary($inventory)];
        }

        foreach ($overview['groups'] as $value => $aliases) {
            $lines[] = '';
            $lines[] = '## '.$value;
            $lines[] = '';

            $shown = $perGroup === null ? $aliases : array_slice($aliases, 0, $perGroup);

            foreach ($shown as $alias) {
                $lines[] = NodeSummaryLine::render($notesByAlias[$alias], $limit);
            }

            $rest = array_slice($aliases, count($shown));
            $namedAliases = $named === null ? $rest : array_slice($rest, 0, $named);

            if ($namedAliases !== []) {
                $lines[] = '- also: '.implode(', ', $namedAliases);
            }

            $left = count($rest) - count($namedAliases);

            if ($left > 0) {
                $lines[] = sprintf('- … %d more; call map-overview for the full group', $left);
            }
        }

        return implode("\n", $lines)."\n";
    }

    private function rankedSummary(int $limit, int $perGroup, ?int $named): string
    {
        $names = match ($named) {
            null => 'names the rest',
            0 => null,
            default => sprintf('names up to %d more', $named),
        };

        if ($perGroup === 0) {
            return match ($named) {
                0 => 'landmarks left out, counts per group only',
                null => 'each group names its landmarks by alias, most-referenced first',
                default => sprintf('each group names up to %d landmarks by alias, most-referenced first', $named),
            };
        }

        return implode(', ', array_filter([
            $limit === 0 ? 'descriptions left out' : 'descriptions clipped to '.$limit.' characters',
            sprintf('each group lists its %d most-referenced landmark(s)', $perGroup),
            $names === null ? null : 'then '.$names.' by alias',
        ]));
    }

    /**
     * Counts only, so the summary stays a few lines however large the codebase:
     * what kinds of thing exist, and how they split across domains.
     *
     * @param  list<ScannedClass>  $inventory
     * @return list<string>
     */
    private function inventorySummary(array $inventory): array
    {
        $kinds = [];
        $domains = [];

        foreach ($inventory as $item) {
            $kinds[$item->kind] = ($kinds[$item->kind] ?? 0) + 1;

            foreach ($item->axes['domain'] ?? [] as $domain) {
                $domains[$domain] = ($domains[$domain] ?? 0) + 1;
            }
        }

        $lines = [
            '## Inventory',
            '',
            sprintf('%d items. Kinds: %s.', count($inventory), $this->counts($kinds)),
        ];

        if ($domains !== []) {
            $lines[] = sprintf('Domains: %s.', $this->counts($domains));
        }

        return $lines;
    }

    /**
     * @param  array<string, int>  $counts
     */
    private function counts(array $counts): string
    {
        uksort($counts, static fn (string $first, string $second): int => [$counts[$second], $first] <=> [$counts[$first], $second]);

        return implode(', ', array_map(
            static fn (string $name, int $count): string => $name.' '.$count,
            array_keys($counts),
            array_values($counts),
        ));
    }

    private function fits(string $digest, int $budget): bool
    {
        return TokenEstimator::estimate(strlen($digest)) <= $budget;
    }

    /**
     * @return list<string>
     */
    private function header(int $nodes, string $axis): array
    {
        return [
            '# Codebase map',
            '',
            sprintf('%d nodes, grouped by [%s]. One line each: the alias, the file it lives in, and', $nodes, $axis),
            'what it is for.',
            '',
            'This is an index of the code, not a substitute for it — use it to decide which files',
            'to open, then open them. For a node\'s full description, its dependencies in both',
            'directions and any human notes, read its note in the vault or call the lookup-node map',
            'tool. On anything checkable — what is validated, authorized or guarded — the source is',
            'the authority.',
            '',
            'Generated by Etruscan; do not hand-edit. Refresh with `php artisan etruscan:export`',
            'after `php artisan etruscan:generate`.',
        ];
    }
}
