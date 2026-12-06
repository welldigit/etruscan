<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use WellDigit\Etruscan\Enums\CheckCategory;
use WellDigit\Etruscan\Enums\CheckSeverity;
use WellDigit\Etruscan\Payloads\CheckFinding;
use WellDigit\Etruscan\Payloads\ScannedClass;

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
    public function __construct(private KnowledgeBase $knowledgeBase) {}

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

        foreach ($entries as $entry) {
            $assessment = KnowledgeFreshness::assess($entry, $resolver);

            foreach ($assessment['broken'] as $reference) {
                $findings[] = new CheckFinding(CheckCategory::Knowledge, CheckSeverity::Error, sprintf(
                    'Knowledge [%s] is about [%s], which is not in the inventory. Was it renamed or moved? Fix the reference in %s.',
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

        return $findings;
    }
}
