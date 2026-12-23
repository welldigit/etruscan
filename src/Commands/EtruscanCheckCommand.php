<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use WellDigit\Etruscan\Enums\CheckCategory;
use WellDigit\Etruscan\Enums\CheckSeverity;
use WellDigit\Etruscan\Payloads\CheckFinding;
use WellDigit\Etruscan\Services\CodebaseScanner;
use WellDigit\Etruscan\Services\KnowledgeChecker;
use WellDigit\Etruscan\Services\KnowledgeReviewQueue;
use WellDigit\Etruscan\Services\LeftoverMapChecker;
use WellDigit\Etruscan\Services\RuleBaseline;
use WellDigit\Etruscan\Services\RuleChecker;
use WellDigit\Etruscan\Utilities\EtruscanConfig;
use WellDigit\Etruscan\Utilities\KnowledgeLocation;

/**
 * Audits the pages against the code they are linked to, and the code against
 * the rules the pages declare. Made for CI: errors fail the run, warnings
 * only with --strict.
 */
#[Description('Check that the documentation still matches the code it is linked to, and that the code follows its rules')]
#[Signature('etruscan:check {--strict : Fail on warnings too, not just errors} {--baseline : Accept every current rule violation into the baseline, so only new ones fail}')]
final class EtruscanCheckCommand extends Command
{
    public function handle(
        CodebaseScanner $codebaseScanner,
        KnowledgeChecker $knowledgeChecker,
        RuleChecker $ruleChecker,
        RuleBaseline $ruleBaseline,
        LeftoverMapChecker $leftoverMapChecker,
        KnowledgeReviewQueue $knowledgeReviewQueue,
    ): int {
        $scannedClasses = $codebaseScanner(EtruscanConfig::scannedFolders());

        if ($this->option('baseline')) {
            $ruleChecker($scannedClasses);
            $ruleBaseline->write($ruleChecker->violations);
            $this->info(sprintf('Wrote %d rule violation(s) to %s', count($ruleChecker->violations), RuleBaseline::path()));
        }

        $ruleFindings = $ruleChecker($scannedClasses);

        if ($ruleChecker->baselined > 0) {
            $this->line(sprintf('  %d known rule violation(s) accepted by the baseline in %s', $ruleChecker->baselined, RuleBaseline::path()));
        }

        $findings = [
            ...$ruleFindings,
            ...$knowledgeChecker($scannedClasses),
            ...$leftoverMapChecker($scannedClasses),
        ];

        foreach ($codebaseScanner->issues as $issue) {
            $findings[] = new CheckFinding(
                CheckCategory::ScanIncomplete,
                str_starts_with($issue, 'Unparseable file:') ? CheckSeverity::Error : CheckSeverity::Warning,
                $issue,
            );
        }

        if (! EtruscanConfig::knowledgeIsConfigured() && EtruscanConfig::knowledgePath() === base_path(KnowledgeLocation::LEGACY)) {
            $this->line(sprintf(
                '  Knowledge is read from %1$s/, the default through 1.7. To move it: mkdir -p %2$s && git mv %1$s/* %2$s/',
                KnowledgeLocation::LEGACY,
                KnowledgeLocation::DEFAULT,
            ));
        }

        $waiting = count($knowledgeReviewQueue($scannedClasses));

        if ($waiting > 0) {
            $this->line(sprintf('  %d knowledge entr%s for a person; run php artisan etruscan:review', $waiting, $waiting === 1 ? 'y waits' : 'ies wait'));
        }

        return $this->report(findings: $findings, strict: (bool) $this->option('strict'));
    }

    /**
     * @param  list<CheckFinding>  $findings
     */
    private function report(array $findings, bool $strict): int
    {
        if ($findings === []) {
            $this->info('No problems found: the documentation matches the code.');

            return self::SUCCESS;
        }

        $errors = array_values(array_filter($findings, static fn (CheckFinding $finding): bool => $finding->severity === CheckSeverity::Error));
        $warnings = array_values(array_filter($findings, static fn (CheckFinding $finding): bool => $finding->severity === CheckSeverity::Warning));

        foreach ($errors as $error) {
            $this->error('  '.$error->message);
        }

        foreach ($warnings as $warning) {
            $this->warn('  '.$warning->message);
        }

        $this->line(sprintf('%sFound %d error(s) and %d warning(s).', PHP_EOL, count($errors), count($warnings)));

        return $errors !== [] || ($strict && $warnings !== []) ? self::FAILURE : self::SUCCESS;
    }
}
