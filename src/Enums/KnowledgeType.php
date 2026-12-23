<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Enums;

/**
 * What a knowledge entry records. Each answers a different question about
 * the code, and none of them can be derived from it.
 */
enum KnowledgeType: string
{
    /** How one part of the system works: a domain, a flow, an operation. */
    case Page = 'page';

    /** What the system must do. */
    case Spec = 'spec';

    /** Why something is shaped the way it is. */
    case Decision = 'decision';

    /** How to do something, or a trap to avoid — usually learned during a task. */
    case Finding = 'finding';

    /** What is worth knowing about one class and too long for a comment in it. */
    case Note = 'note';

    /** What is forbidden or required, checked by etruscan:check. */
    case Rule = 'rule';

    /** What a business word means, and where it lives in the code. */
    case Term = 'term';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $type): string => $type->value, self::cases());
    }
}
