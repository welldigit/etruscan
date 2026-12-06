<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use WellDigit\Etruscan\Enums\Provenance;
use WellDigit\Etruscan\Services\KnowledgeBase;
use WellDigit\Etruscan\Services\KnowledgeWriter;

/**
 * Promotes an agent-proposed entry to human-approved: a person has read the
 * words and stands behind them, so agents may rely on them for intent.
 */
#[Description('Approve an agent-proposed knowledge entry')]
#[Signature('etruscan:approve {id : The knowledge entry id}')]
#[\EtruscanNode('etruscan-approve')]
#[\EtruscanLayer('command')]
#[\EtruscanContext('knowledge')]
#[\EtruscanContext('cli')]
final class EtruscanApproveCommand extends Command
{
    public function handle(KnowledgeBase $knowledgeBase, KnowledgeWriter $knowledgeWriter): int
    {
        $argument = $this->argument('id');
        $id = is_string($argument) ? $argument : '';
        $entry = $knowledgeBase()[$id] ?? null;

        if ($entry === null) {
            $this->error(sprintf('No knowledge entry [%s].', $id));

            return self::FAILURE;
        }

        if ($entry->provenance !== Provenance::AgentProposed) {
            $this->info(sprintf('[%s] is already %s.', $id, $entry->provenance->value));

            return self::SUCCESS;
        }

        $knowledgeWriter->writeProvenance($entry->path, Provenance::HumanApproved->value);

        $this->info(sprintf('Approved [%s].', $id));

        return self::SUCCESS;
    }
}
