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
 * --unstamped makes no such statement: it records a starting point for
 * links added since, and never moves a witness that is already there.
 */
#[Description('Mark knowledge entries as checked against the current code by re-stamping their witnesses')]
#[Signature('etruscan:verify
        {ids?* : The knowledge entry ids}
        {--drifted : Verify every drifted entry}
        {--unstamped : Only stamp links that have no witness yet; drifted ones stay drifted}')]
final class EtruscanVerifyCommand extends Command
{
    public function handle(KnowledgeBase $knowledgeBase, CodebaseScanner $codebaseScanner, KnowledgeStamper $knowledgeStamper): int
    {
        $scannedClasses = $codebaseScanner(EtruscanConfig::scannedFolders());

        if ($this->option('unstamped')) {
            if ($this->argument('ids') !== [] || $this->option('drifted')) {
                $this->error('--unstamped covers every entry and takes no ids or other flags.');

                return self::FAILURE;
            }

            $stamped = $knowledgeStamper->stampMissing($scannedClasses);
            $this->info(sprintf('Stamped new links in %d entr%s.', $stamped, $stamped === 1 ? 'y' : 'ies'));

            return self::SUCCESS;
        }

        $resolver = ItemResolver::fromScan($scannedClasses);

        $selected = EntrySelection::select(
            $this,
            $knowledgeBase(),
            (array) $this->argument('ids'),
            (bool) $this->option('drifted'),
            static function (KnowledgeEntry $entry) use ($resolver): bool {
                $assessment = KnowledgeFreshness::assess($entry, $resolver);

                return $assessment['drifted'] !== [] || $assessment['gone'] !== [];
            },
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
