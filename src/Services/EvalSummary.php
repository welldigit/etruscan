<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

/**
 * Turns eval results into the comparison the claim needs: per arm and per
 * task, how often the task succeeded and the median time, turns, tokens
 * and cost, with the map arm's difference from the bare one. Medians,
 * because one runaway session should not decide the answer; and the
 * summary says how many runs stand behind each number, because two runs
 * a side show a direction, not a size.
 *
 * @phpstan-import-type EvalResult from EvalRunner
 *
 * @phpstan-type EvalCell array{runs: int, passed: int|null, seconds: float|null, turns: float|null, tokens: float|null, cost_usd: float|null, map_calls: float|null}
 */
#[\EtruscanNode('eval-summary')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('eval')]
final readonly class EvalSummary
{
    /** Below this many runs per cell, differences read as a direction only. */
    public const int RUNS_FOR_SIZE = 5;

    /**
     * @param  list<EvalResult>  $results
     * @return array<string, EvalCell> Arm => cell over every task.
     */
    public function byArm(array $results): array
    {
        $cells = [];

        foreach ($this->grouped($results, static fn (array $result): string => $result['arm']) as $arm => $rows) {
            $cells[$arm] = $this->cell($rows);
        }

        return $cells;
    }

    /**
     * @param  list<EvalResult>  $results
     * @return array<string, array<string, EvalCell>> Task => arm => cell.
     */
    public function byTask(array $results): array
    {
        $cells = [];

        foreach ($this->grouped($results, static fn (array $result): string => $result['task']) as $task => $rows) {
            foreach ($this->grouped($rows, static fn (array $result): string => $result['arm']) as $arm => $armRows) {
                $cells[$task][$arm] = $this->cell($armRows);
            }
        }

        return $cells;
    }

    /**
     * The change from one number to another, as a signed percentage, or
     * null when either side is missing.
     */
    public static function delta(?float $from, ?float $to): ?string
    {
        if ($from === null || $to === null || $from == 0.0) {
            return null;
        }

        return sprintf('%+d%%', (int) round(100 * ($to - $from) / $from));
    }

    /**
     * @param  list<EvalResult>  $rows
     * @return EvalCell
     */
    private function cell(array $rows): array
    {
        $checked = array_filter($rows, static fn (array $row): bool => $row['passed'] !== null);

        return [
            'runs' => count($rows),
            'passed' => $checked === [] ? null : count(array_filter($checked, static fn (array $row): bool => $row['passed'] === true)),
            'seconds' => $this->median(array_map(static fn (array $row): float => $row['seconds'], $rows)),
            'turns' => $this->median(array_map(static fn (array $row): ?float => $row['turns'] === null ? null : (float) $row['turns'], $rows)),
            'tokens' => $this->median(array_map(static fn (array $row): ?float => $row['tokens'] === null ? null : (float) $row['tokens']['total'], $rows)),
            'cost_usd' => $this->median(array_map(static fn (array $row): ?float => $row['cost_usd'], $rows)),
            'map_calls' => $this->median(array_map(static fn (array $row): float => (float) $row['map_calls'], $rows)),
        ];
    }

    /**
     * @param  list<float|null>  $values
     */
    private function median(array $values): ?float
    {
        $values = array_values(array_filter($values, static fn (?float $value): bool => $value !== null));

        if ($values === []) {
            return null;
        }

        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }

    /**
     * @param  list<EvalResult>  $results
     * @param  callable(EvalResult): string  $key
     * @return array<string, list<EvalResult>>
     */
    private function grouped(array $results, callable $key): array
    {
        $groups = [];

        foreach ($results as $result) {
            $groups[$key($result)][] = $result;
        }

        return $groups;
    }
}
