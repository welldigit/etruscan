<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Utilities\EtruscanConfig;
use WellDigit\Etruscan\Utilities\KnowledgeLocation;
use WellDigit\Etruscan\Utilities\SourcePathRelativizer;

/**
 * Reads an eval plan: the PHP file that says which real tasks to give an
 * agent, how to tell whether each one succeeded, and the arms to compare
 * (by default the project as it is, and the same checkout with the map
 * taken away). Everything the plan leaves out gets a default that works
 * for Claude Code in a Laravel Boost project.
 *
 * @phpstan-type EvalArm array{remove: list<string>, keep: list<string>, strip: array<string, list<string>>, env: array<string, string>, args: list<string>}
 * @phpstan-type EvalTask array{prompt: string, check: string|null, ref: string, setup: string|null}
 * @phpstan-type EvalPlan array{name: string, root: string, agent: list<string>, timeout: int, runs: int, link: list<string>, arms: array<string, EvalArm>, tasks: array<string, EvalTask>}
 */
#[\EtruscanNode('eval-plan-loader')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('eval')]
final readonly class EvalPlanLoader
{
    /** Claude Code headless, answering in JSON with its token use and cost. */
    public const array DEFAULT_AGENT = ['claude', '-p', '{prompt}', '--output-format', 'json', '--permission-mode', 'acceptEdits'];

    /** What the map is made of, as an agent session meets it. */
    public const array MAP_PATHS = [
        '.etruscan',
        '.claude/skills/etruscan-navigate',
        '.claude/skills/etruscan-annotate',
        '.claude/skills/etruscan-knowledge',
        '.ai/skills/etruscan-navigate',
        '.ai/skills/etruscan-annotate',
        '.ai/skills/etruscan-knowledge',
    ];

    /** The map import and the Etruscan section of the agent guidelines. */
    public const array MAP_GUIDANCE = [
        '/^@\.etruscan\/map\.md[ \t]*\R?/m',
        '/^=== welldigit\/etruscan rules ===\R.*?(?=^=== |^<\/laravel-boost-guidelines>|\z)/ms',
    ];

    /**
     * @return EvalPlan
     *
     * @throws \InvalidArgumentException When the file is missing or malformed, with a message a person can act on.
     */
    public function __invoke(string $path): array
    {
        if (! File::isFile($path)) {
            throw new \InvalidArgumentException(sprintf('No eval plan at %s. Write one (see the README, "Measuring whether the map helps") or pass its path.', $path));
        }

        $plan = (static fn (string $file): mixed => require $file)($path);

        if (! is_array($plan)) {
            throw new \InvalidArgumentException(sprintf('%s must return an array.', $path));
        }

        $tasks = [];

        foreach (is_array($plan['tasks'] ?? null) ? $plan['tasks'] : [] as $id => $task) {
            $prompt = is_array($task) ? ($task['prompt'] ?? null) : $task;

            if (! is_string($id) || ! is_string($prompt) || trim($prompt) === '') {
                throw new \InvalidArgumentException(sprintf('Task [%s] in %s needs an id and a prompt.', is_string($id) ? $id : (string) $id, $path));
            }

            $tasks[$id] = [
                'prompt' => $prompt,
                'check' => is_array($task) ? $this->nullableString($task['check'] ?? null) : null,
                'ref' => is_array($task) ? ($this->nullableString($task['ref'] ?? null) ?? 'HEAD') : 'HEAD',
                'setup' => is_array($task) ? $this->nullableString($task['setup'] ?? null) : null,
            ];
        }

        if ($tasks === []) {
            throw new \InvalidArgumentException(sprintf('%s lists no tasks.', $path));
        }

        $agent = $this->strings($plan['agent'] ?? null) ?: self::DEFAULT_AGENT;

        if (! in_array('{prompt}', $agent, true)) {
            throw new \InvalidArgumentException('The agent command must contain a {prompt} argument where the task prompt goes.');
        }

        $arms = [];

        foreach (is_array($plan['arms'] ?? null) ? $plan['arms'] : self::defaultArms() as $name => $arm) {
            if (! is_string($name) || ! is_array($arm)) {
                throw new \InvalidArgumentException(sprintf('Arm [%s] in %s must be an array.', (string) $name, $path));
            }

            $strip = [];

            foreach (is_array($arm['strip'] ?? null) ? $arm['strip'] : [] as $file => $patterns) {
                if (is_string($file)) {
                    $strip[$file] = $this->strings($patterns);
                }
            }

            $arms[$name] = [
                'remove' => $this->strings($arm['remove'] ?? null),
                'keep' => $this->strings($arm['keep'] ?? null),
                'strip' => $strip,
                'env' => array_map(strval(...), array_filter(is_array($arm['env'] ?? null) ? $arm['env'] : [], static fn (mixed $value, mixed $key): bool => is_string($key) && is_scalar($value), ARRAY_FILTER_USE_BOTH)),
                'args' => $this->strings($arm['args'] ?? null),
            ];
        }

        $root = $this->nullableString($plan['root'] ?? null) ?? base_path();

        return [
            'name' => pathinfo($path, PATHINFO_FILENAME),
            'root' => $root,
            'agent' => $agent,
            'timeout' => is_int($plan['timeout'] ?? null) ? max($plan['timeout'], 1) : 1800,
            'runs' => is_int($plan['runs'] ?? null) ? max($plan['runs'], 1) : 3,
            'link' => $this->strings($plan['link'] ?? null) ?: ['vendor', 'node_modules', '.env'],
            'arms' => $arms,
            'tasks' => $tasks,
        ];
    }

    /**
     * The two arms the claim needs: the project as an agent meets it every
     * day, and the same checkout without the map, its guidance and its
     * tools. Knowledge stays in both, so the difference is the map alone.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function defaultArms(): array
    {
        return [
            'map' => [],
            'bare' => [
                'remove' => self::MAP_PATHS,
                'keep' => array_values(array_unique([
                    KnowledgeLocation::DEFAULT,
                    SourcePathRelativizer::relativize(EtruscanConfig::knowledgePath()),
                ])),
                'strip' => ['CLAUDE.md' => self::MAP_GUIDANCE, 'AGENTS.md' => self::MAP_GUIDANCE],
                'env' => ['ETRUSCAN_TOOLS' => 'false'],
            ],
        ];
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * @return list<string>
     */
    private function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, static fn (mixed $item): bool => is_string($item) && $item !== '')) : [];
    }
}
