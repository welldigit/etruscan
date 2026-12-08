<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use PhpParser\Node;
use PhpParser\Node\Attribute;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Instanceof_;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\Node\Stmt\TraitUseAdaptation;
use PhpParser\Node\UnionType;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;
use WellDigit\Etruscan\Attributes\EtruscanSpec;
use WellDigit\Etruscan\Payloads\ReferenceEvidence;

/**
 * @phpstan-type ClassFact array{fqcn: string, declaration: string, start: int, end: int, surface: list<string>, members: list<string>, specs: list<string>, fingerprint: string, extends: string|null, attributes: list<array{fqcn: string, args: list<string>}>, evidence: list<ReferenceEvidence>}
 */
#[\EtruscanNode('class-fact-visitor')]
#[\EtruscanLayer('visitor')]
#[\EtruscanContext('scan')]
final class ClassFactVisitor extends NodeVisitorAbstract
{
    /**
     * @var list<string>
     */
    public array $references = [];

    /**
     * @var list<ClassFact>
     */
    public array $classes = [];

    /** @var list<int|null> Named class index, or null inside an anonymous class. */
    private array $classStack = [];

    private ?Standard $printer = null;

    private ?BodyFingerprinter $bodyFingerprinter = null;

    public function enterNode(Node $node): ?int
    {
        if ($node instanceof ClassLike) {
            $this->classStack[] = $node->name === null ? null : count($this->classes);
            $this->collectClass($node);
        }

        $index = $this->classStack === [] ? null : $this->classStack[array_key_last($this->classStack)];

        if ($node instanceof ClassMethod && $index !== null && ($node->isPublic() || $this->classes[$index]['declaration'] === 'interface')) {
            $this->classes[$index]['surface'][] = $this->signature($node);
        }

        if ($index !== null && ($member = $this->member($node, $this->classes[$index]['declaration'])) !== null) {
            $this->classes[$index]['members'][] = $member;
        }

        if ($node instanceof ClassMethod && $index !== null) {
            $this->classes[$index]['specs'] = [...$this->classes[$index]['specs'], ...$this->specIds($node->attrGroups)];
        }

        if ($node instanceof Name && $index !== null) {
            $kind = $this->referenceKind($node);

            if ($kind !== null) {
                $target = $this->resolveName($node);

                if ($node->isSpecialClassName()) {
                    $target = strtolower($target) === 'parent'
                        ? ($this->classes[$index]['extends'] ?? '')
                        : $this->classes[$index]['fqcn'];
                }

                if ($target !== '') {
                    $this->references[] = $target;
                    $this->classes[$index]['evidence'][] = new ReferenceEvidence($target, $kind, $node->getStartLine());
                }
            }
        }

        return null;
    }

    public function leaveNode(Node $node): ?int
    {
        if ($node instanceof ClassLike) {
            $index = array_pop($this->classStack);

            if ($index !== null) {
                $this->classes[$index]['fingerprint'] = ($this->bodyFingerprinter ??= new BodyFingerprinter)($node);
            }
        }

        return null;
    }

    private function referenceKind(Name $name): ?string
    {
        $parent = $name->getAttribute('parent');

        return match (true) {
            $parent instanceof Attribute => 'attribute',
            $parent instanceof Class_ && $parent->extends === $name => 'extends',
            $parent instanceof Interface_ => 'extends',
            $parent instanceof ClassLike => 'implements',
            $parent instanceof TraitUse,
            $parent instanceof TraitUseAdaptation => 'trait',
            $parent instanceof New_ && $parent->class === $name => 'new',
            $parent instanceof StaticCall && $parent->class === $name => 'static-call',
            $parent instanceof StaticPropertyFetch && $parent->class === $name => 'static-property',
            $parent instanceof ClassConstFetch && $parent->class === $name => 'class-constant',
            $parent instanceof Instanceof_ && $parent->class === $name => 'instanceof',
            $parent instanceof Param,
            $parent instanceof Property,
            $parent instanceof ClassConst,
            $parent instanceof FunctionLike,
            $parent instanceof NullableType,
            $parent instanceof UnionType,
            $parent instanceof IntersectionType,
            $parent instanceof Catch_ => 'type',
            default => null,
        };
    }

    private function collectClass(ClassLike $node): void
    {
        if ($node->name === null) {
            return;
        }

        $fqcn = $node->namespacedName?->toString() ?? $node->name->toString();

        $attributes = [];

        foreach ($node->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                $attributes[] = [
                    'fqcn' => $this->resolveName($attribute->name),
                    'args' => $this->extractStringArgs($attribute),
                ];
            }
        }

        $this->classes[] = [
            'fqcn' => $fqcn,
            'start' => $node->getStartFilePos(),
            'end' => $node->getEndFilePos(),
            'surface' => [$this->header($node)],
            'members' => [],
            'specs' => $this->specIds($node->attrGroups),
            'fingerprint' => '',
            'declaration' => match (true) {
                $node instanceof Interface_ => 'interface',
                $node instanceof Trait_ => 'trait',
                $node instanceof Enum_ => 'enum',
                default => 'class',
            },
            'extends' => $node instanceof Class_ && $node->extends instanceof Name
                ? $this->resolveName($node->extends)
                : null,
            'attributes' => $attributes,
            'evidence' => [],
        ];
    }

    /**
     * The declaration line of a class-like: its kind, name, parent and
     * interfaces — the part of the public surface that is not a method.
     */
    private function header(ClassLike $node): string
    {
        $names = match (true) {
            $node instanceof Class_ => [...($node->extends instanceof Name ? [$node->extends] : []), ...$node->implements],
            $node instanceof Interface_ => $node->extends,
            $node instanceof Enum_ => $node->implements,
            default => [],
        };

        return implode(' ', [
            $node::class,
            $node->name?->toString() ?? '',
            ...array_map($this->resolveName(...), $names),
        ]);
    }

    /**
     * A method as callers see it — modifiers, name, parameters and return
     * type — printed without its body, so changing the implementation does
     * not change the surface.
     */
    private function signature(ClassMethod $method): string
    {
        $bodiless = clone $method;
        $bodiless->stmts = null;
        $bodiless->attrGroups = [];
        $bodiless->setAttribute('comments', []);

        foreach ($bodiless->params as $index => $param) {
            $param = clone $param;
            $param->attrGroups = [];
            $bodiless->params[$index] = $param;
        }

        return ($this->printer ??= new Standard)->prettyPrint([$bodiless]);
    }

    /**
     * A public constant with its value, an enum case with its value, or a
     * public property's declaration: the parts of the surface that are not
     * methods but that callers still depend on. A spec that says "three runs
     * per prompt" is about RUNS_PER_PROMPT = 3, so changing it must drift.
     */
    private function member(Node $node, string $declaration): ?string
    {
        $printer = $this->printer ??= new Standard;

        if ($node instanceof ClassConst && ($node->isPublic() || $declaration === 'interface')) {
            $const = clone $node;
            $const->attrGroups = [];
            $const->setAttribute('comments', []);

            return $printer->prettyPrint([$const]);
        }

        if ($node instanceof EnumCase) {
            $case = clone $node;
            $case->attrGroups = [];
            $case->setAttribute('comments', []);

            return $printer->prettyPrint([$case]);
        }

        if ($node instanceof Property && $node->isPublic()) {
            $property = clone $node;
            $property->attrGroups = [];
            $property->hooks = [];
            $property->setAttribute('comments', []);

            return $printer->prettyPrint([$property]);
        }

        return null;
    }

    private function resolveName(Name $name): string
    {
        $resolved = $name->getAttribute('resolvedName');

        if ($resolved instanceof Name) {
            return $resolved->toString();
        }

        $namespaced = $name->getAttribute('namespacedName');

        if ($namespaced instanceof Name) {
            return $namespaced->toString();
        }

        return $name->toString();
    }

    /**
     * The spec ids named by #[\EtruscanSpec] (or its namespaced twin) in
     * these attribute groups.
     *
     * @param  array<AttributeGroup>  $attrGroups
     * @return list<string>
     */
    private function specIds(array $attrGroups): array
    {
        $ids = [];

        foreach ($attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                $name = ltrim($this->resolveName($attribute->name), '\\');

                if (strcasecmp($name, 'EtruscanSpec') === 0 || strcasecmp($name, EtruscanSpec::class) === 0) {
                    $ids = [...$ids, ...$this->extractStringArgs($attribute)];
                }
            }
        }

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function extractStringArgs(Attribute $attribute): array
    {
        $args = [];

        foreach ($attribute->args as $arg) {
            if ($arg->value instanceof String_) {
                $args[] = $arg->value->value;
            }
        }

        return $args;
    }
}
