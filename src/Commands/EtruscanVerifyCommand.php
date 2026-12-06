<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use WellDigit\Etruscan\Services\CodebaseScanner;
use WellDigit\Etruscan\Services\KnowledgeBase;
use WellDigit\Etruscan\Services\KnowledgeStamper;
use WellDigit\Etruscan\Utilities\EtruscanConfig;

/**
 * The person's statement that an entry's words still hold for the current
 * code: re-stamps its witnesses so it stops reading as drifted. The witness
 * change shows in the diff, so the statement is reviewed like any other.
 */
#[Description('Mark a knowledge entry as checked against the current code by re-stamping its witnesses')]
#[Signature('etruscan:verify {id : The knowledge entry id}')]
#[\EtruscanNode('etruscan-verify')]
#[\EtruscanLayer('command')]
#[\EtruscanContext('knowledge')]
#[\EtruscanContext('cli')]
final class EtruscanVerifyCommand extends Command
{
    public function handle(KnowledgeBase $knowledgeBase, CodebaseScanner $codebaseScanner, KnowledgeStamper $knowledgeStamper): int
    {
        $argument = $this->argument('id');
        $id = is_string($argument) ? $argument : '';
        $entry = $knowledgeBase()[$id] ?? null;

        if ($entry === null) {
            $this->error(sprintf('No knowledge entry [%s].', $id));

            return self::FAILURE;
        }

        $knowledgeStamper->verify($entry, $codebaseScanner(EtruscanConfig::scannedFolders()));

        $this->info(sprintf('Verified [%s] against the current code.', $id));

        return self::SUCCESS;
    }
}
