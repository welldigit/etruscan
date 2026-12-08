<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Utilities;

use Illuminate\Console\Command;
use WellDigit\Etruscan\Payloads\KnowledgeEntry;

/**
 * The shared argument handling of the bulk knowledge commands: entries by
 * id, or every entry a filter accepts with a flag, never both and never
 * neither. An unknown id fails the whole command before anything is
 * written, so a typo never leaves half a batch done.
 */
#[\EtruscanNode('entry-selection')]
#[\EtruscanLayer('utility')]
#[\EtruscanContext('knowledge')]
#[\EtruscanContext('cli')]
final class EntrySelection
{
    /**
     * @param  array<string, KnowledgeEntry>  $entries
     * @param  array<mixed>  $ids
     * @param  callable(KnowledgeEntry): bool  $filter  Which entries the flag selects.
     * @return list<KnowledgeEntry>|null Null after an error was printed.
     */
    public static function select(Command $command, array $entries, array $ids, bool $all, callable $filter, string $what): ?array
    {
        $ids = array_values(array_filter($ids, static fn (mixed $id): bool => is_string($id) && $id !== ''));

        if ($ids !== [] && $all) {
            $command->error('Give entry ids or the flag, not both.');

            return null;
        }

        if ($all) {
            $selected = array_values(array_filter($entries, $filter));

            if ($selected === []) {
                $command->info(sprintf('No %s entries.', $what));
            }

            return $selected;
        }

        if ($ids === []) {
            $command->error('Give one or more entry ids, or the flag for all of them.');

            return null;
        }

        $missing = array_values(array_filter($ids, static fn (string $id): bool => ! isset($entries[$id])));

        if ($missing !== []) {
            $command->error(sprintf('No knowledge entr%s [%s]; nothing was changed.', count($missing) === 1 ? 'y' : 'ies', implode('], [', $missing)));

            return null;
        }

        return array_values(array_map(static fn (string $id): KnowledgeEntry => $entries[$id], array_unique($ids)));
    }
}
