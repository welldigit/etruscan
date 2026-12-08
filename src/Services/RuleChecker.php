<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use WellDigit\Etruscan\Enums\CheckCategory;
use WellDigit\Etruscan\Enums\CheckSeverity;
use WellDigit\Etruscan\Enums\KnowledgeType;
use WellDigit\Etruscan\Payloads\CheckFinding;
use WellDigit\Etruscan\Payloads\Rule;
use WellDigit\Etruscan\Payloads\ScannedClass;

/**
 * Checks every active rule against the references a fresh scan found. A
 * violation already in the baseline is counted, not reported; a baseline
 * entry that no longer occurs is reported once, so the baseline only shrinks.
 */
#[\EtruscanNode('rule-checker')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('check')]
#[\EtruscanContext('knowledge')]
final class RuleChecker
{
    /** @var list<string> Every violation found by the last run, baselined or not. */
    public array $violations = [];

    /** Violations the last run skipped because the baseline accepts them. */
    public int $baselined = 0;

    public function __construct(
        private readonly KnowledgeBase $knowledgeBase,
        private readonly RuleBaseline $ruleBaseline,
    ) {}

    /**
     * @param  list<ScannedClass>  $scannedClasses
     * @return list<CheckFinding>
     */
    public function __invoke(array $scannedClasses): array
    {
        $this->violations = [];
        $this->baselined = 0;

        $findings = [];
        $rules = [];

        foreach (($this->knowledgeBase)() as $entry) {
            if ($entry->type !== KnowledgeType::Rule || $entry->status !== 'active') {
                continue;
            }

            $rule = Rule::fromEntry($entry);

            if ($rule === null) {
                $findings[] = new CheckFinding(CheckCategory::Rule, CheckSeverity::Error, sprintf(
                    'Rule [%s] needs a from and a forbid selector, each a map such as { kind: controller } or { class: App\Legacy\** }.',
                    $entry->id,
                ));

                continue;
            }

            $rules[] = $rule;
        }

        if ($rules === []) {
            return $findings;
        }

        $byFqcn = [];

        foreach ($scannedClasses as $scannedClass) {
            $byFqcn[strtolower($scannedClass->fqcn)] = $scannedClass;
        }

        $baseline = $this->ruleBaseline->read();

        foreach ($rules as $rule) {
            $findings = [...$findings, ...$this->unmatched($rule, $scannedClasses)];
        }

        foreach ($rules as $rule) {
            foreach ($scannedClasses as $source) {
                if (! $rule->governs($source->fqcn, $source->kind, $source->axes)) {
                    continue;
                }

                foreach ($source->references as $reference) {
                    $target = $byFqcn[strtolower(ltrim($reference, '\\'))] ?? null;

                    if ($target === null || $target->fqcn === $source->fqcn || ! $rule->forbids($target->fqcn, $target->kind, $target->axes)) {
                        continue;
                    }

                    $key = $rule->id.'|'.$source->itemId().'|'.$target->itemId();

                    if (in_array($key, $this->violations, true)) {
                        continue;
                    }

                    $this->violations[] = $key;

                    if (isset($baseline[$key])) {
                        $this->baselined++;

                        continue;
                    }

                    $findings[] = new CheckFinding(CheckCategory::Rule, $rule->proposed ? CheckSeverity::Warning : $rule->severity, sprintf(
                        'Rule [%s] %s: %s (%s) references %s (%s).%s',
                        $rule->id,
                        $rule->title,
                        $source->fqcn,
                        $source->kind,
                        $target->fqcn,
                        $target->kind,
                        $rule->proposed ? sprintf(' The rule is agent-proposed, so this only warns; php artisan etruscan:approve %s enforces it.', $rule->id) : '',
                    ));
                }
            }
        }

        $fixed = count(array_diff_key($baseline, array_flip($this->violations)));

        if ($fixed > 0) {
            $findings[] = new CheckFinding(CheckCategory::Rule, CheckSeverity::Warning, sprintf(
                '%d baselined rule violation(s) no longer occur; run php artisan etruscan:check --baseline to shrink the baseline.',
                $fixed,
            ));
        }

        return $findings;
    }

    /**
     * A selector that matches no scanned class is almost always a typo or a
     * frontmatter value read differently than it was written: the rule would
     * pass forever while checking nothing, so say so.
     *
     * @param  list<ScannedClass>  $scannedClasses
     * @return list<CheckFinding>
     */
    private function unmatched(Rule $rule, array $scannedClasses): array
    {
        $findings = [];

        foreach (['from' => $rule->from, 'forbid' => $rule->forbid] as $side => $selector) {
            $matched = array_any($scannedClasses, static fn (ScannedClass $class): bool => RuleSelector::matches($selector, $class->fqcn, $class->kind, $class->axes));

            if (! $matched) {
                $findings[] = new CheckFinding(CheckCategory::Rule, CheckSeverity::Warning, sprintf(
                    'Rule [%s] checks nothing: its %s selector (%s) matches no scanned class.',
                    $rule->id,
                    $side,
                    RuleSelector::describe($selector),
                ));
            }
        }

        return $findings;
    }
}
