<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Mcp\Services;

use WellDigit\Etruscan\Services\HistoryIndex;
use WellDigit\Etruscan\Services\InventoryIndex;
use WellDigit\Etruscan\Services\ItemResolver;
use WellDigit\Etruscan\Services\TestTraceIndex;
use WellDigit\Etruscan\Utilities\EtruscanConfig;

/**
 * The evidence lines on an item card: which tests touch the class and how
 * the code has moved. Each line appears only when its report exists, so a
 * project that never produces one pays nothing for it.
 */
#[\EtruscanNode('evidence-lens')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('mcp')]
#[\EtruscanContext('evidence')]
final readonly class EvidenceLens
{
    /** Test files named inline; the count covers the rest. */
    public const int TEST_LIMIT = 3;

    public function __construct(
        private InventoryIndex $inventoryIndex,
        private TestTraceIndex $testTraceIndex,
        private HistoryIndex $historyIndex,
    ) {}

    /**
     * @param  list<string>  $references  Every name of the item: alias, id, FQCN.
     * @return list<string>
     */
    public function lines(array $references): array
    {
        $vaultPath = EtruscanConfig::vaultPath();
        $resolver = ItemResolver::fromInventory($this->inventoryIndex->read($vaultPath));
        $item = null;

        foreach ($references as $reference) {
            $item ??= $resolver->resolve($reference);
        }

        if ($item === null) {
            return [];
        }

        $lines = [];
        $traces = $this->testTraceIndex->read($vaultPath);

        if ($traces !== null) {
            $trace = $traces['items'][$item['id']] ?? ['tests' => [], 'direct' => [], 'routed' => [], 'executed' => [], 'coverage' => null];
            $direct = [...$trace['direct'], ...array_map(static fn (string $file): string => $file.' (by route)', $trace['routed'])];
            $mentions = array_values(array_diff($trace['tests'], $trace['direct'], $trace['routed'], $trace['executed']));
            $line = match (true) {
                $direct !== [] && $mentions === [] => sprintf('tests: %s', $this->listed($direct)),
                $direct !== [] => sprintf('tests: %s · also named by %d other test file(s)', $this->listed($direct), count($mentions)),
                $mentions !== [] => sprintf('tests: no dedicated test; named by %d test file(s) (%s)', count($mentions), $this->listed($mentions)),
                $trace['executed'] !== [] => 'tests: no test file mirrors, names or routes to it',
                default => 'tests: no test file mirrors or names it',
            };

            if ($trace['executed'] !== []) {
                $line .= sprintf(' · executed by %d test file(s) (%s)', count($trace['executed']), $this->listed($trace['executed']));
            }

            if ($trace['coverage'] !== null) {
                $line .= sprintf(' · line coverage %s%%', $trace['coverage']);
            }

            $lines[] = $line;
        }

        $history = $this->historyIndex->read($vaultPath);

        if ($history !== null) {
            $change = $history['items'][$item['id']] ?? null;
            $thin = HistoryIndex::thinness($history);
            $label = $thin === [] ? 'history' : sprintf('history (thin: %s; counts mostly show what is new, co-change still holds)', implode(', ', $thin));

            if ($change === null) {
                $lines[] = sprintf('%s: unchanged in the last %d commit(s)', $label, $history['commits']);
            } else {
                $line = sprintf(
                    '%s: %d edit(s) in the last %d commit(s)%s, last on %s%s',
                    $label,
                    $change['edits'],
                    $history['commits'],
                    $change['created'] ? ', created in them' : '',
                    $change['last'],
                    $history['authors'] < HistoryIndex::THIN_AUTHORS ? '' : sprintf(', by %d author(s)', $change['authors']),
                );

                if ($change['partners'] !== []) {
                    $line .= ' · usually changes with: '.implode(', ', array_map(
                        static fn (string $id, int $count): string => sprintf('%s (%d)', $id, $count),
                        array_keys($change['partners']),
                        $change['partners'],
                    ));
                }

                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * @param  list<string>  $files
     */
    private function listed(array $files): string
    {
        return implode(', ', array_slice($files, 0, self::TEST_LIMIT)).(count($files) > self::TEST_LIMIT ? sprintf(', … %d more', count($files) - self::TEST_LIMIT) : '');
    }
}
