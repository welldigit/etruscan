<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use WellDigit\Etruscan\Services\HistoryIndex;
use WellDigit\Etruscan\Services\InventoryIndex;
use WellDigit\Etruscan\Services\ItemResolver;
use WellDigit\Etruscan\Services\KnowledgeBase;
use WellDigit\Etruscan\Services\TestTraceIndex;
use WellDigit\Etruscan\Utilities\EtruscanConfig;

/**
 * Where the next sentence of knowledge or the next test pays off most: the
 * items that change most often, beside how many tests name them, their
 * coverage and how much knowledge is bound to them.
 */
#[Description('List the most-changed classes with their tests, coverage and knowledge, to show where to write the next spec or test')]
#[Signature('etruscan:hotspots {--limit=10 : How many items to list}')]
#[\EtruscanNode('etruscan-hotspots')]
#[\EtruscanLayer('command')]
#[\EtruscanContext('evidence')]
#[\EtruscanContext('cli')]
final class EtruscanHotspotsCommand extends Command
{
    public function handle(
        InventoryIndex $inventoryIndex,
        TestTraceIndex $testTraceIndex,
        HistoryIndex $historyIndex,
        KnowledgeBase $knowledgeBase,
    ): int {
        $vaultPath = EtruscanConfig::vaultPath();
        $history = $historyIndex->read($vaultPath);

        if ($history === null) {
            $this->warn('No history yet: run php artisan etruscan:generate inside a git repository (set history_commits or ETRUSCAN_HISTORY_COMMITS above 0, e.g. 500).');

            return self::SUCCESS;
        }

        $limitOption = $this->option('limit');
        $limit = is_numeric($limitOption) ? max((int) $limitOption, 1) : 10;

        $resolver = ItemResolver::fromInventory($inventoryIndex->read($vaultPath));
        $knowledge = [];

        foreach ($knowledgeBase() as $entry) {
            foreach ($entry->about as $reference) {
                $item = $resolver->resolve($reference);

                if ($item !== null) {
                    $knowledge[$item['id']] = ($knowledge[$item['id']] ?? 0) + 1;
                }
            }
        }

        $items = $history['items'];
        uksort($items, static fn (string $a, string $b): int => [$items[$b]['edits'], $items[$b]['changes'], $a] <=> [$items[$a]['edits'], $items[$a]['changes'], $b]);

        $traces = $testTraceIndex->read($vaultPath)['items'] ?? [];
        $rows = [];

        foreach (array_slice($items, 0, $limit, preserve_keys: true) as $id => $change) {
            $trace = $traces[$id] ?? null;

            $rows[] = [
                $id,
                $change['edits'],
                $change['created'] ? 'yes' : 'no',
                $change['last'],
                $trace === null ? 0 : count(array_unique([...$trace['direct'], ...$trace['routed'], ...$trace['executed']])),
                $trace === null || $trace['coverage'] === null ? '-' : $trace['coverage'].'%',
                $knowledge[$id] ?? 0,
            ];
        }

        $this->info(sprintf('Most-edited items over the last %d commit(s), by %d author(s), since %s:', $history['commits'], $history['authors'], $history['first'] ?? '-'));

        $thin = HistoryIndex::thinness($history);

        if ($thin !== []) {
            $this->warn(sprintf(
                '  This history is thin (%s): edit counts mostly show what is new, not what is risky. Read co-change and the Tests and Knowledge columns first; rank by edits once more people and months have passed.',
                implode(', ', $thin),
            ));
        }

        $this->table(['Item', 'Edits', 'Created here', 'Last', 'Tests', 'Coverage', 'Knowledge'], $rows);
        $this->line('  A hot item with no tests or no knowledge is where the next spec, decision or test pays off most.');

        return self::SUCCESS;
    }
}
