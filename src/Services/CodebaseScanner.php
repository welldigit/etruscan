<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use Illuminate\Support\Facades\Log;
use PhpParser\Error;
use PhpParser\ParserFactory;
use Symfony\Component\Finder\Finder;
use WellDigit\Etruscan\Payloads\ScannedClass;

/**
 * Finds the classes that pages can be about, with the hashes that say when
 * one of them changed. Files are parsed, never loaded.
 *
 * @phpstan-import-type ClassFact from ClassFactVisitor
 */
final class CodebaseScanner
{
    /** @var list<string> Diagnostics from the most recent scan. */
    public array $issues = [];

    public function __construct(
        private readonly ClassFactCollector $classFactCollector,
        private readonly KindResolver $kindResolver,
    ) {}

    /**
     * @param  list<string>  $roots  Absolute directories to scan.
     * @return list<ScannedClass>
     */
    public function __invoke(array $roots): array
    {
        $this->issues = [];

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
        $seen = [];

        foreach (Finder::create()->files()->name('*.php')->in($directories)->sortByName() as $file) {
            $path = $file->getRealPath() !== false ? $file->getRealPath() : $file->getPathname();

            if (isset($seen[$path])) {
                continue;
            }

            $contents = $file->getContents();
            $seen[$path] = true;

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

        $kinds = ($this->kindResolver)($scannedClasses);

        return array_map(
            static fn (ScannedClass $scannedClass): ScannedClass => $scannedClass->withKind($kinds[strtolower($scannedClass->fqcn)]),
            $scannedClasses,
        );
    }

    /**
     * @param  ClassFact  $classFact
     * @param  list<string>  $references
     */
    private function mapToScannedClass(array $classFact, string $path, array $references, string $source): ScannedClass
    {
        return new ScannedClass(
            fqcn: $classFact['fqcn'],
            references: array_values(array_unique($references)),
            sourcePath: $path,
            extendsFqcn: $classFact['extends'],
            evidence: $classFact['evidence'],
            declaration: $classFact['declaration'],
            kind: $classFact['declaration'],
            surfaceHash: self::hash(implode("\n", [...$classFact['surface'], ...$classFact['members']])),
            bodyHash: self::hash($classFact['fingerprint']),
            legacyHashes: array_map(self::hash(...), [
                $classFact['legacy_fingerprint'],
                $source,
                implode("\n", $classFact['surface']),
            ]),
            specs: array_values(array_unique($classFact['specs'])),
        );
    }

    private static function hash(string $printed): string
    {
        return substr(hash('sha256', $printed), 0, 12);
    }
}
