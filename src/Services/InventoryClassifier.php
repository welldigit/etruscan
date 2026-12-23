<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use WellDigit\Etruscan\Enums\CheckCategory;
use WellDigit\Etruscan\Enums\CheckSeverity;
use WellDigit\Etruscan\Payloads\CheckFinding;
use WellDigit\Etruscan\Payloads\Manifest;
use WellDigit\Etruscan\Payloads\ScannedClass;
use WellDigit\Etruscan\Utilities\FqcnPattern;

/**
 * Turns raw scan results into the classified inventory: every class gets its
 * kind, its axes from the manifest, and — when the manifest names it a
 * landmark — an alias, exactly as if it carried #[\EtruscanNode].
 *
 * Precedence, per axis key, from weakest to strongest: matching rules (less
 * specific first), then the class's own `items` entry, then attributes on
 * the class. Code that says something about itself always wins.
 */
#[\EtruscanNode('inventory-classifier')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('inventory')]
final class InventoryClassifier
{
    /** @var list<CheckFinding> Manifest problems found by the most recent run. */
    public array $findings = [];

    public function __construct(private readonly KindResolver $kindResolver) {}

    /**
     * @param  list<ScannedClass>  $scannedClasses
     * @return list<ScannedClass>
     */
    public function __invoke(array $scannedClasses, Manifest $manifest): array
    {
        $this->findings = [];

        foreach ($manifest->issues as $issue) {
            $this->warn($issue);
        }

        $kinds = ($this->kindResolver)($scannedClasses, $manifest->kinds);
        $landmarkAliasByFqcn = $this->landmarkAliases($manifest);
        $rules = $this->rulesBySpecificity($manifest);
        $items = array_change_key_case($manifest->items);

        $matchedRules = [];
        $knownFqcns = [];
        $classified = [];

        foreach ($scannedClasses as $scannedClass) {
            $key = strtolower($scannedClass->fqcn);
            $knownFqcns[$key] = true;

            $axes = [];

            foreach ($rules as $index => $rule) {
                if (FqcnPattern::matches($rule['pattern'], $scannedClass->fqcn)) {
                    $matchedRules[$index] = true;
                    $axes = [...$axes, ...$rule['axes']];
                }
            }

            $axes = $this->ordered([...$axes, ...($items[$key] ?? []), ...$scannedClass->axes], $scannedClass->axes);

            $alias = $scannedClass->alias;
            $landmarkAlias = $landmarkAliasByFqcn[$key] ?? null;

            if ($alias === null) {
                $alias = $landmarkAlias;
            } elseif ($landmarkAlias !== null) {
                $this->findings[] = new CheckFinding(CheckCategory::Manifest, CheckSeverity::Error, sprintf(
                    '%s is marked as a landmark twice: #[\EtruscanNode(\'%s\')] on the class, and [%s] in the manifest. The attribute wins; remove the manifest landmark.',
                    $scannedClass->fqcn,
                    $alias,
                    $landmarkAlias,
                ));
            }

            $classified[] = $scannedClass->classified(
                axes: $axes,
                kind: $kinds[$key] ?? $scannedClass->declaration,
                alias: $alias,
            );
        }

        foreach ($manifest->landmarks as $alias => $fqcn) {
            if (! isset($knownFqcns[strtolower($fqcn)])) {
                $this->findings[] = new CheckFinding(
                    CheckCategory::Manifest,
                    CheckSeverity::Error,
                    sprintf('Manifest landmark [%s] points at %s, which the scan did not find. Was it renamed or moved?', $alias, $fqcn),
                );
            }
        }

        foreach (array_keys($manifest->items) as $fqcn) {
            if (! isset($knownFqcns[strtolower($fqcn)])) {
                $this->warn(sprintf('Manifest item %s matches no scanned class. Was it renamed or moved?', $fqcn));
            }
        }

        foreach ($rules as $index => $rule) {
            if (! isset($matchedRules[$index])) {
                $this->warn(sprintf('Manifest rule [%s] matches no scanned class.', $rule['pattern']));
            }
        }

        return $classified;
    }

    /**
     * The merged axes with the class's own attributes first, in the order
     * they are declared, then the axes only the manifest gives. A merge keeps
     * the order keys were first seen in, which put manifest axes ahead of the
     * attributes and reordered every note's frontmatter once a manifest rule
     * named an axis the attributes also set.
     *
     * @param  array<string, list<string>>  $merged
     * @param  array<string, list<string>>  $attributeAxes
     * @return array<string, list<string>>
     */
    private function ordered(array $merged, array $attributeAxes): array
    {
        $ordered = [];

        foreach (array_keys($attributeAxes) as $axis) {
            $ordered[$axis] = $merged[$axis];
        }

        return [...$ordered, ...$merged];
    }

    /**
     * @return array<string, string> Lower-cased FQCN => alias.
     */
    private function landmarkAliases(Manifest $manifest): array
    {
        $aliasByFqcn = [];

        foreach ($manifest->landmarks as $alias => $fqcn) {
            $key = strtolower($fqcn);

            if (isset($aliasByFqcn[$key])) {
                $this->findings[] = new CheckFinding(
                    CheckCategory::Manifest,
                    CheckSeverity::Error,
                    sprintf('Manifest names %s as two landmarks, [%s] and [%s]; keep one alias.', $fqcn, $aliasByFqcn[$key], $alias),
                );

                continue;
            }

            $aliasByFqcn[$key] = $alias;
        }

        return $aliasByFqcn;
    }

    /**
     * Rules in the order they apply: least specific first, so the most
     * specific match overwrites; declaration order breaks ties.
     *
     * @return array<int, array{pattern: string, axes: array<string, list<string>>}>
     */
    private function rulesBySpecificity(Manifest $manifest): array
    {
        $rules = $manifest->rules;

        uksort($rules, static fn (int $first, int $second): int => [FqcnPattern::specificity($rules[$first]['pattern']), $first]
            <=> [FqcnPattern::specificity($rules[$second]['pattern']), $second]);

        return $rules;
    }

    private function warn(string $message): void
    {
        $this->findings[] = new CheckFinding(CheckCategory::Manifest, CheckSeverity::Warning, $message);
    }
}
