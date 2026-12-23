<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Services\CodebaseScanner;
use WellDigit\Etruscan\Services\MapUpgrader;
use WellDigit\Etruscan\Utilities\EtruscanConfig;
use WellDigit\Etruscan\Utilities\LegacyMap;
use WellDigit\Etruscan\Utilities\SourcePathRelativizer;

/**
 * Run once when moving from 1.x: removes the map from the project and keeps
 * the words people wrote in it. Everything it does shows in the git diff.
 */
#[Description('Move a 1.x project to 2.0: remove the map, keep the words people wrote in it')]
#[Signature('etruscan:upgrade {--dry-run : Report what would change without writing}')]
final class EtruscanUpgradeCommand extends Command
{
    public function handle(CodebaseScanner $codebaseScanner, MapUpgrader $mapUpgrader): int
    {
        $scannedClasses = $codebaseScanner(EtruscanConfig::scannedFolders());

        if ($codebaseScanner->issues !== []) {
            foreach ($codebaseScanner->issues as $issue) {
                $this->error($issue);
            }

            $this->line('Nothing was changed: with part of the code unread, notes about it would look like leftovers.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $report = $mapUpgrader($scannedClasses, $dryRun);

        $this->info($dryRun ? 'This would:' : 'Done:');
        $this->line(sprintf('  - remove map attributes from, or add a comment to, %d source file(s)', $report->files));
        $this->line(sprintf('  - move %d description(s) into the comment above their class', $report->comments));
        $this->line(sprintf('  - write %d page(s) for longer notes in %s/notes/', count($report->pages), SourcePathRelativizer::relativize(EtruscanConfig::knowledgePath())));
        $this->line(sprintf('  - replace aliases with class names in %d knowledge entr%s', $report->entries, $report->entries === 1 ? 'y' : 'ies'));
        $this->line(sprintf('  - delete %d generated file(s)', $report->removed));

        if ($report->kept !== []) {
            $this->warn(sprintf('%d note(s) hold words about a class that is gone. Move what still matters, then delete them:', count($report->kept)));

            foreach ($report->kept as $path) {
                $this->line('  - '.SourcePathRelativizer::relativize($path));
            }
        }

        $steps = $this->steps();

        if ($steps !== []) {
            $this->line('');
            $this->line('Left for you:');

            foreach ($steps as $step) {
                $this->line('  - '.$step);
            }
        }

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function steps(): array
    {
        $vault = SourcePathRelativizer::relativize(LegacyMap::vaultPath());
        $steps = [];

        if (File::isFile(LegacyMap::manifestPath())) {
            $steps[] = sprintf('delete %s: 2.0 does not read it', SourcePathRelativizer::relativize(LegacyMap::manifestPath()));
        }

        if (File::isDirectory(LegacyMap::vaultPath().'/.reports')) {
            $steps[] = sprintf('delete %s/.reports/: local 1.x reports, nothing reads them now', $vault);
        }

        if (File::isFile(config_path('etruscan.php'))) {
            $steps[] = 'in config/etruscan.php keep only scanned_folders, knowledge_path and tests_path';
        }

        foreach (['CLAUDE.md', 'AGENTS.md'] as $file) {
            if (File::isFile(base_path($file)) && str_contains(File::get(base_path($file)), $vault.'/map.md')) {
                $steps[] = sprintf('remove the %s/map.md import from %s (php artisan boost:update rewrites Boost\'s own block)', $vault, $file);
            }
        }

        $steps[] = 'in CI, replace etruscan:generate and etruscan:check --fresh with php artisan etruscan:check';

        return $steps;
    }
}
