<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Enums\Provenance;
use WellDigit\Etruscan\Payloads\ScannedClass;
use WellDigit\Etruscan\Services\CodebaseScanner;
use WellDigit\Etruscan\Services\FrontmatterParser;
use WellDigit\Etruscan\Services\KnowledgeBase;
use WellDigit\Etruscan\Services\KnowledgeWriter;
use WellDigit\Etruscan\Services\RuleBaseline;
use WellDigit\Etruscan\Services\RuleSelector;

function knowledgeSource(string $directory, string $refundBody = 'return $this->rate();', string $refundSignature = 'public function refund(int $cents): int'): void
{
    File::ensureDirectoryExists($directory);
    File::put($directory.'/Refunds.php', <<<PHP
        <?php

        namespace Fixture\\Knowledge;

        final class Refunds
        {
            {$refundSignature}
            {
                {$refundBody}
            }

            private function rate(): int
            {
                return 1;
            }
        }
        PHP);
    File::put($directory.'/Ledger.php', <<<'PHP'
        <?php

        namespace Fixture\Knowledge;

        final class Ledger
        {
            public function post(Refunds $refunds): void {}
        }
        PHP);
}

function knowledgeEntry(string $path, string $frontmatter, string $body = 'Words a person wrote.'): void
{
    File::ensureDirectoryExists(dirname($path));
    File::put($path, "---\n".$frontmatter."\n---\n\n".$body."\n");
}

beforeEach(function () {
    $this->fixtureDirectory = sys_get_temp_dir().'/etruscan-knowledge-src-'.uniqid();
    $this->knowledgePath = sys_get_temp_dir().'/etruscan-knowledge-kb-'.uniqid();

    knowledgeSource($this->fixtureDirectory);

    config()->set('etruscan.scanned_folders', [$this->fixtureDirectory]);
    config()->set('etruscan.knowledge_path', $this->knowledgePath);
    config()->set('etruscan.tests_path', $this->knowledgePath.'-tests');
});

afterEach(function () {
    File::deleteDirectory($this->fixtureDirectory);
    File::deleteDirectory($this->knowledgePath);
    File::deleteDirectory($this->knowledgePath.'-tests');
});

test('etruscan:new writes a rule\'s constraint from --from, --forbid and --unless, or commented examples without them', function () {
    $this->artisan('etruscan:new', ['type' => 'rule', 'title' => 'Controllers never touch models', '--from' => 'kind: controller', '--forbid' => '{ kind: model }'])->assertSuccessful();

    $content = File::get($this->knowledgePath.'/rules/controllers-never-touch-models.md');

    expect($content)->toContain("from: { kind: controller }\nforbid: { kind: model }\n# unless: { class: App\\Admin\\** }\n")
        ->and(app(KnowledgeBase::class)()['controllers-never-touch-models']->frontmatter['from'] ?? null)->toBe(['kind' => 'controller']);

    $this->artisan('etruscan:new', ['type' => 'rule', 'title' => 'To be decided'])->assertSuccessful();

    expect(File::get($this->knowledgePath.'/rules/to-be-decided.md'))->toContain("# from: { kind: controller }\n# forbid: { kind: model }\n")
        ->and(File::get($this->knowledgePath.'/rules/controllers-never-touch-models.md'))->not->toContain('# from');

    $this->artisan('etruscan:new', ['type' => 'spec', 'title' => 'No rule lines here', '--from' => 'kind: controller'])->assertSuccessful();

    expect(File::get($this->knowledgePath.'/specs/no-rule-lines-here.md'))->not->toContain('from:');
});

test('etruscan:new scaffolds an entry bound to items, and refuses a duplicate id or an unknown type', function () {
    $this->artisan('etruscan:new', ['type' => 'spec', 'title' => 'Refunds are capped', '--about' => ['Refunds', 'Ledger']])
        ->expectsOutputToContain('Created')
        ->assertSuccessful();

    $path = $this->knowledgePath.'/specs/refunds-are-capped.md';
    $entry = app(KnowledgeBase::class)()['refunds-are-capped'];

    expect(File::exists($path))->toBeTrue()
        ->and($entry->type->value)->toBe('spec')
        ->and($entry->title)->toBe('Refunds are capped')
        ->and($entry->about)->toBe(['Refunds', 'Ledger'])
        ->and($entry->provenance)->toBe(Provenance::Human)
        ->and($entry->strict)->toBeTrue()
        ->and($entry->body)->toContain('## Acceptance');

    $this->artisan('etruscan:new', ['type' => 'spec', 'title' => 'Refunds are capped'])
        ->expectsOutputToContain('already exists')
        ->assertFailed();

    $this->artisan('etruscan:new', ['type' => 'wish', 'title' => 'Anything'])
        ->expectsOutputToContain('Unknown type')
        ->assertFailed();

    $this->artisan('etruscan:new', ['type' => 'note', 'title' => '!!!'])
        ->expectsOutputToContain('Give the entry a title')
        ->assertFailed();

    $this->artisan('etruscan:new', ['type' => 'finding', 'title' => 'Ledger posts twice', '--id' => 'ledger-double-post', '--agent' => true])
        ->assertSuccessful();

    expect(app(KnowledgeBase::class)()['ledger-double-post']->provenance)->toBe(Provenance::AgentProposed);

    File::ensureDirectoryExists($this->knowledgePath.'/decisions');
    File::put($this->knowledgePath.'/decisions/taken.md', 'occupied');

    $this->artisan('etruscan:new', ['type' => 'decision', 'title' => 'Taken'])
        ->expectsOutputToContain('A file already exists')
        ->assertFailed();
});

test('every type scaffolds with its own prompt', function (string $type, string $prompt) {
    $this->artisan('etruscan:new', ['type' => $type, 'title' => 'Sample '.$type])->assertSuccessful();

    expect(app(KnowledgeBase::class)()['sample-'.$type]->body)->toContain($prompt);
})->with([
    ['page', 'How this part of the system works'],
    ['spec', 'What the system must do'],
    ['decision', 'What was decided'],
    ['finding', 'What to do (or avoid)'],
    ['note', 'What to know about this class'],
    ['rule', 'Why this rule exists'],
    ['term', 'What the word means'],
]);

test('verify --unstamped stamps missing witnesses and never moves an existing one', function () {
    knowledgeEntry($this->knowledgePath.'/decisions/cap.md', "id: cap\ntype: decision\ntitle: Refunds are capped\nabout:\n  - Refunds\n  - Ledger");

    $this->artisan('etruscan:check')->expectsOutputToContain('has no witness yet for Refunds, Ledger');

    $this->artisan('etruscan:verify', ['--unstamped' => true])
        ->expectsOutputToContain('Stamped new links in 1 entry')
        ->assertSuccessful();

    $entry = app(KnowledgeBase::class)()['cap'];

    expect(array_keys($entry->witness))->toBe(['Ledger', 'Refunds'])
        ->and(File::get($entry->path))->toContain("\n\nWords a person wrote.\n");

    $this->artisan('etruscan:check')
        ->expectsOutputToContain('No problems found')
        ->assertSuccessful();

    // A private change leaves the public surface alone: the words still hold.
    knowledgeSource($this->fixtureDirectory, refundBody: 'return $this->rate() * 2;');
    $this->artisan('etruscan:verify', ['--unstamped' => true])->doesntExpectOutputToContain('Stamped new links in 1');
    $this->artisan('etruscan:check')->expectsOutputToContain('No problems found');

    // A public change drifts it, and stamping does not paper over that.
    knowledgeSource($this->fixtureDirectory, refundSignature: 'public function refund(int $cents, string $reason): int');
    $this->artisan('etruscan:verify', ['--unstamped' => true])->assertSuccessful();

    $this->artisan('etruscan:check')
        ->expectsOutputToContain('Knowledge [cap] has drifted: Refunds changed since a person last checked it')
        ->assertSuccessful();

    $this->artisan('etruscan:verify', ['ids' => ['cap']])
        ->expectsOutputToContain('Verified [cap]')
        ->assertSuccessful();

    $this->artisan('etruscan:check')->expectsOutputToContain('No problems found');
});

test('a strict entry witnesses the whole body, so a private change drifts it', function () {
    knowledgeEntry($this->knowledgePath.'/decisions/rate.md', "id: rate\ntype: decision\ntitle: The refund rate\nstrict: true\nabout: [Refunds]");

    $this->artisan('etruscan:verify', ['--unstamped' => true])->assertSuccessful();

    knowledgeSource($this->fixtureDirectory, refundBody: 'return $this->rate() * 2;');

    $this->artisan('etruscan:check')->expectsOutputToContain('Knowledge [rate] has drifted');
});

test('check reports broken references and malformed knowledge as errors', function () {
    knowledgeEntry($this->knowledgePath.'/a.md', "id: gone\ntype: note\ntitle: Gone\nabout: [Fixture\\Knowledge\\Vanished]");
    knowledgeEntry($this->knowledgePath.'/b.md', "id: twin\ntype: note\ntitle: One");
    knowledgeEntry($this->knowledgePath.'/c.md', "id: twin\ntype: note\ntitle: Two");
    knowledgeEntry($this->knowledgePath.'/d.md', "type: note\ntitle: No id");
    knowledgeEntry($this->knowledgePath.'/e.md', "id: odd\ntype: wish\ntitle: Odd type");
    knowledgeEntry($this->knowledgePath.'/f.md', 'title: Not knowledge, just a markdown file with frontmatter');
    File::put($this->knowledgePath.'/g.md', 'No frontmatter at all.');

    $this->artisan('etruscan:check')
        ->expectsOutputToContain('Knowledge [gone] is about [Fixture\Knowledge\Vanished], which names no scanned class')
        ->expectsOutputToContain('Knowledge id [twin] is used by two files')
        ->expectsOutputToContain('has a type but no id')
        ->expectsOutputToContain('Knowledge [odd]')
        ->assertFailed();
});

test('an unknown provenance is reported and treated as agent-proposed', function () {
    knowledgeEntry($this->knowledgePath.'/x.md', "id: x\ntype: note\ntitle: X\nprovenance: robot");

    $knowledgeBase = app(KnowledgeBase::class);

    expect($knowledgeBase()['x']->provenance)->toBe(Provenance::AgentProposed)
        ->and($knowledgeBase->problems[0])->toContain('unknown provenance');
});

test('etruscan:approve promotes an agent-proposed entry and leaves a human one alone', function () {
    knowledgeEntry($this->knowledgePath.'/f.md', "id: draft\ntype: finding\ntitle: Draft\nprovenance: agent-proposed");
    knowledgeEntry($this->knowledgePath.'/g.md', "id: mine\ntype: finding\ntitle: Mine");

    $this->artisan('etruscan:approve', ['ids' => ['draft']])->expectsOutputToContain('Approved [draft]')->assertSuccessful();
    $this->artisan('etruscan:approve', ['ids' => ['mine']])->expectsOutputToContain('already human')->assertSuccessful();
    $this->artisan('etruscan:approve', ['ids' => ['nobody']])->expectsOutputToContain('No knowledge entry [nobody]; nothing was changed')->assertFailed();
    $this->artisan('etruscan:verify', ['ids' => ['nobody']])->expectsOutputToContain('No knowledge entry [nobody]; nothing was changed')->assertFailed();

    expect(app(KnowledgeBase::class)()['draft']->provenance)->toBe(Provenance::HumanApproved);
});

test('the writer touches only the witness and provenance lines', function () {
    $path = $this->knowledgePath.'/w.md';
    File::ensureDirectoryExists($this->knowledgePath);
    File::put($path, "---\r\nid: w\r\ntype: note\r\n# a comment\r\nwitness:\r\n  \"old\": 1\r\n---\r\nBody\r\n");

    $writer = app(KnowledgeWriter::class);
    $writer->writeWitness($path, ['b' => '2', 'a' => '1']);
    $writer->writeProvenance($path, 'human-approved');

    expect(File::get($path))->toBe("---\r\nid: w\r\ntype: note\r\n# a comment\r\nwitness:\r\n  \"a\": 1\r\n  \"b\": 2\r\nprovenance: human-approved\r\n---\r\nBody\r\n");

    $writer->writeWitness($path, []);

    expect(File::get($path))->not->toContain('witness:');

    File::put($path, 'plain');
    $writer->writeWitness($path, ['a' => '1']);

    expect(File::get($path))->toBe('plain');
});

test('the frontmatter parser reads inline lists and maps and skips files without frontmatter', function () {
    $parser = new FrontmatterParser;

    $parsed = $parser("---\nabout: [a, 'b']\nmeta: { owner: billing, tags: [x, y] }\nquoted: \"yes: really\"\n---\nBody");

    expect($parser('no frontmatter'))->toBeNull()
        ->and($parsed['frontmatter'] ?? null)->toBe([
            'about' => ['a', 'b'],
            'meta' => ['owner' => 'billing', 'tags' => ['x', 'y']],
            'quoted' => 'yes: really',
        ]);
});

function specFixtures(string $sourceDirectory, string $testsDirectory): void
{
    File::put($sourceDirectory.'/Policy.php', <<<'PHP'
        <?php

        namespace Fixture\Knowledge;

        use WellDigit\Etruscan\Attributes\EtruscanSpec;

        #[\EtruscanSpec('cap')]
        final class Policy
        {
            #[EtruscanSpec('cap', 'ghost')]
            public function allow(): bool
            {
                return true;
            }
        }
        PHP);

    File::ensureDirectoryExists($testsDirectory.'/Feature');
    File::put($testsDirectory.'/Feature/RefundTest.php', <<<'PHP'
        <?php

        test('a refund above the charge is refused', fn () => true)->group('cap', 'billing');
        PHP);
    File::put($testsDirectory.'/Feature/LegacyTest.php', <<<'SOURCE'
        <?php

        use PHPUnit\Framework\Attributes\Group;

        final class LegacyTest
        {
            #[Group('legacy-cap')]
            public function testIt(): void {}

            /** @group annotated-cap */
            public function testOld(): void {}
        }
        SOURCE);
}

test('the scanner reads spec ids from class and method attributes, in either spelling', function () {
    specFixtures($this->fixtureDirectory, $this->knowledgePath.'-tests');

    $specs = [];

    foreach (app(CodebaseScanner::class)([$this->fixtureDirectory]) as $class) {
        $specs[$class->fqcn] = $class->specs;
    }

    expect($specs['Fixture\Knowledge\Policy'])->toBe(['cap', 'ghost'])
        ->and($specs['Fixture\Knowledge\Ledger'])->toBe([])
        ->and(new EtruscanSpec('a', 'b')->ids)->toBe(['a', 'b'])
        ->and(new WellDigit\Etruscan\Attributes\EtruscanSpec('c')->ids)->toBe(['c']);
});

test('check reports active specs with no bound code or no tagged test, and spec ids that name nothing', function () {
    knowledgeEntry($this->knowledgePath.'/specs/cap.md', "id: cap\ntype: spec\ntitle: Refunds are capped");
    knowledgeEntry($this->knowledgePath.'/specs/later.md', "id: later\ntype: spec\ntitle: Not yet\nstatus: draft");

    $this->artisan('etruscan:check')
        ->expectsOutputToContain('Spec [cap] is not linked to any code')
        ->expectsOutputToContain("Spec [cap] has no tests: tag one with ->group('cap')")
        ->doesntExpectOutputToContain('Spec [later]')
        ->assertSuccessful();

    specFixtures($this->fixtureDirectory, $this->knowledgePath.'-tests');

    $this->artisan('etruscan:check')
        ->doesntExpectOutputToContain('Spec [cap]')
        ->expectsOutputToContain("Fixture\Knowledge\Policy declares #[\EtruscanSpec('ghost')], but no entry with that id is in the knowledge folder.")
        ->assertSuccessful();
});

function ledgerRule(string $path, string $extra = ''): void
{
    knowledgeEntry($path, "id: ledger-no-refunds\ntype: rule\ntitle: The ledger never calls refunds\nfrom: { class: Fixture\\Knowledge\\Ledger }\nforbid: { class: \"**\\Refunds\" }".$extra, 'The ledger records; it does not decide.');
}

test('check fails on a rule violation, and a warning-severity or exempted rule does not fail it', function () {
    ledgerRule($this->knowledgePath.'/rules/ledger.md');

    $this->artisan('etruscan:check')
        ->expectsOutputToContain('Rule [ledger-no-refunds] The ledger never calls refunds: Fixture\Knowledge\Ledger (class) references Fixture\Knowledge\Refunds (class).')
        ->assertFailed();

    ledgerRule($this->knowledgePath.'/rules/ledger.md', "\nseverity: warning");

    $this->artisan('etruscan:check')->expectsOutputToContain('Rule [ledger-no-refunds]')->assertSuccessful();

    ledgerRule($this->knowledgePath.'/rules/ledger.md', "\nunless: { kind: [class] }");

    $this->artisan('etruscan:check')->doesntExpectOutputToContain('Rule [ledger-no-refunds]')->assertSuccessful();

    ledgerRule($this->knowledgePath.'/rules/ledger.md', "\nstatus: retired");

    $this->artisan('etruscan:check')->doesntExpectOutputToContain('Rule [ledger-no-refunds]')->assertSuccessful();
});

test('the baseline accepts today\'s violations, fails new ones and asks to shrink when old ones are fixed', function () {
    ledgerRule($this->knowledgePath.'/rules/ledger.md');
    $this->artisan('etruscan:verify', ['--unstamped' => true])->assertSuccessful();

    $this->artisan('etruscan:check', ['--baseline' => true])
        ->expectsOutputToContain('Wrote 1 rule violation(s)')
        ->assertSuccessful();

    expect(json_decode(File::get(RuleBaseline::path()), true))->toBe([
        'version' => RuleBaseline::VERSION,
        'violations' => ['ledger-no-refunds|class:Fixture\Knowledge\Ledger|class:Fixture\Knowledge\Refunds'],
    ]);

    $this->artisan('etruscan:check')
        ->expectsOutputToContain('1 known rule violation(s) accepted by the baseline')
        ->doesntExpectOutputToContain('references Fixture')
        ->assertSuccessful();

    // A second class breaking the rule is new, so it fails.
    File::put($this->fixtureDirectory.'/SubLedger.php', <<<'PHP'
        <?php

        namespace Fixture\Knowledge;

        final class SubLedger
        {
            public function post(Refunds $refunds): void {}
        }
        PHP);
    ledgerRule($this->knowledgePath.'/rules/ledger.md');
    File::put($this->knowledgePath.'/rules/ledger.md', str_replace('{ class: Fixture\Knowledge\Ledger }', '{ class: "Fixture\Knowledge\*Ledger" }', File::get($this->knowledgePath.'/rules/ledger.md')));

    $this->artisan('etruscan:check')
        ->expectsOutputToContain('Fixture\Knowledge\SubLedger (class) references Fixture\Knowledge\Refunds')
        ->assertFailed();

    // Fixing the old violation leaves a stale baseline entry, reported once.
    File::delete($this->fixtureDirectory.'/SubLedger.php');
    File::put($this->fixtureDirectory.'/Ledger.php', "<?php\n\nnamespace Fixture\\Knowledge;\n\nfinal class Ledger {}\n");
    $this->artisan('etruscan:verify', ['--unstamped' => true])->assertSuccessful();

    $this->artisan('etruscan:check')
        ->expectsOutputToContain('1 baselined rule violation(s) no longer occur')
        ->assertSuccessful();

    File::put(RuleBaseline::path(), '{"version": 99}');

    expect(app(RuleBaseline::class)->read())->toBe([]);
});

test('a rule without both selectors is reported as malformed', function () {
    knowledgeEntry($this->knowledgePath.'/rules/bad.md', "id: bad\ntype: rule\ntitle: Bad\nfrom: [controller]");

    $this->artisan('etruscan:check')
        ->expectsOutputToContain('Rule [bad] needs a from and a forbid selector')
        ->assertFailed();
});

test('rule selectors match classes and kinds, and reject malformed shapes', function () {
    $selector = RuleSelector::parse(['Kind' => 'controller', 'class' => ['App\Billing\**', 'App\Payments\**']]);

    expect($selector)->toBe(['kind' => ['controller'], 'class' => ['App\Billing\**', 'App\Payments\**']])
        ->and(RuleSelector::matches($selector ?? [], 'App\Payments\X', 'Controller'))->toBeTrue()
        ->and(RuleSelector::matches($selector ?? [], 'App\Admin\X', 'controller'))->toBeFalse()
        ->and(RuleSelector::matches($selector ?? [], 'App\Billing\X', 'model'))->toBeFalse()
        ->and(RuleSelector::describe($selector ?? []))->toBe('kind controller, class App\Billing\**|App\Payments\**')
        ->and(RuleSelector::parse(['domain' => 'billing']))->toBeNull()
        ->and(RuleSelector::parse(['controller']))->toBeNull()
        ->and(RuleSelector::parse([]))->toBeNull()
        ->and(RuleSelector::parse('kind'))->toBeNull()
        ->and(RuleSelector::parse(['kind' => []]))->toBeNull()
        ->and(RuleSelector::parse(['kind' => [1]]))->toBeNull()
        ->and(RuleSelector::parse(['kind' => ['a' => 'b']]))->toBeNull();
});

function knowledgeTuning(string $directory, string $members): void
{
    File::put($directory.'/Tuning.php', "<?php\n\nnamespace Fixture\\Knowledge;\n\nfinal class Tuning\n{\n{$members}\n\n    public function runs(): int\n    {\n        return self::RUNS;\n    }\n}\n");
    File::put($directory.'/State.php', "<?php\n\nnamespace Fixture\\Knowledge;\n\nenum State: string\n{\n    case Open = 'open';\n    case Closed = 'closed';\n}\n");
}

test('a public constant, an enum case or a public property changing drifts the specs about them; a private one does not', function () {
    knowledgeTuning($this->fixtureDirectory, "    public const int RUNS = 3;\n    private const int SECRET = 1;\n    public int \$limit = 10;");
    knowledgeEntry($this->knowledgePath.'/specs/runs.md', "id: runs\ntype: spec\ntitle: Three runs per prompt\nabout: [Tuning, State]");

    $this->artisan('etruscan:verify', ['--unstamped' => true])->assertSuccessful();
    $this->artisan('etruscan:check')->doesntExpectOutputToContain('Knowledge [runs]');

    knowledgeTuning($this->fixtureDirectory, "    public const int RUNS = 3;\n    private const int SECRET = 2;\n    public int \$limit = 10;");
    $this->artisan('etruscan:check')->doesntExpectOutputToContain('Knowledge [runs] has drifted');

    knowledgeTuning($this->fixtureDirectory, "    public const int RUNS = 4;\n    private const int SECRET = 2;\n    public int \$limit = 10;");
    $this->artisan('etruscan:check')->expectsOutputToContain('Knowledge [runs] has drifted: Tuning changed');

    $this->artisan('etruscan:verify', ['ids' => ['runs']])->assertSuccessful();
    knowledgeTuning($this->fixtureDirectory, "    public const int RUNS = 4;\n    private const int SECRET = 2;\n    public int \$limit = 15;");
    $this->artisan('etruscan:check')->expectsOutputToContain('Knowledge [runs] has drifted: Tuning changed');

    $this->artisan('etruscan:verify', ['ids' => ['runs']])->assertSuccessful();
    File::put($this->fixtureDirectory.'/State.php', "<?php\n\nnamespace Fixture\\Knowledge;\n\nenum State: string\n{\n    case Open = 'open';\n    case Closed = 'closed';\n    case Dominant = 'dominant';\n}\n");
    $this->artisan('etruscan:check')->expectsOutputToContain('Knowledge [runs] has drifted: State changed');
});

test('a witness stamped before the surface covered constants, or in the other mode, is restamped rather than reported as drift', function () {
    knowledgeTuning($this->fixtureDirectory, '    public const int RUNS = 3;');
    $scanned = [];

    foreach (app(CodebaseScanner::class)([$this->fixtureDirectory]) as $class) {
        $scanned[$class->fqcn] = $class;
    }

    $tuning = $scanned['Fixture\Knowledge\Tuning'];
    $ledger = $scanned['Fixture\Knowledge\Ledger'];

    expect($tuning->legacyHashes[2])->not->toBe($tuning->surfaceHash)
        ->and($ledger->legacyHashes[2])->toBe($ledger->surfaceHash);

    // Stamped by 1.5, whose surface was the header and the methods only.
    knowledgeEntry($this->knowledgePath.'/specs/runs.md', "id: runs\ntype: spec\ntitle: Three runs\nabout: [Tuning]\nwitness:\n  \"Tuning\": {$tuning->legacyHashes[2]}");
    // Stamped in surface mode, then switched to strict without a code change.
    knowledgeEntry($this->knowledgePath.'/specs/strict.md', "id: strict\ntype: spec\ntitle: Strict now\nstrict: true\nabout: [Tuning]\nwitness:\n  \"Tuning\": {$tuning->surfaceHash}");
    // Stamped in strict mode, then switched back.
    knowledgeEntry($this->knowledgePath.'/specs/loose.md', "id: loose\ntype: spec\ntitle: Loose now\nabout: [Tuning]\nwitness:\n  \"Tuning\": {$tuning->bodyHash}");

    $this->artisan('etruscan:check')
        ->doesntExpectOutputToContain('has drifted')
        ->expectsOutputToContain('Knowledge [runs] has no witness yet for Tuning')
        ->expectsOutputToContain('Knowledge [strict] has no witness yet for Tuning')
        ->expectsOutputToContain('Knowledge [loose] has no witness yet for Tuning');

    $this->artisan('etruscan:verify', ['--unstamped' => true])->expectsOutputToContain('Stamped new links in 3 entr')->assertSuccessful();

    $entries = app(KnowledgeBase::class)();

    expect($entries['runs']->witness)->toBe(['Tuning' => $tuning->surfaceHash])
        ->and($entries['strict']->witness)->toBe(['Tuning' => $tuning->bodyHash])
        ->and($entries['loose']->witness)->toBe(['Tuning' => $tuning->surfaceHash]);

    $this->artisan('etruscan:check')->doesntExpectOutputToContain('has drifted')->doesntExpectOutputToContain('no witness yet');
});

test('a rule a YAML formatter spread over several lines is read as written', function () {
    knowledgeEntry($this->knowledgePath.'/rules/ledger.md', implode("\n", [
        'id: ledger-no-refunds',
        'type: rule',
        'title: The ledger never calls refunds',
        'from:',
        '  {',
        '    class: Fixture\Knowledge\Ledger,',
        '    kind: [class],',
        '  }',
        'forbid: {',
        '    kind: [class, model],',
        '    class:',
        '      [',
        '        "**\Refunds",',
        "        '**\Nothing',",
        '      ],',
        '  }',
        'witness:',
        '  "Ledger": abc',
    ]));

    $entry = app(KnowledgeBase::class)()['ledger-no-refunds'];

    expect($entry->frontmatter['from'])->toBe(['class' => 'Fixture\Knowledge\Ledger', 'kind' => ['class']])
        ->and($entry->frontmatter['forbid'])->toBe(['kind' => ['class', 'model'], 'class' => ['**\Refunds', '**\Nothing']])
        ->and($entry->witness)->toBe(['Ledger' => 'abc']);

    $this->artisan('etruscan:check')
        ->expectsOutputToContain('Rule [ledger-no-refunds] The ledger never calls refunds: Fixture\Knowledge\Ledger (class) references Fixture\Knowledge\Refunds (class).')
        ->assertFailed();
});

test('a selector value with stray brackets or commas is malformed, and a selector matching nothing warns', function () {
    expect(RuleSelector::parse(['tier' => 'infrastructure,']))->toBeNull()
        ->and(RuleSelector::parse(['kind' => '[class, ai-agent],']))->toBeNull()
        ->and(RuleSelector::parse(['kind' => ['{class}']]))->toBeNull();

    // What a multi-line map looked like to the parser before it read them.
    knowledgeEntry($this->knowledgePath.'/rules/garbled.md', "id: garbled\ntype: rule\ntitle: Garbled\nfrom: { class: Fixture\\Knowledge\\Ledger }\nforbid:\n  tier: infrastructure,\n  kind: [class],");

    $this->artisan('etruscan:check')
        ->expectsOutputToContain('Rule [garbled] needs a from and a forbid selector')
        ->assertFailed();

    File::delete($this->knowledgePath.'/rules/garbled.md');
    knowledgeEntry($this->knowledgePath.'/rules/typo.md', "id: typo\ntype: rule\ntitle: Typo\nfrom: { class: Fixture\\Knowledge\\Ledgr }\nforbid: { kind: controller }");

    $this->artisan('etruscan:check')
        ->expectsOutputToContain('Rule [typo] checks nothing: its from selector (class Fixture\Knowledge\Ledgr) matches no scanned class.')
        ->expectsOutputToContain('Rule [typo] checks nothing: its forbid selector (kind controller) matches no scanned class.')
        ->assertSuccessful();
});

test('an agent-proposed rule only warns until a person approves it', function () {
    ledgerRule($this->knowledgePath.'/rules/ledger.md', "\nprovenance: agent-proposed");

    $this->artisan('etruscan:check')
        ->expectsOutputToContain('The rule is agent-proposed, so this only warns; php artisan etruscan:approve ledger-no-refunds enforces it.')
        ->assertSuccessful();

    $this->artisan('etruscan:approve', ['ids' => ['ledger-no-refunds']])->assertSuccessful();

    $this->artisan('etruscan:check')
        ->doesntExpectOutputToContain('agent-proposed')
        ->assertFailed();
});

test('a strict entry ignores whitespace, comments and renamed locals, but not a changed value', function () {
    $members = static fn (string $body): string => "    private const array THRESHOLDS = [30, 14, 7, 1];\n\n    public function warn(int \$daysLeft): bool\n    {\n{$body}\n    }";
    knowledgeTuning($this->fixtureDirectory, $members("        \$thresholds = self::THRESHOLDS;\n\n        return in_array(\$daysLeft, \$thresholds, true);"));
    knowledgeEntry($this->knowledgePath.'/specs/expiry.md', "id: expiry\ntype: spec\ntitle: Expiry warnings\nstrict: true\nabout: [Tuning]");

    $this->artisan('etruscan:verify', ['--unstamped' => true])->assertSuccessful();

    // Reformatted, commented and a local renamed: the same code.
    knowledgeTuning($this->fixtureDirectory, $members("        // The days we warn on.\n        \$warnOn   =   self::THRESHOLDS;\n        return in_array( \$daysLeft,\n            \$warnOn, true );"));
    $this->artisan('etruscan:check')->doesntExpectOutputToContain('Knowledge [expiry] has drifted');

    // A parameter is part of the call contract: renaming it drifts.
    knowledgeTuning($this->fixtureDirectory, str_replace('$daysLeft', '$days', $members("        \$thresholds = self::THRESHOLDS;\n\n        return in_array(\$daysLeft, \$thresholds, true);")));
    $this->artisan('etruscan:check')->expectsOutputToContain('Knowledge [expiry] has drifted: Tuning changed');

    // A private value changing drifts.
    knowledgeTuning($this->fixtureDirectory, str_replace('7, 1', '3, 1', $members("        \$thresholds = self::THRESHOLDS;\n\n        return in_array(\$daysLeft, \$thresholds, true);")));
    $this->artisan('etruscan:check')->expectsOutputToContain('Knowledge [expiry] has drifted: Tuning changed');
});

test('renaming a local in a method that reads variables by name still drifts a strict entry', function () {
    knowledgeTuning($this->fixtureDirectory, "    public function payload(): array\n    {\n        \$total = 1;\n\n        return compact('total');\n    }");
    knowledgeEntry($this->knowledgePath.'/specs/payload.md', "id: payload\ntype: spec\ntitle: Payload\nstrict: true\nabout: [Tuning]");

    $this->artisan('etruscan:verify', ['--unstamped' => true])->assertSuccessful();

    knowledgeTuning($this->fixtureDirectory, "    public function payload(): array\n    {\n        \$sum = 1;\n\n        return compact('total');\n    }");
    $this->artisan('etruscan:check')->expectsOutputToContain('Knowledge [payload] has drifted: Tuning changed');
});

test('a strict witness of the raw source bytes is restamped rather than reported as drift', function () {
    knowledgeTuning($this->fixtureDirectory, '    public const int RUNS = 3;');
    $tuning = collect(app(CodebaseScanner::class)([$this->fixtureDirectory]))->firstWhere('fqcn', 'Fixture\Knowledge\Tuning');

    assert($tuning instanceof ScannedClass);

    expect($tuning->legacyHashes[1])->not->toBe($tuning->bodyHash);

    knowledgeEntry($this->knowledgePath.'/specs/runs.md', "id: runs\ntype: spec\ntitle: Three runs\nstrict: true\nabout: [Tuning]\nwitness:\n  \"Tuning\": {$tuning->legacyHashes[1]}");

    $this->artisan('etruscan:check')->doesntExpectOutputToContain('has drifted')->expectsOutputToContain('Knowledge [runs] has no witness yet for Tuning');
    $this->artisan('etruscan:verify', ['--unstamped' => true])->expectsOutputToContain('Stamped new links in 1 entr')->assertSuccessful();

    expect(app(KnowledgeBase::class)()['runs']->witness)->toBe(['Tuning' => $tuning->bodyHash]);
});

test('an entry about a config key drifts when the key the file declares changes, and breaks when it is gone', function () {
    $configPath = $this->fixtureDirectory.'-config';
    File::ensureDirectoryExists($configPath);
    $original = app()->configPath();
    app()->useConfigPath($configPath);

    $config = static fn (string $threshold, string $delay = '2'): string => "<?php\n\nreturn [\n    'monitor' => [\n        'failure_threshold' => env('FAILURE_THRESHOLD', {$threshold}),\n        'retry_delay' => {$delay},\n    ],\n];\n";

    try {
        File::put($configPath.'/uptime.php', $config('2'));
        knowledgeEntry($this->knowledgePath.'/specs/confirm.md', "id: confirm\ntype: spec\ntitle: Confirm before alerting\nabout: [config:uptime.monitor.failure_threshold]");

        $this->artisan('etruscan:verify', ['--unstamped' => true])->expectsOutputToContain('Stamped new links in 1 entr')->assertSuccessful();
        $this->artisan('etruscan:check')->doesntExpectOutputToContain('Knowledge [confirm]');

        // Reformatting the file, or changing another key, leaves it alone.
        File::put($configPath.'/uptime.php', "<?php\n// Monitoring.\nreturn ['monitor' => ['failure_threshold' => env( 'FAILURE_THRESHOLD',2 ), 'retry_delay' => 5]];\n");
        $this->artisan('etruscan:check')->doesntExpectOutputToContain('Knowledge [confirm]');

        File::put($configPath.'/uptime.php', $config('3'));
        $this->artisan('etruscan:check')->expectsOutputToContain('Knowledge [confirm] has drifted: config:uptime.monitor.failure_threshold changed');

        File::put($configPath.'/uptime.php', "<?php\n\nreturn ['monitor' => []];\n");
        $this->artisan('etruscan:check')
            ->expectsOutputToContain('Knowledge [confirm] is about [config:uptime.monitor.failure_threshold], which names no key in the config files')
            ->assertFailed();
    } finally {
        app()->useConfigPath($original);
        File::deleteDirectory($configPath);
    }
});
