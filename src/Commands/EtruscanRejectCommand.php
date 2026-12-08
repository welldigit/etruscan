<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Enums\Provenance;
use WellDigit\Etruscan\Services\KnowledgeBase;
use WellDigit\Etruscan\Utilities\EntrySelection;
use WellDigit\Etruscan\Utilities\SourcePathRelativizer;

/**
 * Throws away agent drafts a person does not stand behind. The file is
 * deleted, so the rejection shows in the diff like an approval does; git
 * keeps the words if anyone wants them back. Entries a person wrote or
 * approved are refused unless --force says a person means it.
 */
#[Description('Reject agent-proposed knowledge entries by deleting their files')]
#[Signature('etruscan:reject
        {ids* : The knowledge entry ids}
        {--force : Also delete entries a person wrote or approved}')]
#[\EtruscanNode('etruscan-reject')]
#[\EtruscanLayer('command')]
#[\EtruscanContext('knowledge')]
#[\EtruscanContext('cli')]
final class EtruscanRejectCommand extends Command
{
    public function handle(KnowledgeBase $knowledgeBase): int
    {
        $selected = EntrySelection::select($this, $knowledgeBase(), (array) $this->argument('ids'), false, static fn (): bool => false, 'agent-proposed');

        if ($selected === null) {
            return self::FAILURE;
        }

        $refused = array_filter($selected, static fn ($entry): bool => $entry->provenance !== Provenance::AgentProposed);

        if ($refused !== [] && ! $this->option('force')) {
            foreach ($refused as $entry) {
                $this->error(sprintf('[%s] is %s, not an agent draft; pass --force to delete it anyway.', $entry->id, $entry->provenance->value));
            }

            $this->line('Nothing was deleted.');

            return self::FAILURE;
        }

        foreach ($selected as $entry) {
            File::delete($entry->path);
            $this->info(sprintf('Rejected [%s]: deleted %s.', $entry->id, SourcePathRelativizer::relativize($entry->path)));
        }

        return self::SUCCESS;
    }
}
