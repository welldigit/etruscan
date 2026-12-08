<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use Illuminate\Support\Facades\Log;
use PhpParser\Error;
use PhpParser\ParserFactory;
use Symfony\Component\Finder\Finder;
use WellDigit\Etruscan\Payloads\CheckFinding;
use WellDigit\Etruscan\Payloads\ScannedClass;

/**
 * @phpstan-import-type ClassFact from ClassFactVisitor
 */
#[\EtruscanNode('codebase-scanner')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('scan')]
final class CodebaseScanner
{
    /** @var list<string> Diagnostics from the most recent scan. */
    public array $issues = [];

    /** @var array<string, string> Hashes of the exact file contents parsed. */
    public array $sourceHashes = [];

    /** @var list<CheckFinding> Manifest problems from the most recent scan — classification, not evidence. */
    public array $manifestFindings = [];

    /** Content hash of the manifest the most recent scan was classified with, or 'none'. */
    public string $manifestHash = 'none';

    public function __construct(
        private readonly AxisAttributeReader $axisAttributeReader,
        private readonly ClassFactCollector $classFactCollector,
        private readonly ManifestLoader $manifestLoader,
        private readonly InventoryClassifier $inventoryClassifier,
    ) {}

    /**
     * @param  list<string>  $roots  Absolute directories to scan.
     * @return list<ScannedClass>
     */
    public function __invoke(array $roots): array
    {
        $this->issues = [];
        $this->sourceHashes = [];
        $this->manifestFindings = [];
        $this->manifestHash = 'none';

        foreach ($roots as $root) {
            if (! is_dir($root)) {
                $this->issues[] = 'Missing scan root: '.$root;
            }
        }

        $directories = array_values(array_filter($roots, is_dir(...)));

        if ($directories === []) {
            return [];
        }

        $parser = (new ParserFactory)->createForHostVersion();

        $scannedClasses = [];

        foreach (Finder::create()->files()->name('*.php')->in($directories)->sortByName() as $file) {
            $path = $file->getRealPath() !== false ? $file->getRealPath() : $file->getPathname();

            if (isset($this->sourceHashes[$path])) {
                continue;
            }

            $contents = $file->getContents();
            $this->sourceHashes[$path] = hash('sha256', $contents);

            try {
                $ast = $parser->parse($contents);
            } catch (Error $error) {
                $this->issues[] = 'Unparseable file: '.$path;
                Log::warning(sprintf(
                    'Etruscan: skipping unparseable file %s: %s',
                    $path,
                    $error->getMessage(),
                ));

                continue;
            }

            if ($ast === null) {
                continue;
            }

            $fileFacts = ($this->classFactCollector)($ast);

            foreach ($fileFacts['classes'] as $classFact) {
                $scannedClasses[] = $this->mapToScannedClass(
                    classFact: $classFact,
                    path: $path,
                    references: array_map(static fn ($evidence): string => $evidence->target, $classFact['evidence']),
                    source: substr($contents, $classFact['start'], $classFact['end'] - $classFact['start'] + 1),
                );
            }
        }

        return $this->classify($scannedClasses);
    }

    /**
     * Every scanned class becomes an inventory item: its kind resolved, and
     * the manifest's axes and landmarks applied on top of what its own
     * attributes say.
     *
     * @param  list<ScannedClass>  $scannedClasses
     * @return list<ScannedClass>
     */
    private function classify(array $scannedClasses): array
    {
        $manifest = ($this->manifestLoader)();
        $classified = ($this->inventoryClassifier)($scannedClasses, $manifest);

        $this->manifestFindings = $this->inventoryClassifier->findings;
        $this->manifestHash = $manifest->hash;

        return $classified;
    }

    /**
     * @param  ClassFact  $classFact
     * @param  list<string>  $references
     */
    private function mapToScannedClass(array $classFact, string $path, array $references, string $source): ScannedClass
    {
        $alias = null;

        /** @var array<string, list<string>> $axes */
        $axes = [];

        foreach ($classFact['attributes'] as $attribute) {
            if ($this->axisAttributeReader->isNodeAttribute($attribute['fqcn'])) {
                $alias = $attribute['args'][0] ?? $alias;

                continue;
            }

            if (isset($attribute['args'][0]) && $this->axisAttributeReader->isAxisAttribute($attribute['fqcn'])) {
                $axes[$this->axisAttributeReader->resolveAxisKey($attribute['fqcn'])][] = $attribute['args'][0];
            }
        }

        foreach ($axes as $key => $values) {
            $axes[$key] = array_values(array_unique($values));
        }

        return new ScannedClass(
            fqcn: $classFact['fqcn'],
            axes: $axes,
            references: array_values(array_unique($references)),
            sourcePath: $path,
            alias: $alias,
            extendsFqcn: $classFact['extends'],
            evidence: $classFact['evidence'],
            declaration: $classFact['declaration'],
            kind: $classFact['declaration'],
            surfaceHash: substr(hash('sha256', implode("\n", [...$classFact['surface'], ...$classFact['members']])), 0, 12),
            legacySurfaceHash: substr(hash('sha256', implode("\n", $classFact['surface'])), 0, 12),
            bodyHash: substr(hash('sha256', $classFact['fingerprint']), 0, 12),
            legacyBodyHash: substr(hash('sha256', $source), 0, 12),
            specs: array_values(array_unique($classFact['specs'])),
        );
    }
}
