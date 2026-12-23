<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use WellDigit\Etruscan\Enums\CheckCategory;
use WellDigit\Etruscan\Enums\CheckSeverity;
use WellDigit\Etruscan\Enums\KnowledgeType;
use WellDigit\Etruscan\Payloads\CheckFinding;
use WellDigit\Etruscan\Payloads\KnowledgeEntry;
use WellDigit\Etruscan\Payloads\ScannedClass;
use WellDigit\Etruscan\Utilities\EtruscanConfig;
use WellDigit\Etruscan\Utilities\KnowledgeLocation;

/**
 * Audits the knowledge folder against a fresh scan: malformed entries and
 * references to code that no longer exists are errors; words whose code
 * changed since a person checked them, and items not yet witnessed, are
 * warnings.
 */
#[\EtruscanNode('knowledge-checker')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('check')]
#[\EtruscanContext('knowledge')]
final readonly class KnowledgeChecker
{
    public function __construct(private KnowledgeBase $knowledgeBase, private SpecTestIndex $specTestIndex) {}

    /**
     * @param  list<ScannedClass>  $scannedClasses
     * @return list<CheckFinding>
     */
    public function __invoke(array $scannedClasses): array
    {
        $entries = ($this->knowledgeBase)();
        $resolver = ItemResolver::fromScan($scannedClasses);

        $findings = array_map(
            static fn (string $problem): CheckFinding => new CheckFinding(CheckCategory::Knowledge, CheckSeverity::Error, $problem),
            $this->knowledgeBase->problems,
        );

        // Half-moved knowledge: the new folder wins, so entries left behind
        // in the old one would otherwise go unread without a word.
        if (! EtruscanConfig::knowledgeIsConfigured()
            && EtruscanConfig::knowledgePath() !== base_path(KnowledgeLocation::LEGACY)
            && KnowledgeLocation::holdsEntries(base_path(KnowledgeLocation::LEGACY))) {
            $findings[] = new CheckFinding(CheckCategory::Knowledge, CheckSeverity::Warning, sprintf(
                '%1$s/ still holds knowledge entries, which are not read now that %2$s/ has some. Move them to %2$s/, or set knowledge_path.',
                KnowledgeLocation::LEGACY,
                KnowledgeLocation::DEFAULT,
            ));
        }

        foreach ($entries as $entry) {
            $assessment = KnowledgeFreshness::assess($entry, $resolver);

            foreach ($assessment['broken'] as $reference) {
                $findings[] = new CheckFinding(CheckCategory::Knowledge, CheckSeverity::Error, sprintf(
                    str_starts_with(strtolower($reference), ConfigItemReader::PREFIX)
                        ? 'Knowledge [%s] is about [%s], which names no key in the config files. Was it renamed or moved? Fix the reference in %s.'
                        : 'Knowledge [%s] is about [%s], which is not in the inventory. Was it renamed or moved? Fix the reference in %s.',
                    $entry->id,
                    $reference,
                    $entry->path,
                ));
            }

            if ($assessment['drifted'] !== []) {
                $findings[] = new CheckFinding(CheckCategory::Knowledge, CheckSeverity::Warning, sprintf(
                    'Knowledge [%s] has drifted: %s changed since a person last checked it. Review the words, then run php artisan etruscan:verify %s.',
                    $entry->id,
                    implode(', ', $assessment['drifted']),
                    $entry->id,
                ));
            }

            if ($assessment['unstamped'] !== []) {
                $findings[] = new CheckFinding(CheckCategory::Knowledge, CheckSeverity::Warning, sprintf(
                    'Knowledge [%s] has no witness yet for %s; run php artisan etruscan:generate to stamp it.',
                    $entry->id,
                    implode(', ', $assessment['unstamped']),
                ));
            }
        }

        return [...$findings, ...$this->specCoverage($entries, $scannedClasses, $resolver)];
    }

    /**
     * A spec is covered when code is bound to it — through its `about` list
     * or a #[\EtruscanSpec] on a class or method — and a test is tagged
     * with its id. Gaps are warnings: they say where to look, not that the
     * code is wrong. A #[\EtruscanSpec] naming no spec is a warning too.
     *
     * @param  array<string, KnowledgeEntry>  $entries
     * @param  list<ScannedClass>  $scannedClasses
     * @return list<CheckFinding>
     */
    private function specCoverage(array $entries, array $scannedClasses, ItemResolver $resolver): array
    {
        $findings = [];
        $declared = [];

        foreach ($scannedClasses as $scannedClass) {
            foreach ($scannedClass->specs as $specId) {
                $declared[$specId][] = $scannedClass->fqcn;
            }
        }

        $testGroups = $entries === [] ? [] : ($this->specTestIndex)();

        foreach ($entries as $entry) {
            if ($entry->type !== KnowledgeType::Spec || $entry->status !== 'active') {
                continue;
            }

            $bound = array_filter($entry->about, static fn (string $reference): bool => $resolver->resolve($reference) !== null);

            if ($bound === [] && ! isset($declared[$entry->id])) {
                $findings[] = new CheckFinding(CheckCategory::Knowledge, CheckSeverity::Warning, sprintf(
                    'Spec [%s] is not bound to any code: list the classes in its about, or mark them #[\\EtruscanSpec(\'%s\')].',
                    $entry->id,
                    $entry->id,
                ));
            }

            if (! isset($testGroups[$entry->id])) {
                $findings[] = new CheckFinding(CheckCategory::Knowledge, CheckSeverity::Warning, sprintf(
                    'Spec [%s] has no tests: tag one with ->group(\'%s\') (or #[Group(\'%s\')]).',
                    $entry->id,
                    $entry->id,
                    $entry->id,
                ));
            }
        }

        foreach ($declared as $specId => $fqcns) {
            if (($entries[$specId] ?? null)?->type !== KnowledgeType::Spec) {
                $findings[] = new CheckFinding(CheckCategory::Knowledge, CheckSeverity::Warning, sprintf(
                    '%s declares #[\\EtruscanSpec(\'%s\')], but no spec with that id is in the knowledge folder.',
                    implode(', ', array_unique($fqcns)),
                    $specId,
                ));
            }
        }

        return $findings;
    }
}
