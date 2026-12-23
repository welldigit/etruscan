<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Attributes;

use Attribute;

/**
 * Links a class or method to the pages about it in the knowledge folder, by
 * id: a spec it implements, or any other entry. The link moves with the code
 * and shows whoever opens the file where to read on. The scanner reads it
 * statically, so it costs nothing at runtime; `etruscan:check` reports an id
 * that names no entry.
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
