<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use WellDigit\Etruscan\Payloads\KnowledgeEntry;
use WellDigit\Etruscan\Services\CodebaseScanner;
use WellDigit\Etruscan\Services\ItemResolver;
use WellDigit\Etruscan\Services\KnowledgeBase;
use WellDigit\Etruscan\Services\KnowledgeFreshness;
use WellDigit\Etruscan\Services\KnowledgeStamper;
use WellDigit\Etruscan\Utilities\EntrySelection;
use WellDigit\Etruscan\Utilities\EtruscanConfig;

/**
 * The person's statement that an entry's words still hold for the current
 * code: re-stamps its witnesses so it stops reading as drifted. The witness
 * change shows in the diff, so the statement is reviewed like any other.
 * Takes several ids, or --drifted for every drifted entry once a person has
 * read them all (etruscan:review lists them with what changed).
 */
#[Description('Mark knowledge entries as checked against the current code by re-stamping their witnesses')]
#[Signature('etruscan:verify
        {ids?* : The knowledge entry ids}
        {--drifted : Verify every drifted entry}')]
#[\EtruscanNode('etruscan-verify')]
#[\EtruscanLayer('command')]
#[\EtruscanContext('knowledge')]
#[\EtruscanContext('cli')]
final class EtruscanVerifyCommand extends Command
{
    public function handle(KnowledgeBase $knowledgeBase, CodebaseScanner $codebaseScanner, KnowledgeStamper $knowledgeStamper): int
    {
        $scannedClasses = $codebaseScanner(EtruscanConfig::scannedFolders());
        $resolver = ItemResolver::fromScan($scannedClasses);

        $selected = EntrySelection::select(
            $this,
            $knowledgeBase(),
            (array) $this->argument('ids'),
            (bool) $this->option('drifted'),
            static fn (KnowledgeEntry $entry): bool => KnowledgeFreshness::assess($entry, $resolver)['drifted'] !== [],
            'drifted',
        );

        if ($selected === null) {
            return self::FAILURE;
        }

        foreach ($selected as $entry) {
            $knowledgeStamper->verify($entry, $scannedClasses);
            $this->info(sprintf('Verified [%s] against the current code.', $entry->id));
        }

        return self::SUCCESS;
    }
}
