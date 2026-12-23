<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\EtruscanServiceProvider;
use WellDigit\Etruscan\Mcp\Tools\LookupNode;
use WellDigit\Etruscan\Services\EvalPlanLoader;
use WellDigit\Etruscan\Services\EvalSummary;
use WellDigit\Etruscan\Utilities\Git;

function evalGit(string $root, string ...$arguments): void
{
    Git::run($root, ['-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.com', '-c', 'commit.gpgsign=false', ...array_values($arguments)]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function evalPlan(string $path, string $root, string $agent, array $overrides = []): void
{
    $check = escapeshellarg(PHP_BINARY).' -r '.escapeshellarg('exit(is_file("answer.txt") ? 0 : 1);');
    $plan = array_replace([
        'root' => $root,
        'agent' => [PHP_BINARY, $agent, '{prompt}'],
        'runs' => 2,
        'timeout' => 60,
        'link' => ['vendor'],
        'tasks' => [
            'answer' => ['prompt' => 'Write the answer.', 'check' => $check],
        ],
    ], $overrides);

    File::put($path, '<?php return '.var_export($plan, true).';');
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/etruscan-eval-'.uniqid();
    $this->outside = $this->root.'-outside';
    File::ensureDirectoryExists($this->root.'/.etruscan/.reports');
    File::ensureDirectoryExists($this->root.'/vendor/acme');
    File::ensureDirectoryExists($this->outside);
    $this->root = (string) realpath($this->root);

    File::put($this->root.'/CLAUDE.md', "# Project\n\n=== foundation rules ===\n\nKeep it tidy.\n\n=== welldigit/etruscan rules ===\n\n## Etruscan\n\n@.etruscan/map.md\n\nUse the map tools.\n\n=== pint rules ===\n\nRun pint.\n");
    File::put($this->root.'/.etruscan/map.md', "# Codebase map\n");
    File::put($this->root.'/.etruscan/.reports/usage.jsonl', "{\"old\":1}\n");
    File::put($this->root.'/.gitignore', "/vendor/\n");
    File::put($this->root.'/vendor/acme/lib.php', '<?php');

    // A fake agent: answers, uses the map tools when it has them, and
    // reports what Claude Code reports, cheaper when the map is there.
    $this->agent = $this->outside.'/agent.php';
    File::put($this->agent, <<<'PHP'
        <?php
        $hasMap = is_dir('.etruscan') && str_contains((string) @file_get_contents('CLAUDE.md'), '@.etruscan/map.md') && getenv('ETRUSCAN_TOOLS') !== 'false';
        file_put_contents('answer.txt', $argv[1]);
        if ($hasMap) {
            file_put_contents('.etruscan/.reports/usage.jsonl', "{}\n{}\n", FILE_APPEND);
        }
        echo "starting\n";
        echo json_encode([
            'type' => 'result',
            'is_error' => false,
            'num_turns' => $hasMap ? 4 : 8,
            'total_cost_usd' => $hasMap ? 0.25 : 0.5,
            'usage' => ['input_tokens' => $hasMap ? 1000 : 2000, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0, 'output_tokens' => 0],
        ]), "\n";
        PHP);

    evalGit($this->root, 'init', '-q');
    evalGit($this->root, 'add', '.');
    evalGit($this->root, 'commit', '-q', '-m', 'project');

    $this->plan = $this->outside.'/etruscan-eval.php';
    evalPlan($this->plan, $this->root, $this->agent);

    config()->set('etruscan.vault_path', $this->outside.'/vault');
});

afterEach(function () {
    Git::run($this->root, ['worktree', 'prune']);
    File::deleteDirectory($this->root);
    File::deleteDirectory($this->outside);
});

test('the same task runs with and without the map in fresh worktrees, and the summary compares them', function () {
    expect(Artisan::call('etruscan:eval', ['plan' => $this->plan]))->toBe(0);
    $output = Artisan::output();

    expect($output)->toContain('4 run(s): 1 task(s) × 2 arm(s) × 2')
        ->toContain('passed in')
        ->toContain('1,000 tokens')
        ->toContain('map vs bare')
        ->toContain('-50%')
        ->toContain('Some cells rest on 2 run(s)');

    $files = File::glob($this->outside.'/vault/.reports/eval/etruscan-eval-*.jsonl');
    expect($files)->toHaveCount(1);

    /** @var list<array<string, mixed>> $rows */
    $rows = array_values(array_map(static fn (string $line): mixed => json_decode($line, true), array_filter(explode("\n", File::get($files[0])))));
    $map = array_values(array_filter($rows, static fn (array $row): bool => $row['arm'] === 'map'));
    $bare = array_values(array_filter($rows, static fn (array $row): bool => $row['arm'] === 'bare'));

    expect($rows)->toHaveCount(4)
        ->and(array_column($rows, 'arm'))->toBe(['map', 'bare', 'bare', 'map'])
        ->and($map[0]['passed'] ?? null)->toBeTrue()
        ->and($map[0]['map_calls'] ?? null)->toBe(2)
        ->and($map[0]['turns'] ?? null)->toBe(4)
        ->and($map[0]['tokens'] ?? null)->toBe(['input' => 1000, 'cache_creation' => 0, 'cache_read' => 0, 'output' => 0, 'total' => 1000])
        ->and($map[0]['cost_usd'] ?? null)->toBe(0.25)
        ->and($map[0]['files_changed'] ?? null)->toBe(2)
        ->and($bare[0]['map_calls'] ?? null)->toBe(0)
        ->and($bare[0]['turns'] ?? null)->toBe(8)
        ->and($bare[0]['files_changed'] ?? null)->toBe(1)
        ->and(array_key_exists('worktree', $bare[0]) && $bare[0]['worktree'] === null)->toBeTrue();

    // The checkout itself is untouched, and every worktree is gone.
    expect(trim((string) Git::run($this->root, ['status', '--porcelain'])))->toBe('')
        ->and(substr_count((string) Git::run($this->root, ['worktree', 'list']), "\n"))->toBe(1);

    expect(Artisan::call('etruscan:eval', ['--report' => [$files[0], $files[0]]]))->toBe(0)
        ->and(Artisan::output())->toContain('map vs bare')->toContain('4/4');
});

test('--keep leaves the worktree with the bare arm applied: no vault, no map guidance, the rest of the guidelines kept', function () {
    expect(Artisan::call('etruscan:eval', ['plan' => $this->plan, '--runs' => 1, '--arm' => ['bare'], '--keep' => true]))->toBe(0);

    $files = File::glob($this->outside.'/vault/.reports/eval/*.jsonl');
    $row = json_decode(trim(File::get($files[0])), true);
    $worktree = is_array($row) && is_string($row['worktree'] ?? null) ? $row['worktree'] : '';
    $guidelines = File::get($worktree.'/CLAUDE.md');

    expect(is_dir($worktree.'/.etruscan'))->toBeFalse()
        ->and(is_link($worktree.'/vendor'))->toBeTrue()
        ->and($guidelines)->toContain('Keep it tidy.')->toContain('Run pint.')->not->toContain('etruscan')
        ->and(File::get($worktree.'/answer.txt'))->toBe('Write the answer.');

    Git::run($this->root, ['worktree', 'remove', '--force', $worktree]);
    File::deleteDirectory(dirname($worktree));
});

test('a dry run lists the schedule, arms taking turns, and filters by task and arm', function () {
    evalPlan($this->plan, $this->root, $this->agent, ['tasks' => ['one' => 'First prompt.', 'two' => ['prompt' => 'Second.', 'ref' => 'HEAD']]]);

    $this->artisan('etruscan:eval', ['plan' => $this->plan, '--dry-run' => true, '--runs' => 2])
        ->expectsOutputToContain('8 run(s): 2 task(s) × 2 arm(s) × 2')
        ->expectsOutputToContain('one · map · run 1')
        ->expectsOutputToContain('two · bare · run 2')
        ->assertSuccessful();

    $this->artisan('etruscan:eval', ['plan' => $this->plan, '--dry-run' => true, '--task' => ['two'], '--arm' => ['map']])
        ->expectsOutputToContain('2 run(s): 1 task(s) × 1 arm(s) × 2')
        ->assertSuccessful();

    $this->artisan('etruscan:eval', ['plan' => $this->plan, '--task' => ['three']])
        ->expectsOutputToContain('Unknown task [three]; the plan has: one, two.')
        ->assertFailed();
});

test('a plan that cannot run says what to fix', function (mixed $plan, string $message) {
    File::put($this->plan, '<?php return '.var_export($plan, true).';');

    $this->artisan('etruscan:eval', ['plan' => $this->plan])->expectsOutputToContain($message)->assertFailed();
})->with([
    'not an array' => ['nope', 'must return an array'],
    'no tasks' => [['tasks' => []], 'lists no tasks'],
    'no prompt' => [['tasks' => ['a' => ['check' => 'true']]], 'Task [a]'],
    'no prompt slot' => [['agent' => ['claude', '-p'], 'tasks' => ['a' => 'Do it.']], '{prompt}'],
    'bad arm' => [['arms' => ['map' => 'yes'], 'tasks' => ['a' => 'Do it.']], 'Arm [map]'],
]);

test('a missing plan or results file is refused', function () {
    $this->artisan('etruscan:eval', ['plan' => $this->outside.'/none.php'])->expectsOutputToContain('No eval plan at')->assertFailed();
    $this->artisan('etruscan:eval', ['--report' => [$this->outside.'/none.jsonl']])->expectsOutputToContain('No eval results at')->assertFailed();
});

test('a failed setup, a bad ref, a silent agent and a timeout are recorded, not fatal', function () {
    evalPlan($this->plan, $this->root, $this->agent, [
        'arms' => ['only' => []],
        'runs' => 1,
        'tasks' => [
            'setup' => ['prompt' => 'x', 'setup' => 'exit 3'],
            'ref' => ['prompt' => 'x', 'ref' => 'no-such-ref'],
        ],
    ]);

    expect(Artisan::call('etruscan:eval', ['plan' => $this->plan]))->toBe(0)
        ->and(Artisan::output())->toContain('setup failed')->toContain('git worktree add failed for ref [no-such-ref]')->not->toContain('map vs bare');

    File::put($this->agent, "<?php\necho 'no json here';\n");
    evalPlan($this->plan, $this->root, $this->agent, ['arms' => ['only' => []], 'runs' => 1]);
    expect(Artisan::call('etruscan:eval', ['plan' => $this->plan]))->toBe(0);
    $latest = File::glob($this->outside.'/vault/.reports/eval/*.jsonl');
    sort($latest);
    $lines = array_values(array_filter(explode("\n", File::get((string) end($latest)))));
    $row = json_decode((string) end($lines), true);
    expect(is_array($row) ? [$row['tokens'], $row['passed']] : null)->toBe([null, false]);

    File::put($this->agent, "<?php\nsleep(5);\n");
    evalPlan($this->plan, $this->root, $this->agent, ['arms' => ['only' => []], 'runs' => 1, 'timeout' => 1]);
    expect(Artisan::call('etruscan:eval', ['plan' => $this->plan]))->toBe(0)
        ->and(Artisan::output())->toContain('agent timed out after 1 s');
});

test('the summary takes medians, and a difference needs both sides', function () {
    $row = static fn (string $arm, ?int $tokens, ?bool $passed): array => [
        'task' => 't', 'arm' => $arm, 'run' => 1, 'ref' => 'HEAD', 'passed' => $passed, 'agent_exit' => 0, 'agent_error' => false,
        'seconds' => 10.0, 'turns' => null, 'tokens' => $tokens === null ? null : ['input' => $tokens, 'cache_creation' => 0, 'cache_read' => 0, 'output' => 0, 'total' => $tokens],
        'cost_usd' => null, 'files_changed' => 0, 'lines_changed' => 0, 'map_calls' => 0, 'worktree' => null, 'note' => null,
    ];

    $cells = app(EvalSummary::class)->byArm([$row('map', 100, true), $row('map', 300, false), $row('bare', null, null)]);

    expect($cells['map']['tokens'])->toBe(200.0)
        ->and($cells['map']['passed'])->toBe(1)
        ->and($cells['map']['turns'])->toBeNull()
        ->and($cells['bare']['passed'])->toBeNull()
        ->and(EvalSummary::delta(null, 1.0))->toBeNull()
        ->and(EvalSummary::delta(0.0, 1.0))->toBeNull()
        ->and(EvalSummary::delta(200.0, 100.0))->toBe('-50%');
});

test('the default arms compare the project with the same checkout stripped of the map, and the tools can be switched off', function () {
    $arms = EvalPlanLoader::defaultArms();

    expect(array_keys($arms))->toBe(['map', 'bare'])
        ->and($arms['bare']['env'] ?? null)->toBe(['ETRUSCAN_TOOLS' => 'false']);

    config()->set('boost.mcp.tools.include', []);
    config()->set('etruscan.serve_tools', false);
    new EtruscanServiceProvider(app())->packageBooted();

    expect((array) config('boost.mcp.tools.include'))->not->toContain(LookupNode::class);

    config()->set('etruscan.serve_tools', true);
    new EtruscanServiceProvider(app())->packageBooted();

    expect((array) config('boost.mcp.tools.include'))->toContain(LookupNode::class);
});

test('the bare arm keeps the knowledge inside the vault, but none of the notes beside it', function () {
    File::ensureDirectoryExists($this->root.'/.etruscan/knowledge/specs');
    File::put($this->root.'/.etruscan/knowledge/specs/cap.md', "---\nid: cap\ntype: spec\n---\n\nWords.\n");
    File::put($this->root.'/.etruscan/knowledge/ledger.md', "---\nalias: ledger\ngenerated_by: etruscan\n---\n");
    evalGit($this->root, 'add', '.');
    evalGit($this->root, 'commit', '-q', '-m', 'knowledge');

    expect(Artisan::call('etruscan:eval', ['plan' => $this->plan, '--runs' => 1, '--arm' => ['bare'], '--keep' => true]))->toBe(0);

    $files = File::glob($this->outside.'/vault/.reports/eval/*.jsonl');
    $row = json_decode(trim(File::get($files[0])), true);
    $worktree = is_array($row) && is_string($row['worktree'] ?? null) ? $row['worktree'] : '';

    expect(array_map(static fn (SplFileInfo $file): string => $file->getFilename(), File::allFiles($worktree.'/.etruscan', true)))->toBe(['cap.md'])
        ->and(File::get($worktree.'/.etruscan/knowledge/specs/cap.md'))->toContain('Words.');

    Git::run($this->root, ['worktree', 'remove', '--force', $worktree]);
    File::deleteDirectory(dirname($worktree));
});
