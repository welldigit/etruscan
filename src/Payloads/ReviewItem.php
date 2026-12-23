<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Payloads;

/**
 * One knowledge entry that waits for a person, and why: it was drafted by an
 * agent and nobody approved it, the code it describes moved since a person
 * last checked it, or it names code that no longer exists.
 */
final readonly class ReviewItem
{
    public const string UNAPPROVED = 'unapproved';

    public const string DRIFTED = 'drifted';

    public const string BROKEN = 'broken';

    public const string UNSTAMPED = 'unstamped';

    /**
     * @param  list<string>  $reasons  Why it waits: unapproved, drifted, broken or unstamped, in that order.
     * @param  string  $status  Its freshness: current, drifted, broken, unstamped or unbound.
     * @param  array<string, string>  $drifted  Drifted reference => absolute source path of the code that moved.
     * @param  list<string>  $broken  References that resolve to nothing.
     * @param  list<string>  $unstamped  References with no witness yet.
     * @param  list<string>  $gone  Witnessed references that are neither linked nor found any more.
     */
    public function __construct(
        public KnowledgeEntry $entry,
        public array $reasons,
        public string $status,
        public array $drifted = [],
        public array $broken = [],
        public array $unstamped = [],
        public array $gone = [],
    ) {}

    public function has(string $reason): bool
    {
        return in_array($reason, $this->reasons, true);
    }

    /**
     * The command a person most likely runs next, once they have read it.
     */
    public function suggestion(): string
    {
        $id = $this->entry->id;

        return match (true) {
            $this->has(self::BROKEN) => sprintf('fix the about list in the entry (a rename?), then php artisan etruscan:verify %s', $id),
            $this->has(self::UNAPPROVED) && $this->has(self::DRIFTED) => sprintf('php artisan etruscan:approve %s --verify, or etruscan:reject %s', $id, $id),
            $this->has(self::UNAPPROVED) => sprintf('php artisan etruscan:approve %s, or etruscan:reject %s', $id, $id),
            $this->has(self::DRIFTED) => sprintf('php artisan etruscan:verify %s (edit the words first if they no longer hold)', $id),
            default => sprintf('php artisan etruscan:verify %s', $id),
        };
    }
}
