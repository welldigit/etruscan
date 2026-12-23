<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use PhpParser\Node;
use PhpParser\Node\Attribute;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;
use WellDigit\Etruscan\Utilities\EtruscanAttribute;

/**
 * What a strict witness hashes: the class as the parser sees it, not as it
 * was typed. Printing the syntax tree drops whitespace, line breaks and
 * comments, and local variables are renamed by order of first use within
 * each method, so reformatting a file or renaming `$days` to `$daysLeft`
 * leaves the hash alone while a changed value, operator or call moves it.
 *
 * Method parameters keep their names (callers pass them by name), and so
 * does every variable of a method that reaches variables by name —
 * compact(), extract(), get_defined_vars() or `$$name` — where a rename can
 * change behaviour.
 *
 * Etruscan's own attributes are left out: linking a class to a page says
 * nothing about what the class does, so it must not drift that page.
 */
final class BodyFingerprinter
{
    private const array NAME_SENSITIVE_FUNCTIONS = ['compact', 'extract', 'get_defined_vars'];

    private const array KEPT_VARIABLES = ['this', 'GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE', '_SESSION', '_REQUEST', '_ENV'];

    private ?Standard $printer = null;

    /**
     * @param  bool  $withEtruscanAttributes  Print them, as 1.7 did, to recognise a witness stamped then.
     */
    public function __invoke(ClassLike $class, bool $withEtruscanAttributes = false): string
    {
        $cloner = new NodeTraverser(new CloningVisitor);
        /** @var list<ClassLike> $cloned */
        $cloned = $cloner->traverse([$class]);

        $normalizer = new NodeTraverser(new class(self::KEPT_VARIABLES, self::NAME_SENSITIVE_FUNCTIONS, $withEtruscanAttributes) extends NodeVisitorAbstract
        {
            /** @var array<int, array<string, string>|null> One rename map per method being visited; null where names must stay. */
            private array $scopes = [];

            /** @var array<int, array<string, true>> Parameter names per method being visited. */
            private array $kept = [];

            /**
             * @param  list<string>  $keptVariables
             * @param  list<string>  $nameSensitiveFunctions
             */
            public function __construct(private readonly array $keptVariables, private readonly array $nameSensitiveFunctions, private readonly bool $withEtruscanAttributes) {}

            public function enterNode(Node $node): null
            {
                $node->setAttribute('comments', []);

                if (! $this->withEtruscanAttributes && ($node instanceof ClassLike || $node instanceof ClassMethod)) {
                    $node->attrGroups = $this->foreignAttributes($node->attrGroups);
                }

                if ($node instanceof ClassMethod) {
                    $kept = [];

                    foreach ($node->params as $param) {
                        if ($param->var instanceof Variable && is_string($param->var->name)) {
                            $kept[$param->var->name] = true;
                        }
                    }

                    $this->scopes[] = $this->readsNames($node) ? null : [];
                    $this->kept[] = $kept;

                    return null;
                }

                if (! $node instanceof Variable || ! is_string($node->name) || $this->scopes === []) {
                    return null;
                }

                $depth = array_key_last($this->scopes);
                $scope = $this->scopes[$depth];

                if ($scope === null || isset($this->kept[$depth][$node->name]) || in_array($node->name, $this->keptVariables, true)) {
                    return null;
                }

                $this->scopes[$depth][$node->name] ??= 'v'.(count($scope) + 1);
                $node->name = $this->scopes[$depth][$node->name];

                return null;
            }

            public function leaveNode(Node $node): null
            {
                if ($node instanceof ClassMethod) {
                    array_pop($this->scopes);
                    array_pop($this->kept);
                }

                return null;
            }

            /**
             * @param  array<AttributeGroup>  $groups
             * @return list<AttributeGroup>
             */
            private function foreignAttributes(array $groups): array
            {
                $kept = [];

                foreach ($groups as $group) {
                    $group->attrs = array_values(array_filter(
                        $group->attrs,
                        static fn (Attribute $attribute): bool => ! EtruscanAttribute::isEtruscan($attribute->name->toString()),
                    ));

                    if ($group->attrs !== []) {
                        $kept[] = $group;
                    }
                }

                return $kept;
            }

            private function readsNames(ClassMethod $method): bool
            {
                return (new NodeFinder)->findFirst($method->stmts ?? [], function (Node $node): bool {
                    if ($node instanceof Variable && ! is_string($node->name)) {
                        return true;
                    }

                    return $node instanceof FuncCall
                        && $node->name instanceof Name
                        && in_array(strtolower($node->name->getLast()), $this->nameSensitiveFunctions, true);
                }) !== null;
            }
        });

        $normalizer->traverse($cloned);

        return ($this->printer ??= new Standard)->prettyPrint($cloned);
    }
}
