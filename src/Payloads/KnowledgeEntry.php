<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Payloads;

use WellDigit\Etruscan\Enums\KnowledgeType;
use WellDigit\Etruscan\Enums\Provenance;

/**
 * One knowledge file: a human-owned markdown entry bound to inventory items.
 * Everything here is read from the file; the only field Etruscan ever writes
 * back is the witness.
 */
#[\EtruscanNode('knowledge-entry')]
#[\EtruscanLayer('payload')]
#[\EtruscanContext('knowledge')]
final readonly class KnowledgeEntry
{
    /**
     * @param  list<string>  $about  Item references: an alias, `class:FQCN`, an FQCN or a unique short class name.
     * @param  array<string, string>  $witness  Reference => hash of the item when the words were last checked.
     * @param  array<string, string|list<string>|array<string, string|list<string>>>  $frontmatter  Every key as written.
     * @param  string  $path  Absolute path to the file.
     * @param  bool  $strict  Witness the whole class body rather than its public surface.
     */
    public function __construct(
        public string $id,
        public KnowledgeType $type,
        public string $title,
        public string $status,
        public array $about,
        public Provenance $provenance,
        public array $witness,
        public string $body,
        public array $frontmatter,
        public string $path,
        public bool $strict = false,
    ) {}
}
