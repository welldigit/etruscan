<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use WellDigit\Etruscan\Utilities\EtruscanConfig;
use WellDigit\Etruscan\Utilities\Git;

/**
 * Runs one task in one arm once: a fresh git worktree at the task's ref,
 * the arm applied and committed (so the agent's diff is its own), shared
 * folders such as vendor/ linked in, the agent run headless, then the
 * task's check. What comes back is what the claim is about: did the task
 * succeed, and what did it cost in time, turns, tokens and money.
 *
 * @phpstan-import-type EvalPlan from EvalPlanLoader
 *
 * @phpstan-type EvalTokens array{input: int, cache_creation: int, cache_read: int, output: int, total: int}
 * @phpstan-type EvalResult array{task: string, arm: string, run: int, ref: string, passed: bool|null, agent_exit: int|null, agent_error: bool, seconds: float, turns: int|null, tokens: EvalTokens|null, cost_usd: float|null, files_changed: int, lines_changed: int, map_calls: int, worktree: string|null, note: string|null}
 */
#[\EtruscanNode('eval-runner')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('eval')]
final readonly class EvalRunner
{
    private const array GIT_IDENTITY = ['-c', 'user.name=Etruscan eval', '-c', 'user.email=eval@etruscan.invalid', '-c', 'commit.gpgsign=false'];

    public function __construct(private FrontmatterParser $frontmatterParser) {}

    /**
     * @param  EvalPlan  $plan
     * @return EvalResult
     */
    public function __invoke(array $plan, string $taskId, string $armName, int $run, string $workRoot, bool $keep = false): array
    {
        $task = $plan['tasks'][$taskId];
        $arm = $plan['arms'][$armName];
        $worktree = sprintf('%s/%s-%s-%d', rtrim($workRoot, '/'), $taskId, $armName, $run);
        $result = [
            'task' => $taskId, 'arm' => $armName, 'run' => $run, 'ref' => $task['ref'],
            'passed' => null, 'agent_exit' => null, 'agent_error' => false, 'seconds' => 0.0,
            'turns' => null, 'tokens' => null, 'cost_usd' => null,
            'files_changed' => 0, 'lines_changed' => 0, 'map_calls' => 0,
            'worktree' => $keep ? $worktree : null, 'note' => null,
        ];

        File::ensureDirectoryExists($workRoot);

        if (Git::run($plan['root'], ['worktree', 'add', '--detach', '--force', $worktree, $task['ref']]) === null) {
            return [...$result, 'agent_error' => true, 'note' => sprintf('git worktree add failed for ref [%s]', $task['ref'])];
        }

        try {
            $this->applyArm($worktree, $arm['remove'], $arm['keep'], $arm['strip']);
            Git::run($worktree, [...self::GIT_IDENTITY, 'add', '-A']);
            Git::run($worktree, [...self::GIT_IDENTITY, 'commit', '-q', '--allow-empty', '--no-verify', '-m', 'etruscan eval: arm '.$armName]);
            $this->link($plan['root'], $worktree, $plan['link']);

            if ($task['setup'] !== null) {
                $setup = Process::fromShellCommandline($task['setup'], $worktree, $arm['env'], null, $plan['timeout']);
                $setup->run();

                if (! $setup->isSuccessful()) {
                    return [...$result, 'agent_error' => true, 'note' => 'setup failed: '.trim($setup->getErrorOutput() ?: $setup->getOutput())];
                }
            }

            $mapCallsBefore = $this->mapCalls($worktree);
            $command = [...array_map(static fn (string $part): string => $part === '{prompt}' ? $task['prompt'] : $part, $plan['agent']), ...$arm['args']];
            $agent = new Process($command, $worktree, $arm['env'], null, $plan['timeout']);
            $started = microtime(true);

            try {
                $agent->run();
            } catch (ProcessTimedOutException) {
                $result['note'] = sprintf('agent timed out after %d s', $plan['timeout']);
            }

            $result['seconds'] = round(microtime(true) - $started, 1);
            $result['agent_exit'] = $agent->getExitCode();
            $result = [...$result, ...$this->agentReport($agent->getOutput())];
            $result['agent_error'] = $result['agent_error'] || $agent->getExitCode() !== 0;

            if ($task['check'] !== null) {
                $check = Process::fromShellCommandline($task['check'], $worktree, $arm['env'], null, $plan['timeout']);
                $check->run();
                $result['passed'] = $check->isSuccessful();
            }

            [$result['files_changed'], $result['lines_changed']] = $this->diffSize($worktree, $plan['link']);
            $result['map_calls'] = max($this->mapCalls($worktree) - $mapCallsBefore, 0);
        } finally {
            if (! $keep) {
                Git::run($plan['root'], ['worktree', 'remove', '--force', $worktree]);
                File::deleteDirectory($worktree);
                Git::run($plan['root'], ['worktree', 'prune']);
            }
        }

        return $result;
    }

    /**
     * @param  list<string>  $remove
     * @param  list<string>  $keep  Folders inside a removed one whose files stay, generated notes excepted.
     * @param  array<string, list<string>>  $strip
     */
    private function applyArm(string $worktree, array $remove, array $keep, array $strip): void
    {
        foreach ($remove as $path) {
            $target = $worktree.'/'.ltrim($path, '/');

            if (is_link($target) || File::isFile($target)) {
                File::delete($target);
            } elseif (File::isDirectory($target)) {
                $this->removeDirectory($target, array_map(static fn (string $path): string => $worktree.'/'.trim($path, '/').'/', $keep));
            }
        }

        foreach ($strip as $file => $patterns) {
            $target = $worktree.'/'.ltrim($file, '/');

            if (! File::isFile($target)) {
                continue;
            }

            $content = File::get($target);

            foreach ($patterns as $pattern) {
                $content = (string) preg_replace($pattern, '', $content);
            }

            File::put($target, $content);
        }
    }

    /**
     * Deletes a folder except for the files under the kept ones. A generated
     * note goes wherever it is: it is the map, also when its group shares a
     * folder with the knowledge.
     *
     * @param  list<string>  $keep  Absolute folders, with a trailing slash.
     */
    private function removeDirectory(string $directory, array $keep): void
    {
        $kept = [];

        foreach (File::allFiles($directory, true) as $file) {
            $path = str_replace(DIRECTORY_SEPARATOR, '/', $file->getPathname());

            if (array_any($keep, static fn (string $folder): bool => str_starts_with($path, $folder)) && ! $this->isGenerated($file->getContents())) {
                $kept[$path] = $file->getContents();
            }
        }

        File::deleteDirectory($directory);

        foreach ($kept as $path => $content) {
            File::ensureDirectoryExists(dirname($path));
            File::put($path, $content);
        }
    }

    private function isGenerated(string $content): bool
    {
        return array_key_exists(EtruscanConfig::markerKey(), ($this->frontmatterParser)($content)['frontmatter'] ?? []);
    }

    /**
     * @param  list<string>  $paths
     */
    private function link(string $root, string $worktree, array $paths): void
    {
        foreach ($paths as $path) {
            $source = rtrim($root, '/').'/'.ltrim($path, '/');
            $target = $worktree.'/'.ltrim($path, '/');

            if (file_exists($source) && ! file_exists($target) && ! is_link($target)) {
                File::ensureDirectoryExists(dirname($target));
                @symlink($source, $target);
            }
        }
    }

    /**
     * What the agent said about its own run. Claude Code's JSON result
     * carries turns, token usage and cost; any agent that prints a JSON
     * object with the same keys is measured the same way, and one that
     * prints none still gets time, success and diff size.
     *
     * @return array{agent_error: bool, turns: int|null, tokens: EvalTokens|null, cost_usd: float|null}
     */
    private function agentReport(string $output): array
    {
        $report = null;

        foreach (array_reverse(explode("\n", trim($output))) as $line) {
            $decoded = json_decode(trim($line), true);

            if (is_array($decoded)) {
                $report = $decoded;

                break;
            }
        }

        $report ??= json_decode(trim($output), true);

        if (! is_array($report)) {
            return ['agent_error' => false, 'turns' => null, 'tokens' => null, 'cost_usd' => null];
        }

        $usage = is_array($report['usage'] ?? null) ? $report['usage'] : null;
        $count = static fn (string $key): int => is_int($usage[$key] ?? null) ? $usage[$key] : 0;
        $tokens = $usage === null ? null : [
            'input' => $count('input_tokens'),
            'cache_creation' => $count('cache_creation_input_tokens'),
            'cache_read' => $count('cache_read_input_tokens'),
            'output' => $count('output_tokens'),
            'total' => $count('input_tokens') + $count('cache_creation_input_tokens') + $count('cache_read_input_tokens') + $count('output_tokens'),
        ];

        return [
            'agent_error' => ($report['is_error'] ?? false) === true,
            'turns' => is_int($report['num_turns'] ?? null) ? $report['num_turns'] : null,
            'tokens' => $tokens,
            'cost_usd' => is_int($report['total_cost_usd'] ?? null) || is_float($report['total_cost_usd'] ?? null) ? (float) $report['total_cost_usd'] : null,
        ];
    }

    /**
     * Files and lines the agent changed, its links left out.
     *
     * @param  list<string>  $links
     * @return array{int, int}
     */
    private function diffSize(string $worktree, array $links): array
    {
        Git::run($worktree, ['add', '-A', '--', '.', ...array_map(static fn (string $link): string => ':(exclude)'.ltrim($link, '/'), $links)]);
        $stat = Git::run($worktree, ['diff', '--cached', '--numstat']) ?? '';
        $files = 0;
        $lines = 0;

        foreach (array_filter(explode("\n", $stat)) as $line) {
            [$added, $removed] = array_pad(explode("\t", $line), 2, '0');
            $files++;
            $lines += (int) $added + (int) $removed;
        }

        return [$files, $lines];
    }

    /**
     * Map tool calls the agent made, from the usage log the tools write in
     * the worktree's vault. Zero in an arm without the map, by design.
     */
    private function mapCalls(string $worktree): int
    {
        $log = $worktree.'/.etruscan/.reports/usage.jsonl';

        return File::isFile($log) ? count(array_filter(explode("\n", File::get($log)), static fn (string $line): bool => trim($line) !== '')) : 0;
    }
}
