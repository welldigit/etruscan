<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Payloads;

final readonly class ScannedClass
{
    /**
     * @param  string  $fqcn  Fully-qualified class name (no leading backslash).
     * @param  list<string>  $references  Resolved class usages; unused imports are excluded.
     * @param  string  $sourcePath  Absolute path to the source file.
     * @param  string|null  $extendsFqcn  Parent class FQCN, if any.
     * @param  list<ReferenceEvidence>  $evidence  Class-scoped usage locations in sourcePath.
     * @param  string  $declaration  What the source declares: class, interface, trait or enum.
     * @param  string  $kind  What the class is in its framework — model, controller, job… — or the declaration when unknown.
     * @param  string  $surfaceHash  Hash of what callers see: the declaration line, public method signatures, public constants, enum cases and public properties.
     * @param  string  $bodyHash  Hash of the whole class as parsed: whitespace, comments, local variable names and Etruscan's own attributes left out (see BodyFingerprinter).
     * @param  list<string>  $specs  Entry ids the class or its methods name with #[\EtruscanSpec].
     * @param  list<string>  $legacyHashes  The hashes 1.5 to 1.7 gave the same code, so a witness stamped then can be restamped instead of reported as drift.
     */
    public function __construct(
        public string $fqcn,
        public array $references,
        public string $sourcePath,
        public ?string $extendsFqcn = null,
        public array $evidence = [],
        public string $declaration = 'class',
        public string $kind = 'class',
        public string $surfaceHash = '',
        public string $bodyHash = '',
        public array $specs = [],
        public array $legacyHashes = [],
    ) {}

    /**
     * How a baseline names the class: typed, and stable for as long as the
     * class keeps its name.
     */
    public function itemId(): string
    {
        return 'class:'.$this->fqcn;
    }

    public function withKind(string $kind): self
    {
        return new self(
            fqcn: $this->fqcn,
            references: $this->references,
            sourcePath: $this->sourcePath,
            extendsFqcn: $this->extendsFqcn,
            evidence: $this->evidence,
            declaration: $this->declaration,
            kind: $kind,
            surfaceHash: $this->surfaceHash,
            bodyHash: $this->bodyHash,
            specs: $this->specs,
            legacyHashes: $this->legacyHashes,
        );
    }
}
