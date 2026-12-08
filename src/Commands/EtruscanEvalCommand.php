<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Services\EvalPlanLoader;
use WellDigit\Etruscan\Services\EvalRunner;
use WellDigit\Etruscan\Services\EvalSummary;
use WellDigit\Etruscan\Utilities\AbsolutePathResolver;
use WellDigit\Etruscan\Utilities\EtruscanConfig;
use WellDigit\Etruscan\Utilities\ReportsDirectoryPreparer;

/**
 * The A/B test of the map's main claim: that an agent with the map stops
 * rebuilding the picture of the code on every task. It gives the same real
 * tasks to an agent with the map and without it, each in a fresh worktree,
 * checks each result with the task's own test command, and compares success,
 * time, turns, tokens and cost. Results land in `.reports/eval/` one JSON
 * line per run, so runs can be added over days and summarised together.
 *
 * @phpstan-import-type EvalResult from EvalRunner
 * @phpstan-import-type EvalCell from EvalSummary
 */
#[Description('A/B-test real agent tasks with and without the map, and compare success, time, tokens and cost')]
#[Signature('etruscan:eval
        {plan=etruscan-eval.php : The eval plan: tasks, checks and arms}
        {--runs= : Runs per task and arm (overrides the plan)}
        {--task=* : Only these tasks}
        {--arm=* : Only these arms}
        {--dry-run : List the runs without starting an agent}
        {--keep : Keep each worktree for inspection}
        {--report=* : Summarise these results files instead of running}')]
#[\EtruscanNode('etruscan-eval')]
#[\EtruscanLayer('command')]
#[\EtruscanContext('eval')]
#[\EtruscanContext('cli')]
final class EtruscanEvalCommand extends Command
{
    public function handle(EvalPlanLoader $evalPlanLoader, EvalRunner $evalRunner, EvalSummary $evalSummary): int
    {
        $reports = array_values(array_filter((array) $this->option('report'), static fn (mixed $path): bool => is_string($path) && $path !== ''));

        if ($reports !== []) {
            $results = [];

            foreach ($reports as $report) {
                $read = $this->readResults(AbsolutePathResolver::resolve($report));

                if ($read === null) {
                    $this->error(sprintf('No eval results at %s.', $report));

                    return self::FAILURE;
                }

                $results = [...$results, ...$read];
            }

            $this->summarise($results, $evalSummary);

            return self::SUCCESS;
        }

        try {
            $plan = $evalPlanLoader(AbsolutePathResolver::resolve((string) $this->argument('plan')));
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $tasks = $this->selected('task', array_keys($plan['tasks']));
        $arms = $this->selected('arm', array_keys($plan['arms']));

        if ($tasks === null || $arms === null) {
            return self::FAILURE;
        }

        $runsOption = $this->option('runs');
        $runs = is_numeric($runsOption) ? max((int) $runsOption, 1) : $plan['runs'];
        $schedule = [];

        // Arms take turns in a rotating order, so neither always runs first
        // against a cold cache or last against a rate limit.
        for ($run = 1; $run <= $runs; $run++) {
            foreach ($tasks as $task) {
                $shift = ($run - 1) % max(count($arms), 1);
                $order = [...array_slice($arms, $shift), ...array_slice($arms, 0, $shift)];

                foreach ($order as $arm) {
                    $schedule[] = [$task, $arm, $run];
                }
            }
        }

        $this->info(sprintf('%d run(s): %d task(s) × %d arm(s) × %d. Agent: %s', count($schedule), count($tasks), count($arms), $runs, implode(' ', $plan['agent'])));

        if ($this->option('dry-run')) {
            foreach ($schedule as [$task, $arm, $run]) {
                $this->line(sprintf('  %s · %s · run %d', $task, $arm, $run));
            }

            return self::SUCCESS;
        }

        $resultsPath = EtruscanConfig::vaultPath().'/.reports/eval/'.$plan['name'].'-'.date('Ymd-His').'.jsonl';
        ReportsDirectoryPreparer::prepare(EtruscanConfig::vaultPath().'/.reports');
        File::ensureDirectoryExists(dirname($resultsPath));
        $workRoot = sys_get_temp_dir().'/etruscan-eval-'.uniqid();
        $results = [];

        foreach ($schedule as $position => [$task, $arm, $run]) {
            $this->line(sprintf('[%d/%d] %s · %s · run %d ...', $position + 1, count($schedule), $task, $arm, $run));
            $result = $evalRunner($plan, $task, $arm, $run, $workRoot, (bool) $this->option('keep'));
            $results[] = $result;
            File::append($resultsPath, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");

            $this->line(sprintf(
                '  %s in %ss%s%s',
                match ($result['passed']) {
                    true => 'passed',
                    false => 'failed',
                    null => 'finished (no check)',
                },
                $result['seconds'],
                $result['tokens'] === null ? '' : sprintf(', %s tokens', number_format($result['tokens']['total'])),
                $result['note'] === null ? '' : ' — '.$result['note'],
            ));
        }

        $this->line('');
        $this->summarise($results, $evalSummary);
        $this->line(sprintf('Results: %s (add more runs later and pass every file to --report).', $resultsPath));

        return self::SUCCESS;
    }

    /**
     * @param  list<EvalResult>  $results
     */
    private function summarise(array $results, EvalSummary $evalSummary): void
    {
        $byArm = $evalSummary->byArm($results);
        $this->table(
            ['Arm', 'Runs', 'Passed', 'Median time', 'Median turns', 'Median tokens', 'Median cost', 'Map calls'],
            array_map(fn (string $arm, array $cell): array => [$arm, ...$this->cells($cell)], array_keys($byArm), $byArm),
        );

        $byTask = $evalSummary->byTask($results);
        $armNames = array_keys($byArm);
        $baseline = in_array('bare', $armNames, true) ? 'bare' : ($armNames[1] ?? null);
        $subject = in_array('map', $armNames, true) ? 'map' : ($armNames[0] ?? null);
        $rows = [];

        foreach ($byTask as $task => $cells) {
            foreach ($cells as $arm => $cell) {
                $rows[] = [$task, $arm, ...$this->cells($cell)];
            }

            if ($baseline !== null && $subject !== null && $baseline !== $subject && isset($cells[$baseline], $cells[$subject])) {
                $rows[] = [
                    '',
                    sprintf('%s vs %s', $subject, $baseline),
                    '',
                    '',
                    EvalSummary::delta($cells[$baseline]['seconds'], $cells[$subject]['seconds']) ?? '-',
                    EvalSummary::delta($cells[$baseline]['turns'], $cells[$subject]['turns']) ?? '-',
                    EvalSummary::delta($cells[$baseline]['tokens'], $cells[$subject]['tokens']) ?? '-',
                    EvalSummary::delta($cells[$baseline]['cost_usd'], $cells[$subject]['cost_usd']) ?? '-',
                    '',
                ];
            }
        }

        $this->table(['Task', 'Arm', 'Runs', 'Passed', 'Median time', 'Median turns', 'Median tokens', 'Median cost', 'Map calls'], $rows);

        $fewest = min(array_map(static fn (array $cell): int => $cell['runs'], array_merge(...array_values($byTask))) ?: [0]);

        if ($fewest < EvalSummary::RUNS_FOR_SIZE) {
            $this->warn(sprintf(
                '  Some cells rest on %d run(s). Read the differences as a direction, not a size, until each has %d or more: agent runs vary a lot from one to the next.',
                $fewest,
                EvalSummary::RUNS_FOR_SIZE,
            ));
        }
    }

    /**
     * @param  EvalCell  $cell
     * @return list<string>
     */
    private function cells(array $cell): array
    {
        return [
            (string) $cell['runs'],
            $cell['passed'] === null ? '-' : sprintf('%d/%d', $cell['passed'], $cell['runs']),
            $cell['seconds'] === null ? '-' : sprintf('%ss', round($cell['seconds'], 1)),
            $cell['turns'] === null ? '-' : (string) round($cell['turns'], 1),
            $cell['tokens'] === null ? '-' : number_format($cell['tokens']),
            $cell['cost_usd'] === null ? '-' : sprintf('$%.2f', $cell['cost_usd']),
            $cell['map_calls'] === null ? '-' : (string) round($cell['map_calls'], 1),
        ];
    }

    /**
     * @param  list<string>  $available
     * @return list<string>|null
     */
    private function selected(string $option, array $available): ?array
    {
        $wanted = array_values(array_filter((array) $this->option($option), static fn (mixed $name): bool => is_string($name) && $name !== ''));

        if ($wanted === []) {
            return $available;
        }

        $unknown = array_diff($wanted, $available);

        if ($unknown !== []) {
            $this->error(sprintf('Unknown %s [%s]; the plan has: %s.', $option, implode('], [', $unknown), implode(', ', $available)));

            return null;
        }

        return $wanted;
    }

    /**
     * @return list<EvalResult>|null
     */
    private function readResults(string $path): ?array
    {
        if (! File::isFile($path)) {
            return null;
        }

        $results = [];

        foreach (explode("\n", File::get($path)) as $line) {
            $row = json_decode($line, true);

            if (is_array($row) && is_string($row['task'] ?? null) && is_string($row['arm'] ?? null) && array_key_exists('passed', $row)) {
                /** @var EvalResult $row */
                $results[] = $row;
            }
        }

        return $results;
    }
}
