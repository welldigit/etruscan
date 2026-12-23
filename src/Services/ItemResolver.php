<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use WellDigit\Etruscan\Payloads\ScannedClass;

/**
 * Resolves the references knowledge uses for inventory items — an alias,
 * `class:FQCN`, a bare FQCN or a unique short class name — to the item and
 * its current witness hashes. Built from a fresh scan during generation and
 * checks, or from the inventory file inside the map tools. A `config:file.key`
 * reference resolves to the config key it names, read from the file on each
 * call (see ConfigItemReader).
 *
 * @phpstan-import-type InventoryData from InventoryIndex
 *
 * @phpstan-type ResolvedItem array{id: string, fqcn: string, alias: string|null, kind: string, axes: array<string, list<string>>, source: string, surface: string, legacy: string, body: string, legacy_body: string}
 */
#[\EtruscanNode('item-resolver')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('knowledge')]
final readonly class ItemResolver
{
    /**
     * @param  array<string, ResolvedItem>  $byKey  Lower-cased id, FQCN, alias and unique short name => item.
     */
    private function __construct(private array $byKey) {}

    /**
     * @param  list<ScannedClass>  $scannedClasses
     */
    public static function fromScan(array $scannedClasses): self
    {
        return self::index(array_map(static fn (ScannedClass $class): array => [
            'id' => $class->itemId(),
            'fqcn' => $class->fqcn,
            'alias' => $class->alias,
            'kind' => $class->kind,
            'axes' => $class->axes,
            'source' => $class->sourcePath,
            'surface' => $class->surfaceHash,
            'legacy' => $class->legacySurfaceHash === '' ? $class->surfaceHash : $class->legacySurfaceHash,
            'body' => $class->bodyHash,
            'legacy_body' => $class->legacyBodyHash === '' ? $class->bodyHash : $class->legacyBodyHash,
        ], $scannedClasses));
    }

    /**
     * @param  InventoryData|null  $inventory
     */
    public static function fromInventory(?array $inventory): self
    {
        return self::index(array_map(static fn (array $item): array => [
            'id' => $item['id'],
            'fqcn' => $item['fqcn'],
            'alias' => $item['alias'],
            'kind' => $item['kind'],
            'axes' => $item['axes'],
            'source' => $item['source'],
            'surface' => $item['surface'],
            'legacy' => $item['legacy'] ?? $item['surface'],
            'body' => $item['body'],
            'legacy_body' => $item['legacy_body'] ?? $item['body'],
        ], $inventory['items'] ?? []));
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
     * mode, the witness predates the surface covering constants, enum cases
     * and properties, or a strict witness hashed the raw source bytes before
     * the body hash learnt to ignore formatting and local renames. Such a witness says nothing about drift, so generation
     * restamps it rather than check reporting the code as changed.
     */
    public function restampable(string $reference, bool $strict, string $witness): bool
    {
        $item = $this->resolve($reference);

        if ($item === null || $witness === $this->hash($reference, $strict)) {
            return false;
        }

        $equivalents = $strict
            ? [$item['surface'], $item['legacy'], $item['legacy_body']]
            : [$item['body'], $item['legacy'], $item['legacy_body']];

        return in_array($witness, $equivalents, true);
    }

    /**
     * @param  list<ResolvedItem>  $items
     */
    private static function index(array $items): self
    {
        $byKey = [];
        $shortNames = [];

        foreach ($items as $item) {
            $byKey[strtolower($item['id'])] = $item;
            $byKey[strtolower($item['fqcn'])] = $item;

            if ($item['alias'] !== null) {
                $byKey[strtolower($item['alias'])] = $item;
            }

            $position = strrpos($item['fqcn'], '\\');
            $shortNames[strtolower($position === false ? $item['fqcn'] : substr($item['fqcn'], $position + 1))][] = $item;
        }

        foreach ($shortNames as $shortName => $matches) {
            if (count($matches) === 1) {
                $byKey[$shortName] ??= $matches[0];
            }
        }

        return new self($byKey);
    }
}
