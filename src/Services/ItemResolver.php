<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use WellDigit\Etruscan\Payloads\KnowledgeEntry;
use WellDigit\Etruscan\Payloads\ScannedClass;

/**
 * Finds the code an entry is linked to, and its current witness hashes. A
 * link comes from either side: a reference in the entry's `about` list — an
 * FQCN, `class:FQCN`, a unique short class name, or `config:file.key` — or
 * `#[\EtruscanSpec('entry-id')]` on the class or one of its methods. Config
 * keys are read from the file on each call (see ConfigItemReader).
 *
 * @phpstan-type ResolvedItem array{id: string, fqcn: string, source: string, surface: string, body: string, legacy: list<string>}
 */
final readonly class ItemResolver
{
    /**
     * @param  array<string, ResolvedItem>  $byKey  Lower-cased id, FQCN and unique short name => item.
     * @param  array<string, list<string>>  $declared  Entry id => FQCNs that name it with #[\EtruscanSpec].
     */
    private function __construct(private array $byKey, private array $declared) {}

    /**
     * @param  list<ScannedClass>  $scannedClasses
     */
    public static function fromScan(array $scannedClasses): self
    {
        $byKey = [];
        $shortNames = [];
        $declared = [];

        foreach ($scannedClasses as $class) {
            $item = [
                'id' => $class->itemId(),
                'fqcn' => $class->fqcn,
                'source' => $class->sourcePath,
                'surface' => $class->surfaceHash,
                'body' => $class->bodyHash,
                'legacy' => $class->legacyHashes,
            ];

            $byKey[strtolower($item['id'])] = $item;
            $byKey[strtolower($item['fqcn'])] = $item;
            $shortNames[strtolower(class_basename($class->fqcn))][] = $item;

            foreach ($class->specs as $entryId) {
                $declared[$entryId][] = $class->fqcn;
            }
        }

        foreach ($shortNames as $shortName => $matches) {
            if (count($matches) === 1) {
                $byKey[$shortName] ??= $matches[0];
            }
        }

        return new self($byKey, $declared);
    }

    /**
     * Every reference an entry is linked to: its `about` list as written,
     * then the classes that name it with the attribute and are not in that
     * list already.
     *
     * @return list<string>
     */
    public function links(KnowledgeEntry $entry): array
    {
        $listed = [];

        foreach ($entry->about as $reference) {
            $listed[$this->resolve($reference)['fqcn'] ?? $reference] = true;
        }

        return [
            ...$entry->about,
            ...array_values(array_filter(
                $this->declared[$entry->id] ?? [],
                static fn (string $fqcn): bool => ! isset($listed[$fqcn]),
            )),
        ];
    }

    /**
     * @return array<string, list<string>> Entry id => FQCNs that name it with #[\EtruscanSpec].
     */
    public function declared(): array
    {
        return $this->declared;
    }

    /**
     * @return ResolvedItem|null
     */
    public function resolve(string $reference): ?array
    {
        return $this->byKey[strtolower(ltrim(trim($reference), '\\'))] ?? ConfigItemReader::item($reference);
    }

    /**
     * The hash a witness records for this item: its public surface, or its
     * whole body for a strict entry.
     */
    public function hash(string $reference, bool $strict): ?string
    {
        $item = $this->resolve($reference);

        if ($item === null) {
            return null;
        }

        return $strict ? $item['body'] : $item['surface'];
    }

    /**
     * Whether a witness that no longer matches was stamped for the same code
     * under another hashing: the entry switched between surface and strict
     * mode, or an earlier version of Etruscan stamped it. Such a witness says
     * nothing about drift, so it is restamped rather than reported.
     */
    public function restampable(string $reference, bool $strict, string $witness): bool
    {
        $item = $this->resolve($reference);

        if ($item === null || $witness === $this->hash($reference, $strict)) {
            return false;
        }

        return in_array($witness, [$item['surface'], $item['body'], ...$item['legacy']], true);
    }
}
