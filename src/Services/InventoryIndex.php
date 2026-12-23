<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Payloads\ScannedClass;
use WellDigit\Etruscan\Utilities\ReportsDirectoryPreparer;
use WellDigit\Etruscan\Utilities\SourcePathRelativizer;

/**
 * The Code Inventory on disk: every scanned item with its kind, axes, alias
 * and outbound references, written to `{vault}/.reports/inventory.json`.
 *
 * It is machine-local and rebuilt by every generation, like the reference
 * index, so it never adds noise to a diff. Its schema uses no PHP-specific
 * shapes — typed item IDs, plain strings and lists — so a scanner for another
 * language can produce the same file and every reader keeps working.
 *
 * @phpstan-type InventoryItem array{id: string, fqcn: string, declaration: string, kind: string, alias: string|null, source: string, surface: string, legacy?: string, body: string, legacy_body?: string, specs: list<string>, axes: array<string, list<string>>, references: list<string>}
 * @phpstan-type InventoryData array{version: int, items: list<InventoryItem>}
 */
#[\EtruscanNode('inventory-index')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('inventory')]
final class InventoryIndex
{
    public const int VERSION = 2;

    public const string FILE_NAME = 'inventory.json';

    /** @var array{key: string, data: InventoryData|null}|null */
    private ?array $memo = null;

    /**
     * @param  list<ScannedClass>  $scannedClasses
     */
    public function write(string $vaultPath, array $scannedClasses): void
    {
        $idByFqcn = [];

        foreach ($scannedClasses as $scannedClass) {
            $idByFqcn[strtolower($scannedClass->fqcn)] = $scannedClass->itemId();
        }

        $items = [];

        foreach ($scannedClasses as $scannedClass) {
            $references = [];

            foreach ($scannedClass->references as $reference) {
                $id = $idByFqcn[strtolower(ltrim($reference, '\\'))] ?? null;

                if ($id !== null && $id !== $scannedClass->itemId()) {
                    $references[$id] = true;
                }
            }

            $references = array_keys($references);
            sort($references);

            $axes = $scannedClass->axes;
            ksort($axes);

            $items[] = [
                'id' => $scannedClass->itemId(),
                'fqcn' => $scannedClass->fqcn,
                'declaration' => $scannedClass->declaration,
                'kind' => $scannedClass->kind,
                'alias' => $scannedClass->alias,
                'source' => SourcePathRelativizer::relativize($scannedClass->sourcePath),
                'surface' => $scannedClass->surfaceHash,
                'legacy' => $scannedClass->legacySurfaceHash === '' ? $scannedClass->surfaceHash : $scannedClass->legacySurfaceHash,
                'body' => $scannedClass->bodyHash,
                'legacy_body' => $scannedClass->legacyBodyHash === '' ? $scannedClass->bodyHash : $scannedClass->legacyBodyHash,
                'specs' => $scannedClass->specs,
                'axes' => $axes,
                'references' => $references,
            ];
        }

        usort($items, static fn (array $first, array $second): int => strcmp($first['id'], $second['id']));

        ReportsDirectoryPreparer::prepare($vaultPath.'/.reports');
        File::replace(
            $this->path($vaultPath),
            json_encode(['version' => self::VERSION, 'items' => $items], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
            0666 & ~umask(),
        );
    }

    /**
     * @return InventoryData|null Null when absent, unreadable or of another version.
     */
    public function read(string $vaultPath): ?array
    {
        $path = $this->path($vaultPath);

        if (! File::isFile($path)) {
            return null;
        }

        clearstatcache(true, $path);
        $key = $path.'|'.filemtime($path).'|'.filesize($path).'|'.fileinode($path);

        if ($this->memo === null || $this->memo['key'] !== $key) {
            $this->memo = ['key' => $key, 'data' => $this->decode($path)];
        }

        return $this->memo['data'];
    }

    /**
     * Finds one item by its ID, FQCN or short class name. A short name shared
     * by several classes is ambiguous and finds nothing.
     *
     * @return InventoryItem|null
     */
    public function find(string $vaultPath, string $wanted): ?array
    {
        $data = $this->read($vaultPath);

        if ($data === null) {
            return null;
        }

        $wanted = strtolower(ltrim(trim($wanted), '\\'));
        $byShortName = [];

        foreach ($data['items'] as $item) {
            if (strtolower($item['id']) === $wanted || strtolower($item['fqcn']) === $wanted) {
                return $item;
            }

            $position = strrpos($item['fqcn'], '\\');
            $byShortName[strtolower($position === false ? $item['fqcn'] : substr($item['fqcn'], $position + 1))][] = $item;
        }

        $matches = $byShortName[$wanted] ?? [];

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * Items without a note whose FQCN or kind contains every word of the
     * query — the classes search would otherwise report as a miss.
     *
     * @return list<InventoryItem>
     */
    public function search(string $vaultPath, string $query, int $limit): array
    {
        $data = $this->read($vaultPath);
        $tokens = preg_split('/[\s\\\\_-]+/', strtolower($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($data === null || $tokens === [] || $limit <= 0) {
            return [];
        }

        $matches = [];

        foreach ($data['items'] as $item) {
            $haystack = strtolower($item['fqcn'].' '.$item['kind']);

            if ($item['alias'] === null && array_all($tokens, static fn (string $token): bool => str_contains($haystack, $token))) {
                $matches[] = $item;

                if (count($matches) === $limit) {
                    break;
                }
            }
        }

        return $matches;
    }

    /**
     * Items that reference the given item ID.
     *
     * @return list<string>
     */
    public function referencedBy(string $vaultPath, string $id): array
    {
        $data = $this->read($vaultPath);

        if ($data === null) {
            return [];
        }

        $callers = [];

        foreach ($data['items'] as $item) {
            if (in_array($id, $item['references'], true)) {
                $callers[] = $item['id'];
            }
        }

        return $callers;
    }

    /** @return InventoryData|null */
    private function decode(string $path): ?array
    {
        $data = json_decode(File::get($path), true);

        if (! is_array($data) || ($data['version'] ?? null) !== self::VERSION || ! is_array($data['items'] ?? null)) {
            return null;
        }

        foreach ($data['items'] as $item) {
            if (! is_array($item)
                || ! is_string($item['id'] ?? null)
                || ! is_string($item['fqcn'] ?? null)
                || ! is_string($item['kind'] ?? null)
                || ! is_string($item['source'] ?? null)
                || ! is_string($item['surface'] ?? null)
                || ! is_string($item['body'] ?? null)
                || ! is_array($item['specs'] ?? null)
                || ! is_array($item['axes'] ?? null)
                || ! is_array($item['references'] ?? null)) {
                return null;
            }
        }

        /** @var InventoryData $data */
        return $data;
    }

    private function path(string $vaultPath): string
    {
        return $vaultPath.'/.reports/'.self::FILE_NAME;
    }
}
