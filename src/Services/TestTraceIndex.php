<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use Illuminate\Support\Facades\File;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Attribute;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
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
 * cheap: a static read of the test files, and line coverage per class from a
 * Clover report when the project produces one (`pest --coverage-clover`).
 * Written to `.reports/traces.json`, machine-local like the inventory.
 *
 * The static read tells two things apart. A *dedicated* test mirrors the
 * class (`tests/**\/SuggestionAcceptControllerTest.php` for
 * SuggestionAcceptController, which also covers a controller its test only
 * reaches through a route) or declares it with covers()/#[CoversClass].
 * Every other test file that names the class merely *mentions* it: a model
 * that each test creates is mentioned by a hundred files and tested by none.
 * Only `*Test.php` files count, so helpers such as tests/Pest.php and
 * TestCase.php never make a class look tested.
 *
 * Names alone miss most feature tests: a page test calls
 * `route('monitors.index')` or `->get('/monitors')` and never names the
 * controller. So a test that requests a route is *routed* to the route's
 * controller, read from the app's router. And when the project writes a
 * PHP coverage report (`--coverage-php`), which records the tests that ran
 * each line, every class is tied to the test files that actually *executed*
 * it, whatever they are called.
 *
 * @phpstan-type TraceItem array{tests: list<string>, direct: list<string>, routed: list<string>, executed: list<string>, coverage: float|null}
 * @phpstan-type TraceData array{version: int, coverage_report: string|null, test_coverage_report: string|null, items: array<string, TraceItem>}
 */
#[\EtruscanNode('test-trace-index')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('evidence')]
final class TestTraceIndex
{
    public const string FILE_NAME = 'traces.json';

    public const int VERSION = 3;

    /** Request helpers whose first argument is the path: $this->get('/x'), get('/x') in Pest, visit('/x'). */
    public const array PATH_FIRST = ['get', 'post', 'put', 'patch', 'delete', 'options', 'getjson', 'postjson', 'putjson', 'patchjson', 'deletejson', 'optionsjson', 'visit', 'from'];

    /** Request helpers whose second argument is the path: $this->json('POST', '/x'), call('GET', '/x'). */
    public const array PATH_SECOND = ['json', 'call'];

    /** First folders under the tests root that name a suite rather than a namespace. */
    private const array SUITE_FOLDERS = ['unit', 'feature', 'integration', 'functional', 'browser', 'arch', 'e2e', 'acceptance'];

    /** Test folders that may be missing from a class's namespace before its name no longer counts as a mirror. */
    private const int FOREIGN_FOLDERS_ALLOWED = 1;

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

        ['tests' => $tests, 'direct' => $direct, 'routed' => $routed, 'files' => $testFiles] = $this->testsByItem($idByFqcn);
        $reportPath = EtruscanConfig::coverageReport();
        $coverage = $reportPath === null ? [] : $this->coverage($reportPath, $idByFqcn, $idBySource);
        $testReportPath = EtruscanConfig::testCoverageReport();
        $executed = $testReportPath === null ? [] : $this->executed($testReportPath, $idBySource, $testFiles);

        $items = [];

        foreach (array_unique([...array_keys($tests), ...array_keys($direct), ...array_keys($routed), ...array_keys($executed), ...array_keys($coverage)]) as $id) {
            $directTests = $this->sorted($direct[$id] ?? []);
            $routedTests = array_values(array_diff($this->sorted($routed[$id] ?? []), $directTests));
            $executedTests = $this->sorted($executed[$id] ?? []);
            $items[$id] = [
                'tests' => $this->sorted([...$directTests, ...$routedTests, ...($tests[$id] ?? []), ...$executedTests]),
                'direct' => $directTests,
                'routed' => $routedTests,
                'executed' => $executedTests,
                'coverage' => $coverage[$id] ?? null,
            ];
        }

        ksort($items);

        ReportsDirectoryPreparer::prepare($vaultPath.'/.reports');
        File::replace(
            $this->path($vaultPath),
            json_encode([
                'version' => self::VERSION,
                'coverage_report' => $reportPath === null ? null : SourcePathRelativizer::relativize($reportPath),
                'test_coverage_report' => $testReportPath === null ? null : SourcePathRelativizer::relativize($testReportPath),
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
     * @return array{tests: array<string, list<string>>, direct: array<string, list<string>>, routed: array<string, list<string>>, files: array<string, string>} Item id => test files that name the class, those dedicated to it, and those that request its route; plus each test file by its lower-cased path under the tests root, without .php and with backslashes.
     */
    private function testsByItem(array $idByFqcn): array
    {
        $path = EtruscanConfig::testsPath();

        if (! is_dir($path)) {
            return ['tests' => [], 'direct' => [], 'routed' => [], 'files' => []];
        }

        $routes = EtruscanConfig::linkRoutes() ? RouteTargets::fromRouter() : new RouteTargets;
        $routed = [];
        $files = [];

        $idsByShortName = [];

        foreach ($idByFqcn as $fqcn => $id) {
            $position = strrpos($fqcn, '\\');
            $idsByShortName[$position === false ? $fqcn : substr($fqcn, $position + 1)][$fqcn] = $id;
        }

        $parser = (new ParserFactory)->createForHostVersion();
        $tests = [];
        $direct = [];

        foreach (Finder::create()->files()->name('*Test.php')->in($path)->sortByName() as $file) {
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

                /** @var array<string, true> Classes named in covers(), mutates() or #[CoversClass]. */
                public array $covered = [];

                /** @var array<string, true> Route names passed to route() or to_route(). */
                public array $routeNames = [];

                /** @var array<string, true> Paths passed to request helpers; run-time parts are NUL bytes. */
                public array $paths = [];

                public function enterNode(Node $node): ?int
                {
                    if ($node instanceof Name) {
                        $this->names[$this->nameOf($node)] = true;
                    }

                    $this->collectRequest($node);

                    $args = match (true) {
                        $node instanceof FuncCall && $node->name instanceof Name && in_array(strtolower($node->name->getLast()), ['covers', 'mutates'], true) => $node->args,
                        $node instanceof Attribute && in_array(strtolower($node->name->getLast()), ['coversclass', 'covers'], true) => $node->args,
                        default => [],
                    };

                    foreach ($args as $arg) {
                        if ($arg instanceof Arg && $arg->value instanceof ClassConstFetch && $arg->value->class instanceof Name) {
                            $this->covered[$this->nameOf($arg->value->class)] = true;
                        }
                    }

                    return null;
                }

                private function collectRequest(Node $node): void
                {
                    if (! $node instanceof FuncCall && ! $node instanceof MethodCall) {
                        return;
                    }

                    $name = $node->name instanceof Name ? $node->name->getLast() : ($node->name instanceof Identifier ? $node->name->toString() : null);

                    if ($name === null) {
                        return;
                    }

                    $name = strtolower($name);
                    $args = array_values(array_filter($node->args, static fn (mixed $arg): bool => $arg instanceof Arg));

                    if ($node instanceof FuncCall && in_array($name, ['route', 'to_route'], true) && isset($args[0]) && $args[0]->value instanceof String_) {
                        $this->routeNames[$args[0]->value->value] = true;

                        return;
                    }

                    $position = match (true) {
                        in_array($name, TestTraceIndex::PATH_FIRST, true) => 0,
                        in_array($name, TestTraceIndex::PATH_SECOND, true) => 1,
                        default => null,
                    };

                    $path = $position === null || ! isset($args[$position]) ? null : $this->literal($args[$position]->value);

                    if ($path !== null && str_starts_with(ltrim($path), '/')) {
                        $this->paths[$path] = true;
                    }
                }

                /**
                 * A path as far as the source spells it: literal text kept,
                 * interpolated and concatenated expressions as a NUL byte.
                 */
                private function literal(Expr $expr): ?string
                {
                    return match (true) {
                        $expr instanceof String_ => $expr->value,
                        $expr instanceof InterpolatedString => implode('', array_map(
                            static fn (Node $part): string => $part instanceof InterpolatedStringPart ? $part->value : "\0",
                            $expr->parts,
                        )),
                        $expr instanceof Concat => ($this->literal($expr->left) ?? "\0").($this->literal($expr->right) ?? "\0"),
                        default => null,
                    };
                }

                private function nameOf(Name $name): string
                {
                    $resolved = $name->getAttribute('resolvedName');

                    return strtolower(ltrim($resolved instanceof Name ? $resolved->toString() : $name->toString(), '\\'));
                }
            };

            $traverser = new NodeTraverser;
            $traverser->addVisitor(new NameResolver(null, ['replaceNodes' => false]));
            $traverser->addVisitor($collector);
            $traverser->traverse($ast);

            $relative = SourcePathRelativizer::relativize($file->getRealPath() ?: $file->getPathname());
            $files[strtolower(str_replace('/', '\\', substr($file->getRelativePathname(), 0, -strlen('.php'))))] = $relative;

            foreach ([...array_map($routes->forName(...), array_map(strval(...), array_keys($collector->routeNames))), ...array_map($routes->forPath(...), array_map(strval(...), array_keys($collector->paths)))] as $controller) {
                if ($controller !== null && isset($idByFqcn[$controller])) {
                    $routed[$idByFqcn[$controller]][] = $relative;
                }
            }

            foreach (array_keys($collector->names) as $name) {
                if (isset($idByFqcn[$name])) {
                    $tests[$idByFqcn[$name]][] = $relative;
                }
            }

            foreach (array_keys($collector->covered) as $name) {
                if (isset($idByFqcn[$name])) {
                    $direct[$idByFqcn[$name]][] = $relative;
                }
            }

            foreach ($this->mirrored($file->getRelativePathname(), $idsByShortName) as $id) {
                $direct[$id][] = $relative;
            }
        }

        return ['tests' => $tests, 'direct' => $direct, 'routed' => $routed, 'files' => $files];
    }

    /**
     * The test files that executed each item, from a PHP coverage report:
     * the serialized coverage object `--coverage-php` writes, whose line
     * data lists the tests that ran every line. Test ids name a test class
     * (`P\Tests\Feature\MonitorTest::…` for Pest, the PHPUnit class
     * otherwise), matched to a test file by the longest tail of the class
     * name that is a test file's path under the tests root. The report is
     * read through its public methods only, so any php-code-coverage version
     * that has getData()->lineCoverage() works.
     *
     * @param  array<string, list<string>>  $idBySource
     * @param  array<string, string>  $testFiles  Lower-cased path under the tests root, backslashed, without .php => app-relative test file.
     * @return array<string, list<string>>
     */
    private function executed(string $reportPath, array $idBySource, array $testFiles): array
    {
        if (! File::isFile($reportPath)) {
            return [];
        }

        try {
            $report = (static fn (string $path): mixed => require $path)($reportPath);
            $lines = is_object($report) && method_exists($report, 'getData') ? $report->getData() : null;
            $lines = is_object($lines) && method_exists($lines, 'lineCoverage') ? $lines->lineCoverage() : null;
        } catch (\Throwable) {
            return [];
        }

        if (! is_array($lines)) {
            return [];
        }

        $executed = [];
        $fileByTest = [];

        foreach ($lines as $sourceFile => $byLine) {
            $real = is_string($sourceFile) ? (realpath($sourceFile) ?: $sourceFile) : null;
            $ids = $real === null ? [] : ($idBySource[$real] ?? []);

            if ($ids === [] || ! is_array($byLine)) {
                continue;
            }

            $tests = [];

            foreach ($byLine as $testIds) {
                foreach (is_array($testIds) ? $testIds : [] as $testId) {
                    if (is_string($testId)) {
                        $tests[$testId] = true;
                    }
                }
            }

            foreach (array_keys($tests) as $testId) {
                $testFile = $fileByTest[$testId] ??= $this->testFileOf((string) $testId, $testFiles);

                if ($testFile === null) {
                    continue;
                }

                foreach ($ids as $id) {
                    $executed[$id][] = $testFile;
                }
            }
        }

        return $executed;
    }

    /**
     * @param  array<string, string>  $testFiles
     */
    private function testFileOf(string $testId, array $testFiles): ?string
    {
        $segments = explode('\\', strtolower(ltrim(explode('::', $testId, 2)[0], '\\')));

        for ($start = 0; $start < count($segments); $start++) {
            $key = implode('\\', array_slice($segments, $start));

            if (isset($testFiles[$key])) {
                return $testFiles[$key];
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $files
     * @return list<string>
     */
    private function sorted(array $files): array
    {
        $files = array_values(array_unique($files));
        sort($files);

        return $files;
    }

    /**
     * The items a test file mirrors by name: `FooTest.php` for a class `Foo`,
     * as long as the test's folders do not place it elsewhere. The folders
     * under the tests root, past a suite folder such as `Unit` or `Feature`,
     * must all appear in the class's namespace but one: `Feature/Http/
     * FooTest.php` still mirrors `App\Controllers\Foo`, while `Feature/Admin/
     * Pages/PlanTest.php`, a page test, does not mirror the enum
     * `App\Billing\Enums\Plan`. When several classes qualify,
     * the one whose namespace the folders show best counts, and on a tie the
     * shallower one.
     *
     * @param  string  $relativePath  The test file, relative to the tests root.
     * @param  array<string, array<string, string>>  $idsByShortName  Lower-cased short name => lower-cased FQCN => item id.
     * @return list<string>
     */
    private function mirrored(string $relativePath, array $idsByShortName): array
    {
        $relativePath = str_replace('\\', '/', $relativePath);
        $candidates = $idsByShortName[strtolower(substr(basename($relativePath), 0, -strlen('Test.php')))] ?? [];
        $directory = dirname($relativePath);
        $folders = $directory === '.' ? [] : array_map(strtolower(...), explode('/', $directory));

        if ($folders !== [] && in_array($folders[0], self::SUITE_FOLDERS, true)) {
            array_shift($folders);
        }

        $best = [];
        $bestScore = null;

        foreach ($candidates as $fqcn => $id) {
            $segments = explode('\\', $fqcn);
            array_pop($segments);

            if (count(array_diff($folders, $segments)) > self::FOREIGN_FOLDERS_ALLOWED) {
                continue;
            }

            // Namespace segments the folders show win; then the shallower class.
            $score = 100 * count(array_intersect($segments, $folders)) - count($segments);

            if ($bestScore === null || $score > $bestScore) {
                [$best, $bestScore] = [[$id], $score];
            } elseif ($score === $bestScore) {
                $best[] = $id;
            }
        }

        return $best;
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
            if (! is_array($item) || ! is_array($item['tests'] ?? null) || ! is_array($item['direct'] ?? null) || ! is_array($item['routed'] ?? null) || ! is_array($item['executed'] ?? null) || ! (is_float($item['coverage'] ?? null) || is_int($item['coverage'] ?? null) || ($item['coverage'] ?? null) === null)) {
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
