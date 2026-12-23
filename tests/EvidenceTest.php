<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Laravel\Mcp\Request;
use WellDigit\Etruscan\Mcp\Tools\LookupNode;
use WellDigit\Etruscan\Services\CodebaseScanner;
use WellDigit\Etruscan\Services\HistoryIndex;
use WellDigit\Etruscan\Services\TestTraceIndex;
use WellDigit\Etruscan\Utilities\EtruscanConfig;

function evidenceGit(string $root, string ...$arguments): void
{
    $command = ['git', '-C', $root, '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.com', '-c', 'commit.gpgsign=false', ...array_values($arguments)];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

    if ($process === false) {
        throw new RuntimeException('git could not be started.');
    }

    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    expect(proc_close($process))->toBe(0, implode(' ', $arguments));
}

function evidenceClass(string $root, string $name, string $body = ''): void
{
    File::put($root.'/src/'.$name.'.php', "<?php\n\nnamespace Fixture\\Evidence;\n\nfinal class {$name}\n{\n{$body}\n}\n");
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/etruscan-evidence-'.uniqid();
    $this->vaultPath = $this->root.'-vault';

    File::ensureDirectoryExists($this->root.'/src');
    File::ensureDirectoryExists($this->root.'/tests');
    $this->root = (string) realpath($this->root);

    evidenceClass($this->root, 'Alpha', '    public function run(Beta $beta): void {}');
    evidenceClass($this->root, 'Beta');
    evidenceClass($this->root, 'Gamma');

    File::put($this->root.'/tests/AlphaTest.php', <<<'TEST'
        <?php

        use Fixture\Evidence\Alpha;

        test('alpha runs', fn () => new Alpha);
        TEST);

    config()->set('etruscan.scanned_folders', [$this->root.'/src']);
    config()->set('etruscan.tests_path', $this->root.'/tests');
    config()->set('etruscan.vault_path', $this->vaultPath);
    config()->set('etruscan.manifest_path', $this->root.'/none.php');
    config()->set('etruscan.knowledge_path', $this->root.'/knowledge');
    config()->set('etruscan.vocabulary', []);
    config()->set('etruscan.history_commits', 500);
});

afterEach(function () {
    File::deleteDirectory($this->root);
    File::deleteDirectory($this->vaultPath);
});

test('generation traces the tests that name each class, with coverage from a Clover report', function () {
    File::put($this->root.'/clover.xml', <<<XML
        <?xml version="1.0"?>
        <coverage>
          <project>
            <file name="{$this->root}/src/Alpha.php">
              <class name="Fixture\\Evidence\\Alpha"><metrics statements="10" coveredstatements="8"/></class>
              <metrics statements="10" coveredstatements="8"/>
            </file>
            <file name="{$this->root}/src/Beta.php">
              <metrics statements="4" coveredstatements="1"/>
            </file>
            <file name="{$this->root}/src/Gamma.php">
              <metrics statements="0" coveredstatements="0"/>
            </file>
          </project>
        </coverage>
        XML);
    config()->set('etruscan.coverage_report', $this->root.'/clover.xml');

    $this->artisan('etruscan:generate')
        ->expectsOutputToContain('Traced tests for 2 item(s)')
        ->assertSuccessful();

    $traces = app(TestTraceIndex::class);

    expect($traces->item($this->vaultPath, 'class:Fixture\Evidence\Alpha'))->toBe(['tests' => [$this->root.'/tests/AlphaTest.php'], 'direct' => [$this->root.'/tests/AlphaTest.php'], 'coverage' => 80.0])
        ->and($traces->item($this->vaultPath, 'class:Fixture\Evidence\Beta'))->toBe(['tests' => [], 'direct' => [], 'coverage' => 25.0])
        ->and($traces->item($this->vaultPath, 'class:Fixture\Evidence\Gamma'))->toBeNull();

    $lookup = fn (string $name): string => (string) app(LookupNode::class)->handle(new Request(['alias' => $name]))->content();

    expect($lookup('Alpha'))->toContain('Evidence:')
        ->toContain('tests: ')
        ->toContain('AlphaTest.php · line coverage 80%')
        ->and($lookup('Beta'))->toContain('tests: no test file mirrors or names it · line coverage 25%')
        ->and($lookup('Gamma'))->toContain('tests: no test file mirrors or names it');
});

test('a mirrored test file is dedicated to its class even when it only goes through a route, and mere mentions are told apart', function () {
    File::ensureDirectoryExists($this->root.'/tests/Feature/Http');
    // Reached only through route(): the class is never named.
    File::put($this->root.'/tests/Feature/Http/GammaTest.php', <<<'TEST'
        <?php

        test('gamma page', fn () => $this->get(route('gamma'))->assertOk());
        TEST);
    // Names Beta while testing something else: a mention, not a dedicated test.
    File::put($this->root.'/tests/WorkflowTest.php', <<<'TEST'
        <?php

        use Fixture\Evidence\Beta;

        covers(Fixture\Evidence\Alpha::class);

        test('workflow', fn () => new Beta);
        TEST);
    // A helper file is never a test, whatever it names.
    File::put($this->root.'/tests/Pest.php', <<<'TEST'
        <?php

        use Fixture\Evidence\Gamma;

        uses()->beforeEach(fn () => new Gamma);
        TEST);

    $this->artisan('etruscan:generate')->assertSuccessful();

    $traces = app(TestTraceIndex::class);
    $alpha = $this->root.'/tests/AlphaTest.php';
    $workflow = $this->root.'/tests/WorkflowTest.php';
    $gamma = $this->root.'/tests/Feature/Http/GammaTest.php';

    expect($traces->item($this->vaultPath, 'class:Fixture\Evidence\Alpha'))->toBe(['tests' => [$alpha, $workflow], 'direct' => [$alpha, $workflow], 'coverage' => null])
        ->and($traces->item($this->vaultPath, 'class:Fixture\Evidence\Beta'))->toBe(['tests' => [$workflow], 'direct' => [], 'coverage' => null])
        ->and($traces->item($this->vaultPath, 'class:Fixture\Evidence\Gamma'))->toBe(['tests' => [$gamma], 'direct' => [$gamma], 'coverage' => null]);

    $lookup = fn (string $name): string => (string) app(LookupNode::class)->handle(new Request(['alias' => $name]))->content();

    expect($lookup('Beta'))->toContain('tests: no dedicated test; named by 1 test file(s) (')
        ->and($lookup('Gamma'))->toContain('tests: ')->toContain('GammaTest.php')->not->toContain('Pest.php');
});

test('a mirrored name shared by two classes goes to the one whose namespace the test folders show', function () {
    File::ensureDirectoryExists($this->root.'/src/Billing');
    File::put($this->root.'/src/Billing/Alpha.php', "<?php\n\nnamespace Fixture\\Evidence\\Billing;\n\nfinal class Alpha {}\n");
    File::ensureDirectoryExists($this->root.'/tests/Billing');
    File::put($this->root.'/tests/Billing/AlphaTest.php', "<?php\n\ntest('billing alpha', fn () => true);\n");

    $this->artisan('etruscan:generate')->assertSuccessful();

    $traces = app(TestTraceIndex::class);

    expect($traces->item($this->vaultPath, 'class:Fixture\Evidence\Billing\Alpha')['direct'] ?? null)->toBe([$this->root.'/tests/Billing/AlphaTest.php'])
        ->and($traces->item($this->vaultPath, 'class:Fixture\Evidence\Alpha')['direct'] ?? null)->toBe([$this->root.'/tests/AlphaTest.php']);
});

test('a missing or malformed coverage report leaves coverage out, and unparseable tests are skipped', function () {
    File::put($this->root.'/tests/Broken.php', '<?php this is not php');
    File::put($this->root.'/clover.xml', '<coverage><unclosed>');
    config()->set('etruscan.coverage_report', $this->root.'/clover.xml');

    $this->artisan('etruscan:generate')->assertSuccessful();

    expect(app(TestTraceIndex::class)->item($this->vaultPath, 'class:Fixture\Evidence\Alpha'))->toBe(['tests' => [$this->root.'/tests/AlphaTest.php'], 'direct' => [$this->root.'/tests/AlphaTest.php'], 'coverage' => null]);

    config()->set('etruscan.coverage_report', $this->root.'/missing.xml');
    config()->set('etruscan.tests_path', $this->root.'/no-tests');

    $this->artisan('etruscan:generate')->expectsOutputToContain('Traced tests for 0 item(s)')->assertSuccessful();
});

test('history counts changes, last change and authors per item, and finds classes that change together', function () {
    evidenceGit($this->root, 'init', '-q');
    evidenceGit($this->root, 'add', '.');
    evidenceGit($this->root, 'commit', '-q', '-m', 'one');
    evidenceClass($this->root, 'Alpha', '    public function run(Beta $beta): int { return 1; }');
    evidenceClass($this->root, 'Beta', '    public int $value = 1;');
    evidenceGit($this->root, 'commit', '-q', '-am', 'two');
    evidenceClass($this->root, 'Alpha', '    public function run(Beta $beta): int { return 2; }');
    File::put($this->root.'/README.md', 'not code');
    evidenceGit($this->root, 'add', '.');
    evidenceGit($this->root, 'commit', '-q', '-m', 'three');

    $this->artisan('etruscan:generate')->assertSuccessful();

    $scanned = app(CodebaseScanner::class)([$this->root.'/src']);
    $history = app(HistoryIndex::class);

    expect($history->write($this->vaultPath, $scanned, $this->root))->toBe(3);

    $alpha = $history->item($this->vaultPath, 'class:Fixture\Evidence\Alpha');

    expect($alpha['changes'] ?? null)->toBe(3)
        ->and($alpha['authors'] ?? null)->toBe(1)
        ->and($alpha['last'] ?? null)->toBe(date('Y-m-d'))
        ->and($alpha['partners'] ?? null)->toBe(['class:Fixture\Evidence\Beta' => 2])
        ->and($history->item($this->vaultPath, 'class:Fixture\Evidence\Gamma')['partners'] ?? null)->toBe([]);

    expect((string) app(LookupNode::class)->handle(new Request(['alias' => 'Alpha']))->content())
        ->toContain('history: 3 change(s) in the last 3 commit(s), last on '.date('Y-m-d').', by 1 author(s) · usually changes with: class:Fixture\Evidence\Beta (2)');

    $this->artisan('etruscan:hotspots', ['--limit' => 2])
        ->expectsOutputToContain('Most-changed items over the last 3 commit(s)')
        ->expectsOutputToContain('class:Fixture\Evidence\Alpha')
        ->assertSuccessful();
});

test('history is off unless a project opts in', function () {
    evidenceGit($this->root, 'init', '-q');
    evidenceGit($this->root, 'add', '.');
    evidenceGit($this->root, 'commit', '-q', '-m', 'one');
    config()->offsetUnset('etruscan.history_commits');

    expect(EtruscanConfig::historyCommits())->toBe(0)
        ->and(app(HistoryIndex::class)->write($this->vaultPath, app(CodebaseScanner::class)([$this->root.'/src']), $this->root))->toBeNull();
});

test('history is skipped when switched off or outside a git repository, and says so on the card', function () {
    $scanned = app(CodebaseScanner::class)([$this->root.'/src']);
    $history = app(HistoryIndex::class);

    expect($history->write($this->vaultPath, $scanned, $this->root))->toBeNull()
        ->and($history->write($this->vaultPath, $scanned, $this->root.'/nowhere'))->toBeNull();

    $this->artisan('etruscan:hotspots')->expectsOutputToContain('No history yet')->assertSuccessful();

    evidenceGit($this->root, 'init', '-q');
    evidenceGit($this->root, 'add', 'src/Alpha.php');
    evidenceGit($this->root, 'commit', '-q', '-m', 'one');

    config()->set('etruscan.history_commits', 0);

    expect($history->write($this->vaultPath, $scanned, $this->root))->toBeNull();

    config()->set('etruscan.history_commits', 50);

    $this->artisan('etruscan:generate')->assertSuccessful();

    expect($history->write($this->vaultPath, $scanned, $this->root))->toBe(1)
        ->and((string) app(LookupNode::class)->handle(new Request(['alias' => 'Gamma']))->content())
        ->toContain('history: unchanged in the last 1 commit(s)');
});

test('the evidence files are rejected when their version or shape is wrong', function () {
    File::ensureDirectoryExists($this->vaultPath.'/.reports');
    $traces = app(TestTraceIndex::class);
    $history = app(HistoryIndex::class);

    File::put($this->vaultPath.'/.reports/'.TestTraceIndex::FILE_NAME, '{"version": 99, "items": {}}');
    File::put($this->vaultPath.'/.reports/'.HistoryIndex::FILE_NAME, '{"version": 99, "commits": 0, "items": {}}');

    expect($traces->read($this->vaultPath))->toBeNull()
        ->and($history->read($this->vaultPath))->toBeNull();

    File::put($this->vaultPath.'/.reports/'.TestTraceIndex::FILE_NAME, '{"version": 1, "items": {"x": {"tests": "no"}}}');
    File::put($this->vaultPath.'/.reports/'.HistoryIndex::FILE_NAME, '{"version": 1, "commits": 0, "items": {"x": {"changes": "many"}}}');

    expect($traces->read($this->vaultPath))->toBeNull()
        ->and($history->read($this->vaultPath))->toBeNull()
        ->and(app(LookupNode::class)->handle(new Request(['alias' => 'Nothing']))->content())->not->toBeNull();
});

test('a test whose folders place it in another part of the code does not mirror a class of the same name', function () {
    File::ensureDirectoryExists($this->root.'/src/Billing/Enums');
    File::put($this->root.'/src/Billing/Enums/Plan.php', "<?php\n\nnamespace Fixture\\Evidence\\Billing\\Enums;\n\nenum Plan: string\n{\n    case Free = 'free';\n}\n");
    File::ensureDirectoryExists($this->root.'/tests/Feature/Admin/Pages');
    File::put($this->root.'/tests/Feature/Admin/Pages/PlanTest.php', "<?php\n\ntest('plan page', fn () => true);\n");
    File::ensureDirectoryExists($this->root.'/tests/Unit/Fixture/Evidence/Billing/Enums');
    File::put($this->root.'/tests/Unit/Fixture/Evidence/Billing/Enums/PlanTest.php', "<?php\n\ntest('plan enum', fn () => true);\n");

    $this->artisan('etruscan:generate')->assertSuccessful();

    expect(app(TestTraceIndex::class)->item($this->vaultPath, 'class:Fixture\Evidence\Billing\Enums\Plan')['direct'] ?? null)
        ->toBe([$this->root.'/tests/Unit/Fixture/Evidence/Billing/Enums/PlanTest.php']);
});
