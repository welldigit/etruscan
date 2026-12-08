<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use Composer\Autoload\ClassLoader;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use Throwable;

/**
 * The parents, interfaces and traits of a class outside the scan — a vendor
 * base such as Illuminate\Foundation\Auth\User — read from its source file,
 * which Composer's autoloader locates. The file is parsed, never loaded, so
 * a vendor class with a missing optional dependency cannot break the scan.
 */
#[\EtruscanNode('vendor-ancestry')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('inventory')]
final class VendorAncestry
{
    /** How far up a vendor chain to follow; real hierarchies stop well before. */
    private const int MAX_DEPTH = 12;

    /** @var array<string, list<string>> Lower-cased FQCN => direct parents, interfaces and traits. */
    private array $direct = [];

    private ?Parser $parser = null;

    /**
     * @param  (\Closure(string): (string|false|null))|null  $fileFinder  Locates a class's file; Composer's loaders by default.
     */
    public function __construct(private readonly ?\Closure $fileFinder = null) {}

    /**
     * Every type reachable from the given one, itself excluded.
     *
     * @return array<string, true> Lower-cased FQCNs.
     */
    public function of(string $fqcn): array
    {
        $ancestry = [];
        $queue = [[ltrim($fqcn, '\\'), 0]];

        while ($queue !== []) {
            [$current, $depth] = array_shift($queue);

            if ($depth >= self::MAX_DEPTH) {
                continue;
            }

            foreach ($this->direct($current) as $type) {
                $key = strtolower($type);

                if (! isset($ancestry[$key])) {
                    $ancestry[$key] = true;
                    $queue[] = [$type, $depth + 1];
                }
            }
        }

        return $ancestry;
    }

    /**
     * @return list<string>
     */
    private function direct(string $fqcn): array
    {
        $key = strtolower($fqcn);

        if (isset($this->direct[$key])) {
            return $this->direct[$key];
        }

        $this->direct[$key] = [];
        $file = $this->find($fqcn);

        if ($file === null) {
            return [];
        }

        try {
            $contents = @file_get_contents($file);
            $ast = $contents === false ? null : ($this->parser ??= (new ParserFactory)->createForHostVersion())->parse($contents);
        } catch (Throwable) {
            return [];
        }

        if ($ast === null) {
            return [];
        }

        $traverser = new NodeTraverser;
        $traverser->addVisitor(new NameResolver);
        /** @var array<Stmt> $ast */
        $ast = $traverser->traverse($ast);

        $declaration = (new NodeFinder)->findFirst($ast, static fn ($node): bool => $node instanceof ClassLike
            && $node->namespacedName !== null
            && strcasecmp($node->namespacedName->toString(), $fqcn) === 0);

        if (! $declaration instanceof ClassLike) {
            return [];
        }

        $names = match (true) {
            $declaration instanceof Class_ => [...($declaration->extends instanceof Name ? [$declaration->extends] : []), ...$declaration->implements],
            $declaration instanceof Interface_ => $declaration->extends,
            default => [],
        };

        foreach ($declaration->stmts as $statement) {
            if ($statement instanceof TraitUse) {
                $names = [...$names, ...$statement->traits];
            }
        }

        return $this->direct[$key] = array_values(array_map(static fn (Name $name): string => $name->toString(), $names));
    }

    private function find(string $fqcn): ?string
    {
        if ($this->fileFinder !== null) {
            $file = ($this->fileFinder)($fqcn);

            return is_string($file) && $file !== '' ? $file : null;
        }

        if (! class_exists(ClassLoader::class, false)) {
            return null;
        }

        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $file = $loader->findFile($fqcn);

            if (is_string($file)) {
                return $file;
            }
        }

        return null;
    }
}
