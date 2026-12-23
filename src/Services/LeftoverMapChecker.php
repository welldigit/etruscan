<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use WellDigit\Etruscan\Enums\CheckCategory;
use WellDigit\Etruscan\Enums\CheckSeverity;
use WellDigit\Etruscan\Payloads\CheckFinding;
use WellDigit\Etruscan\Payloads\ReferenceEvidence;
use WellDigit\Etruscan\Payloads\ScannedClass;
use WellDigit\Etruscan\Utilities\EtruscanAttribute;
use WellDigit\Etruscan\Utilities\LegacyMap;

/**
 * Notices a project that still carries the 1.x map: attributes whose classes
 * no longer exist, and generated notes that may hold words a person wrote.
 */
final readonly class LeftoverMapChecker
{
    /**
     * @param  list<ScannedClass>  $scannedClasses
     * @return list<CheckFinding>
     */
    public function __invoke(array $scannedClasses): array
    {
        $marked = count(array_filter($scannedClasses, static fn (ScannedClass $class): bool => array_any(
            $class->evidence,
            static fn (ReferenceEvidence $evidence): bool => $evidence->kind === 'attribute' && EtruscanAttribute::isMapAttribute($evidence->target),
        )));
        $notes = count(LegacyMap::notes());

        return $marked === 0 && $notes === 0 ? [] : [
            new CheckFinding(CheckCategory::LeftoverMap, CheckSeverity::Warning, sprintf(
                'The 1.x map is still here: %d class(es) with map attributes and %d generated note(s). Run php artisan etruscan:upgrade once; it keeps the words people wrote.',
                $marked,
                $notes,
            )),
        ];
    }
}
