<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Mcp\Services;

use WellDigit\Etruscan\Enums\KnowledgeType;
use WellDigit\Etruscan\Mcp\Tools\TruncationNotice;
use WellDigit\Etruscan\Payloads\KnowledgeEntry;
use WellDigit\Etruscan\Payloads\Rule;
use WellDigit\Etruscan\Services\InventoryIndex;
use WellDigit\Etruscan\Services\ItemResolver;
use WellDigit\Etruscan\Services\KnowledgeBase;
use WellDigit\Etruscan\Services\KnowledgeFreshness;
use WellDigit\Etruscan\Services\RuleSelector;
use WellDigit\Etruscan\Services\SpecTestIndex;
use WellDigit\Etruscan\Utilities\EtruscanConfig;
use WellDigit\Etruscan\Utilities\SourcePathRelativizer;
use WellDigit\Etruscan\Utilities\TextClipper;

/**
 * Knowledge as the map tools serve it: one entry in full, the entries about
 * an item as one line each, and a title-and-body search. Every entry is
 * served with its freshness, judged against the inventory on disk, and a
 * trust line, so an agent knows how far to rely on the words.
 */
#[\EtruscanNode('knowledge-lens')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('mcp')]
#[\EtruscanContext('knowledge')]
final class KnowledgeLens
{
    /** Body characters served inline; the file holds the rest. */
    public const int BODY_LIMIT = 2400;

    /** Entries listed on one item card. */
    public const int ABOUT_LIMIT = 10;

    /** @var array<string, KnowledgeEntry>|null */
    private ?array $entries = null;

    private ?ItemResolver $resolver = null;

    public function __construct(
        private readonly KnowledgeBase $knowledgeBase,
        private readonly InventoryIndex $inventoryIndex,
        private readonly SpecTestIndex $specTestIndex,
    ) {}

    /**
     * Forgets what the last request read: the stdio server is long-lived,
     * and knowledge files change while it runs.
     */
    public function reload(): self
    {
        $this->entries = null;
        $this->resolver = null;

        return $this;
    }

    public function hasEntries(): bool
    {
        return $this->entries() !== [];
    }

    public function entry(string $id): ?KnowledgeEntry
    {
        foreach ($this->entries() as $entryId => $entry) {
            if (strcasecmp($entryId, trim($id)) === 0) {
                return $entry;
            }
        }

        return null;
    }

    public function render(KnowledgeEntry $entry): string
    {
        $assessment = KnowledgeFreshness::assess($entry, $this->resolver());

        $lines = [
            '# '.$entry->title,
            'id: '.$entry->id,
            'type: '.$entry->type->value,
            'status: '.$entry->status,
        ];

        if ($entry->about !== []) {
            $lines[] = 'about: '.implode(', ', $entry->about);
        }

        $freshness = 'freshness: '.$assessment['status'];

        foreach (['changed' => $assessment['drifted'], 'missing' => $assessment['broken']] as $label => $references) {
            if ($references !== []) {
                $freshness .= ' ('.$label.': '.implode(', ', $references).')';
            }
        }

        $lines[] = $freshness;

        if ($entry->type === KnowledgeType::Spec) {
            $lines = [...$lines, ...$this->coverage($entry)];
        }

        $body = trim($entry->body);

        if ($body !== '') {
            $clipped = TextClipper::clipAtLineBoundary($body, self::BODY_LIMIT);
            $lines[] = '';
            $lines[] = $clipped;

            if ($clipped !== $body) {
                $lines[] = TruncationNotice::line(
                    what: 'characters of the entry',
                    shown: mb_strlen($clipped),
                    total: mb_strlen($body),
                    retrieval: 'read the whole entry in '.SourcePathRelativizer::relativize($entry->path),
                );
            }
        }

        $lines[] = '';
        $lines[] = 'File: '.SourcePathRelativizer::relativize($entry->path);
        $lines[] = KnowledgeFreshness::trustLine($entry, $assessment['status']);

        return implode("\n", $lines);
    }

    /**
     * One line per entry about the item a reference names — matched through
     * the inventory, so an entry that names the class by FQCN still shows on
     * the card for its alias.
     *
     * @param  list<string>  $references  Every name of the item: alias, id, FQCN.
     * @return list<string>
     */
    public function aboutLines(array $references): array
    {
        $resolver = $this->resolver();
        $wanted = [];

        foreach ($references as $reference) {
            $wanted[strtolower($reference)] = true;
            $item = $resolver->resolve($reference);

            if ($item !== null) {
                $wanted[strtolower($item['id'])] = true;
            }
        }

        $matches = array_filter($this->entries(), static function (KnowledgeEntry $entry) use ($resolver, $wanted): bool {
            foreach ($entry->about as $reference) {
                $item = $resolver->resolve($reference);

                if (isset($wanted[strtolower($reference)]) || ($item !== null && isset($wanted[strtolower($item['id'])]))) {
                    return true;
                }
            }

            return false;
        });

        $lines = array_map($this->line(...), array_values(array_slice($matches, 0, self::ABOUT_LIMIT)));

        if (count($matches) > self::ABOUT_LIMIT) {
            $lines[] = TruncationNotice::line(
                what: 'knowledge entries',
                shown: self::ABOUT_LIMIT,
                total: count($matches),
                retrieval: 'call search-map with this class name for the rest',
            );
        }

        return $lines;
    }

    /**
     * The active rules that govern the item a reference names, one line
     * each, so an agent about to change the class sees its constraints.
     *
     * @param  list<string>  $references  Every name of the item: alias, id, FQCN.
     * @return list<string>
     */
    public function ruleLines(array $references): array
    {
        $item = null;

        foreach ($references as $reference) {
            $item ??= $this->resolver()->resolve($reference);
        }

        if ($item === null) {
            return [];
        }

        $lines = [];

        foreach ($this->entries() as $entry) {
            $rule = Rule::fromEntry($entry);

            if ($rule !== null && $rule->governs($item['fqcn'], $item['kind'], $item['axes'])) {
                $lines[] = sprintf('- %s · %s · must not reference: %s', $rule->id, $rule->title, RuleSelector::describe($rule->forbid));
            }
        }

        return array_slice($lines, 0, self::ABOUT_LIMIT);
    }

    /**
     * Entries whose id, title or body contains the query, case-insensitively,
     * with title hits ranked first.
     *
     * @return list<string>
     */
    public function search(string $query, int $limit): array
    {
        $needle = mb_strtolower(trim($query));

        if ($needle === '') {
            return [];
        }

        $scored = [];

        foreach ($this->entries() as $entry) {
            $score = match (true) {
                str_contains(mb_strtolower($entry->id.' '.$entry->title), $needle) => 2,
                str_contains(mb_strtolower($entry->body), $needle) => 1,
                default => 0,
            };

            if ($score > 0) {
                $scored[] = ['score' => $score, 'entry' => $entry];
            }
        }

        usort($scored, static fn (array $a, array $b): int => [$b['score'], $a['entry']->id] <=> [$a['score'], $b['entry']->id]);

        return array_map(
            fn (array $match): string => $this->line($match['entry']),
            array_slice($scored, 0, $limit),
        );
    }

    /**
     * Where a spec lives: the items bound to it, through its `about` list or
     * a #[\EtruscanSpec] in the code, and the test files tagged with its id.
     *
     * @return list<string>
     */
    private function coverage(KnowledgeEntry $entry): array
    {
        $implementedBy = [];

        foreach ($entry->about as $reference) {
            $item = $this->resolver()->resolve($reference);

            if ($item !== null) {
                $implementedBy[$item['id']] = true;
            }
        }

        foreach ($this->inventoryIndex->read(EtruscanConfig::vaultPath())['items'] ?? [] as $item) {
            if (in_array($entry->id, $item['specs'], true)) {
                $implementedBy[$item['id']] = true;
            }
        }

        $tests = ($this->specTestIndex)()[$entry->id] ?? [];

        return [
            'implemented by: '.($implementedBy === [] ? 'nothing bound yet' : implode(', ', array_slice(array_keys($implementedBy), 0, self::ABOUT_LIMIT))),
            'tested in: '.($tests === [] ? 'no test is tagged ->group(\''.$entry->id.'\') yet' : implode(', ', array_slice($tests, 0, self::ABOUT_LIMIT))),
        ];
    }

    private function line(KnowledgeEntry $entry): string
    {
        $status = KnowledgeFreshness::assess($entry, $this->resolver())['status'];

        return sprintf('- %s · %s · %s · %s · %s', $entry->id, $entry->type->value, $entry->title, $entry->provenance->value, $status);
    }

    /**
     * @return array<string, KnowledgeEntry>
     */
    private function entries(): array
    {
        return $this->entries ??= ($this->knowledgeBase)();
    }

    private function resolver(): ItemResolver
    {
        return $this->resolver ??= ItemResolver::fromInventory($this->inventoryIndex->read(EtruscanConfig::vaultPath()));
    }
}
