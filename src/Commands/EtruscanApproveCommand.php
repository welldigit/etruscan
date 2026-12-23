<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use WellDigit\Etruscan\Enums\Provenance;
use WellDigit\Etruscan\Payloads\KnowledgeEntry;
use WellDigit\Etruscan\Services\CodebaseScanner;
use WellDigit\Etruscan\Services\KnowledgeBase;
use WellDigit\Etruscan\Services\KnowledgeStamper;
use WellDigit\Etruscan\Services\KnowledgeWriter;
use WellDigit\Etruscan\Utilities\EntrySelection;
use WellDigit\Etruscan\Utilities\EtruscanConfig;

/**
 * Promotes agent-proposed entries to human-approved: a person has read the
 * words and stands behind them, so agents may rely on them for intent. Takes
 * several ids, or --all, so a reviewed pull request of findings is one
 * command; --verify also re-stamps the witnesses, for words the person
 * checked against the code as it is now.
 */
#[Description('Approve agent-proposed knowledge entries')]
#[Signature('etruscan:approve
        {ids?* : The knowledge entry ids}
        {--all : Approve every agent-proposed entry}
        {--verify : Also re-stamp the witnesses: the words were checked against the current code}')]
#[\EtruscanNode('etruscan-approve')]
#[\EtruscanLayer('command')]
#[\EtruscanContext('knowledge')]
#[\EtruscanContext('cli')]
final class EtruscanApproveCommand extends Command
{
    public function handle(KnowledgeBase $knowledgeBase, KnowledgeWriter $knowledgeWriter, CodebaseScanner $codebaseScanner, KnowledgeStamper $knowledgeStamper): int
    {
        $entries = $knowledgeBase();
        $selected = EntrySelection::select(
            $this,
            $entries,
            (array) $this->argument('ids'),
            (bool) $this->option('all'),
            static fn (KnowledgeEntry $entry): bool => $entry->provenance === Provenance::AgentProposed,
            'agent-proposed',
        );

        if ($selected === null) {
            return self::FAILURE;
        }

        $scannedClasses = $this->option('verify') && $selected !== [] ? $codebaseScanner(EtruscanConfig::scannedFolders()) : [];

        foreach ($selected as $entry) {
            if ($entry->provenance !== Provenance::AgentProposed) {
                $this->info(sprintf('[%s] is already %s.', $entry->id, $entry->provenance->value));
            } else {
                $knowledgeWriter->writeProvenance($entry->path, Provenance::HumanApproved->value);
                $this->info(sprintf('Approved [%s].', $entry->id));
            }

            if ($this->option('verify')) {
                $knowledgeStamper->verify($entry, $scannedClasses);
                $this->line(sprintf('  Verified [%s] against the current code.', $entry->id));
            }
        }

        return self::SUCCESS;
    }
}
