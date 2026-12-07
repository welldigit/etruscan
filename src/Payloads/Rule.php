<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Payloads;

use WellDigit\Etruscan\Enums\CheckSeverity;
use WellDigit\Etruscan\Enums\KnowledgeType;
use WellDigit\Etruscan\Services\RuleSelector;

/**
 * An architecture rule kept as knowledge: items matching `from` must not
 * reference items matching `forbid`, except sources matching `unless`. A
 * rule an agent proposed only warns until a person approves it.
 *
 * @phpstan-import-type Selector from RuleSelector
 */
#[\EtruscanNode('rule')]
#[\EtruscanLayer('payload')]
#[\EtruscanContext('knowledge')]
final readonly class Rule
{
    /**
     * @param  Selector  $from
     * @param  Selector  $forbid
     * @param  Selector|null  $unless
     */
    public function __construct(
        public string $id,
        public string $title,
        public array $from,
        public array $forbid,
        public ?array $unless,
        public CheckSeverity $severity,
        public bool $proposed = false,
    ) {}

    /**
     * The rule an active `type: rule` entry declares, or null when the entry
     * is not one or its selectors are malformed.
     */
    public static function fromEntry(KnowledgeEntry $entry): ?self
    {
        if ($entry->type !== KnowledgeType::Rule || $entry->status !== 'active') {
            return null;
        }

        $from = RuleSelector::parse($entry->frontmatter['from'] ?? null);
        $forbid = RuleSelector::parse($entry->frontmatter['forbid'] ?? null);

        if ($from === null || $forbid === null) {
            return null;
        }

        return new self(
            id: $entry->id,
            title: $entry->title,
            from: $from,
            forbid: $forbid,
            unless: RuleSelector::parse($entry->frontmatter['unless'] ?? null),
            severity: ($entry->frontmatter['severity'] ?? null) === 'warning' ? CheckSeverity::Warning : CheckSeverity::Error,
            proposed: ! $entry->provenance->trusted(),
        );
    }

    /**
     * @param  array<string, list<string>>  $axes
     */
    public function governs(string $fqcn, string $kind, array $axes): bool
    {
        return RuleSelector::matches($this->from, $fqcn, $kind, $axes)
            && ($this->unless === null || ! RuleSelector::matches($this->unless, $fqcn, $kind, $axes));
    }

    /**
     * @param  array<string, list<string>>  $axes
     */
    public function forbids(string $fqcn, string $kind, array $axes): bool
    {
        return RuleSelector::matches($this->forbid, $fqcn, $kind, $axes);
    }
}
