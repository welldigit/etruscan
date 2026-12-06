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
 * cost more tokens than allowed, descriptions are shortened first, then
 * landmark lines are left out per group, and the file says what was cut.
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
     * Description lengths tried in turn when the index is over budget, then
     * the number of landmark lines kept per group.
     */
    private const array DESCRIPTION_LIMITS = [80, 0];

    private const array LINES_PER_GROUP = [10, 5, 3, 1, 0];

    /**
     * @param  array<string, ParsedNote>  $notesByAlias
     * @param  list<ScannedClass>|null  $inventory  The Code Inventory from a scan, summarised at the top when given.
     * @param  int|null  $budget  Token cap; null reads the configured orientation budget, 0 or less means none.
     */
    public function __invoke(array $notesByAlias, string $axis, string $markerKey, ?array $inventory = null, ?int $budget = null): string
    {
        $overview = ($this->mapOverviewBuilder)($notesByAlias, $axis, $markerKey);
        $budget ??= EtruscanConfig::orientationBudget();

        $render = fn (int $limit, ?int $perGroup): string => $this->render($notesByAlias, $overview, $inventory, $limit, $perGroup, $budget);

        $digest = $render(NodeSummaryLine::DESCRIPTION_LIMIT, null);

        if ($budget <= 0 || $this->fits($digest, $budget)) {
            return $digest;
        }

        foreach (self::DESCRIPTION_LIMITS as $limit) {
            $digest = $render($limit, null);

            if ($this->fits($digest, $budget)) {
                return $digest;
            }
        }

        foreach (self::LINES_PER_GROUP as $perGroup) {
            $digest = $render(0, $perGroup);

            if ($this->fits($digest, $budget)) {
                return $digest;
            }
        }

        return $digest;
    }

    /**
     * @param  array<string, ParsedNote>  $notesByAlias
     * @param  array{axis: string, available: list<string>, groups: array<string, list<string>>}  $overview
     * @param  list<ScannedClass>|null  $inventory
     */
    private function render(array $notesByAlias, array $overview, ?array $inventory, int $limit, ?int $perGroup, int $budget): string
    {
        $lines = $this->header(count($notesByAlias), $overview['axis']);

        if ($limit < NodeSummaryLine::DESCRIPTION_LIMIT || $perGroup !== null) {
            $lines[] = '';
            $lines[] = sprintf(
                'Shortened to fit the %s-token orientation budget: %s. The map tools serve the rest.',
                number_format($budget),
                $perGroup === null
                    ? ($limit === 0 ? 'descriptions left out' : 'descriptions clipped to '.$limit.' characters')
                    : sprintf('descriptions left out, at most %d landmark(s) per group', $perGroup),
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

            if (count($shown) < count($aliases)) {
                $lines[] = sprintf('- … %d more; call map-overview for the full group', count($aliases) - count($shown));
            }
        }

        return implode("\n", $lines)."\n";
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
