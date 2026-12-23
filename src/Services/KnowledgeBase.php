<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use Symfony\Component\Finder\Finder;
use WellDigit\Etruscan\Enums\KnowledgeType;
use WellDigit\Etruscan\Enums\Provenance;
use WellDigit\Etruscan\Payloads\KnowledgeEntry;
use WellDigit\Etruscan\Utilities\EtruscanConfig;

/**
 * Reads the knowledge folder: every markdown file with an `id` and a known
 * `type` in its frontmatter is an entry. Files that are not entries — a
 * README, a draft without frontmatter — are reported as problems only when
 * they look like they meant to be one.
 */
#[\EtruscanNode('knowledge-base')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('knowledge')]
final class KnowledgeBase
{
    /** @var list<string> Problems from the most recent read: bad types, duplicate ids, missing fields. */
    public array $problems = [];

    public function __construct(private readonly FrontmatterParser $frontmatterParser) {}

    /**
     * @return array<string, KnowledgeEntry> Entries keyed by id, sorted by id.
     */
    public function __invoke(?string $path = null): array
    {
        $this->problems = [];
        $path ??= EtruscanConfig::knowledgePath();

        if (! is_dir($path)) {
            return [];
        }

        $entries = [];

        foreach (Finder::create()->files()->name('*.md')->in($path)->sortByName() as $file) {
            $filePath = $file->getRealPath() ?: $file->getPathname();
            $entry = $this->parse($file->getContents(), $filePath);

            if ($entry === null) {
                continue;
            }

            if (isset($entries[$entry->id])) {
                $this->problems[] = sprintf('Knowledge id [%s] is used by two files: %s and %s.', $entry->id, $entries[$entry->id]->path, $filePath);

                continue;
            }

            $entries[$entry->id] = $entry;
        }

        ksort($entries);

        return $entries;
    }

    private function parse(string $content, string $path): ?KnowledgeEntry
    {
        $parsed = ($this->frontmatterParser)($content);

        if ($parsed === null) {
            return null;
        }

        $frontmatter = $parsed['frontmatter'];
        $id = $frontmatter['id'] ?? null;
        $typeValue = $frontmatter['type'] ?? null;

        if (! is_string($id) && ! is_string($typeValue)) {
            return null;
        }

        // A generated note: a map grouped by an axis with a value `knowledge`
        // writes its notes to the same folder, and a custom axis may be `type`.
        if (array_key_exists(EtruscanConfig::markerKey(), $frontmatter)) {
            return null;
        }

        if (! is_string($id) || $id === '') {
            $this->problems[] = sprintf('Knowledge file %s has a type but no id.', $path);

            return null;
        }

        $type = is_string($typeValue) ? KnowledgeType::tryFrom($typeValue) : null;

        if ($type === null) {
            $this->problems[] = sprintf(
                'Knowledge [%s] in %s has type [%s]; expected one of: %s.',
                $id,
                $path,
                is_string($typeValue) ? $typeValue : '',
                implode(', ', KnowledgeType::values()),
            );

            return null;
        }

        $provenanceValue = $frontmatter['provenance'] ?? Provenance::Human->value;
        $provenance = is_string($provenanceValue) ? Provenance::tryFrom($provenanceValue) : null;

        if ($provenance === null) {
            $this->problems[] = sprintf('Knowledge [%s] has an unknown provenance; expected human, agent-proposed or human-approved. Treated as agent-proposed.', $id);
            $provenance = Provenance::AgentProposed;
        }

        return new KnowledgeEntry(
            id: $id,
            type: $type,
            title: $this->string($frontmatter['title'] ?? null),
            status: $this->string($frontmatter['status'] ?? null) ?: 'active',
            about: $this->list($frontmatter['about'] ?? []),
            provenance: $provenance,
            witness: $this->map($frontmatter['witness'] ?? []),
            body: trim($parsed['body']),
            frontmatter: $frontmatter,
            path: $path,
            strict: in_array($this->string($frontmatter['strict'] ?? null), ['true', 'yes', '1'], true),
        );
    }

    private function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * @return list<string>
     */
    private function list(mixed $value): array
    {
        if (is_string($value)) {
            return $value === '' ? [] : [$value];
        }

        return is_array($value) && array_is_list($value)
            ? array_values(array_filter($value, static fn (mixed $item): bool => is_string($item) && $item !== ''))
            : [];
    }

    /**
     * @return array<string, string>
     */
    private function map(mixed $value): array
    {
        if (! is_array($value) || array_is_list($value)) {
            return [];
        }

        return array_filter($value, is_string(...));
    }
}
