<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Attributes;

use Attribute;

/**
 * Declares that a class or method implements one or more specs from the
 * knowledge folder, by id. The scanner reads it statically, so it costs
 * nothing at runtime; `etruscan:check` reports an id that names no spec.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
#[\EtruscanNode('etruscan-spec')]
#[\EtruscanLayer('attribute')]
#[\EtruscanContext('knowledge')]
final readonly class EtruscanSpec
{
    /** @var list<string> */
    public array $ids;

    public function __construct(string ...$ids)
    {
        $this->ids = array_values($ids);
    }
}
