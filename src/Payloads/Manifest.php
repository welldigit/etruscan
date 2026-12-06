<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Payloads;

/**
 * The parsed `etruscan.php` manifest: how the inventory is classified without
 * touching the classes themselves. Rules assign axes by FQCN pattern, items
 * override one class, landmarks name the classes worth a note, and kinds teach
 * the resolver about base classes it does not know.
 */
#[\EtruscanNode('manifest')]
#[\EtruscanLayer('payload')]
#[\EtruscanContext('inventory')]
final readonly class Manifest
{
    /**
     * @param  list<array{pattern: string, axes: array<string, list<string>>}>  $rules
     * @param  array<string, array<string, list<string>>>  $items  FQCN => axes.
     * @param  array<string, string>  $landmarks  Alias => FQCN.
     * @param  array<string, string>  $kinds  Base class, interface or trait FQCN => kind.
     * @param  list<string>  $issues  Shape problems found while reading the file.
     * @param  string  $hash  Content hash of the file, or 'none' when there is no manifest.
     */
    public function __construct(
        public array $rules = [],
        public array $items = [],
        public array $landmarks = [],
        public array $kinds = [],
        public array $issues = [],
        public string $hash = 'none',
    ) {}
}
