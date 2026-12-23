<?php

declare(strict_types=1);

/**
 * Global-namespace twin of {@see WellDigit\Etruscan\Attributes\EtruscanSpec}, written
 * without an import: #[\EtruscanSpec('refund-cap')] links the class or method to
 * the entry with that id in the knowledge folder.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class EtruscanSpec
{
    /** @var list<string> */
    public array $ids;

    public function __construct(string ...$ids)
    {
        $this->ids = array_values($ids);
    }
}
