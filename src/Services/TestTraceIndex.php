<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use Illuminate\Support\Facades\File;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use Symfony\Component\Finder\Finder;
use WellDigit\Etruscan\Payloads\ScannedClass;
use WellDigit\Etruscan\Utilities\EtruscanConfig;
use WellDigit\Etruscan\Utilities\ReportsDirectoryPreparer;
use WellDigit\Etruscan\Utilities\SourcePathRelativizer;

/**
 * Which tests touch each inventory item. Two sources, both optional and both
 * cheap: the class names each test file mentions (a static read of the tests
 * folder), and line coverage per class from a Clover report when the project
 * produces one (`pest --coverage-clover`). Written to `.reports/traces.json`,
 * machine-local like the inventory.
 *
 * @phpstan-type TraceItem array{tests: list<string>, coverage: float|null}
 * @phpstan-type TraceData array{version: int, coverage_report: string|null, items: array<string, TraceItem>}
 */
#[\EtruscanNode('test-trace-index')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('evidence')]
final class TestTraceIndex
{
    public const string FILE_NAME = 'traces.json';

    public const int VERSION = 1;

    /** @var array{key: string, data: TraceData|null}|null */
    private ?array $memo = null;

    /**
     * @param  list<ScannedClass>  $scannedClasses
     * @return int Items with at least one test or a coverage figure.
     */
    public function write(string $vaultPath, array $scannedClasses): int
    {
        $idByFqcn = [];
        $idBySource = [];

        foreach ($scannedClasses as $scannedClass) {
            $idByFqcn[strtolower($scannedClass->fqcn)] = $scannedClass->itemId();
            $idBySource[$scannedClass->sourcePath][] = $scannedClass->itemId();
        }

        $tests = $this->testsByItem($idByFqcn);
        $reportPath = EtruscanConfig::coverageReport();
        $coverage = $reportPath === null ? [] : $this->coverage($reportPath, $idByFqcn, $idBySource);

        $items = [];

        foreach (array_unique([...array_keys($tests), ...array_keys($coverage)]) as $id) {
            $items[$id] = ['tests' => $tests[$id] ?? [], 'coverage' => $coverage[$id] ?? null];
        }

        ksort($items);

        ReportsDirectoryPreparer::prepare($vaultPath.'/.reports');
        File::replace(
            $this->path($vaultPath),
            json_encode([
                'version' => self::VERSION,
                'coverage_report' => $reportPath === null ? null : SourcePathRelativizer::relativize($reportPath),
                'items' => (object) $items,
            ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)."\n",
            0666 & ~umask(),
        );

        return count($items);
    }

    /**
     * @return TraceItem|null
     */
    public function item(string $vaultPath, string $id): ?array
    {
        return $this->read($vaultPath)['items'][$id] ?? null;
    }

    /**
     * @return TraceData|null
     */
    public function read(string $vaultPath): ?array
    {
        $path = $this->path($vaultPath);

        if (! File::isFile($path)) {
            return null;
        }

        clearstatcache(true, $path);
        $key = $path.'|'.filemtime($path).'|'.filesize($path);

        if ($this->memo === null || $this->memo['key'] !== $key) {
            $this->memo = ['key' => $key, 'data' => $this->decode($path)];
        }

        return $this->memo['data'];
    }

    /**
     * @param  array<string, string>  $idByFqcn
     * @return array<string, list<string>> Item id => test files that name the class.
     */
    private function testsByItem(array $idByFqcn): array
    {
        $path = EtruscanConfig::testsPath();

        if (! is_dir($path)) {
            return [];
        }

        $parser = (new ParserFactory)->createForHostVersion();
        $tests = [];

        foreach (Finder::create()->files()->name('*.php')->in($path)->sortByName() as $file) {
            try {
                $ast = $parser->parse($file->getContents());
            } catch (Error) {
                continue;
            }

            if ($ast === null) {
                continue;
            }

            $collector = new class extends NodeVisitorAbstract
            {
                /** @var array<string, true> */
                public array $names = [];

                public function enterNode(Node $node): ?int
                {
                    if ($node instanceof Name) {
                        $resolved = $node->getAttribute('resolvedName');
                        $name = $resolved instanceof Name ? $resolved->toString() : $node->toString();
                        $this->names[strtolower(ltrim($name, '\\'))] = true;
                    }

                    return null;
                }
            };

            $traverser = new NodeTraverser;
            $traverser->addVisitor(new NameResolver(null, ['replaceNodes' => false]));
            $traverser->addVisitor($collector);
            $traverser->traverse($ast);

            $relative = SourcePathRelativizer::relativize($file->getRealPath() ?: $file->getPathname());

            foreach (array_keys($collector->names) as $name) {
                if (isset($idByFqcn[$name])) {
                    $tests[$idByFqcn[$name]][] = $relative;
                }
            }
        }

        return $tests;
    }

    /**
     * Line coverage per item from a Clover report: the class element when
     * the report names it, otherwise its file's figure.
     *
     * @param  array<string, string>  $idByFqcn
     * @param  array<string, list<string>>  $idBySource
     * @return array<string, float>
     */
    private function coverage(string $reportPath, array $idByFqcn, array $idBySource): array
    {
        if (! File::isFile($reportPath)) {
            return [];
        }

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string(File::get($reportPath));
        libxml_use_internal_errors($previous);

        if ($xml === false) {
            return [];
        }

        $coverage = [];

        foreach ($xml->xpath('//file') ?: [] as $file) {
            $fileName = (string) $file['name'];
            $real = realpath($fileName);

            foreach ($idBySource[$real === false ? $fileName : $real] ?? [] as $id) {
                $coverage[$id] ??= $this->percent($file->metrics);
            }

            foreach ($file->class as $class) {
                $id = $idByFqcn[strtolower(ltrim((string) $class['name'], '\\'))] ?? null;

                if ($id !== null) {
                    $coverage[$id] = $this->percent($class->metrics);
                }
            }
        }

        return array_filter($coverage, static fn (?float $percent): bool => $percent !== null);
    }

    private function percent(?\SimpleXMLElement $metrics): ?float
    {
        if ($metrics === null) {
            return null;
        }

        $statements = (int) $metrics['statements'];

        return $statements === 0 ? null : round(100 * (int) $metrics['coveredstatements'] / $statements, 1);
    }

    /** @return TraceData|null */
    private function decode(string $path): ?array
    {
        $data = json_decode(File::get($path), true);

        if (! is_array($data) || ($data['version'] ?? null) !== self::VERSION || ! is_array($data['items'] ?? null)) {
            return null;
        }

        foreach ($data['items'] as $item) {
            if (! is_array($item) || ! is_array($item['tests'] ?? null) || ! (is_float($item['coverage'] ?? null) || is_int($item['coverage'] ?? null) || ($item['coverage'] ?? null) === null)) {
                return null;
            }
        }

        /** @var TraceData $data */
        return $data;
    }

    private function path(string $vaultPath): string
    {
        return $vaultPath.'/.reports/'.self::FILE_NAME;
    }
}
