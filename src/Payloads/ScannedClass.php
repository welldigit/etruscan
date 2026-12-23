<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Payloads;

#[\EtruscanNode('scanned-class')]
#[\EtruscanLayer('payload')]
#[\EtruscanContext('scan')]
final readonly class ScannedClass
{
    /**
     * @param  string  $fqcn  Fully-qualified class name (no leading backslash).
     * @param  array<string, list<string>>  $axes  Axis values keyed by axis name.
     * @param  list<string>  $references  Resolved class usages; unused imports are excluded.
     * @param  string  $sourcePath  Absolute path to the source file.
     * @param  string|null  $alias  Node alias, or null when the class carries no #[\EtruscanNode].
     * @param  string|null  $extendsFqcn  Parent class FQCN, if any.
     * @param  list<ReferenceEvidence>  $evidence  Class-scoped usage locations in sourcePath.
     * @param  string  $declaration  What the source declares: class, interface, trait or enum.
     * @param  string  $kind  What the item is in its framework — model, controller, job… — or the declaration when unknown.
     * @param  string  $surfaceHash  Hash of what callers see: the declaration line, public method signatures, public constants, enum cases and public properties.
     * @param  string  $bodyHash  Hash of the whole class as parsed: whitespace, comments and local variable names left out (see BodyFingerprinter).
     * @param  list<string>  $specs  Spec ids the class or its methods declare with #[\EtruscanSpec].
     * @param  string  $legacySurfaceHash  The surface hash as 1.5 computed it (declaration and methods only), so a witness stamped then can be restamped instead of reported as drift.
     * @param  string  $legacyBodyHash  The body hash as 1.6 computed it (raw source bytes), for the same restamping of strict witnesses.
     */
    public function __construct(
        public string $fqcn,
        public array $axes,
        public array $references,
        public string $sourcePath,
        public ?string $alias = null,
        public ?string $extendsFqcn = null,
        public array $evidence = [],
        public string $declaration = 'class',
        public string $kind = 'class',
        public string $surfaceHash = '',
        public string $bodyHash = '',
        public array $specs = [],
        public string $legacySurfaceHash = '',
        public string $legacyBodyHash = '',
    ) {}

    /**
     * The inventory identity: typed, derivable from source alone, and stable
     * for as long as the class keeps its name.
     */
    public function itemId(): string
    {
        return 'class:'.$this->fqcn;
    }

    /**
     * @param  array<string, list<string>>  $axes
     */
    public function classified(array $axes, string $kind, ?string $alias): self
    {
        return new self(
            fqcn: $this->fqcn,
            axes: $axes,
            references: $this->references,
            sourcePath: $this->sourcePath,
            alias: $alias,
            extendsFqcn: $this->extendsFqcn,
            evidence: $this->evidence,
            declaration: $this->declaration,
            kind: $kind,
            surfaceHash: $this->surfaceHash,
            bodyHash: $this->bodyHash,
            specs: $this->specs,
            legacySurfaceHash: $this->legacySurfaceHash,
            legacyBodyHash: $this->legacyBodyHash,
        );
    }

    public function isNode(): bool
    {
        return $this->alias !== null;
    }
}
