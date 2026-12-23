<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Enums\Provenance;
use WellDigit\Etruscan\Payloads\ReviewItem;
use WellDigit\Etruscan\Services\CodebaseScanner;
use WellDigit\Etruscan\Services\KnowledgeBase;
use WellDigit\Etruscan\Services\KnowledgeReviewQueue;
use WellDigit\Etruscan\Services\KnowledgeStamper;
use WellDigit\Etruscan\Services\WitnessHistory;
use WellDigit\Etruscan\Utilities\Git;

function reviewSource(string $directory, int $cap = 100): void
{
    File::ensureDirectoryExists($directory);
    File::put($directory.'/Refunds.php', <<<PHP
        <?php

        namespace Fixture\\Review;

        final class Refunds
        {
            public const int CAP = {$cap};
        }
        PHP);
    File::put($directory.'/Ledger.php', <<<'PHP'
        <?php

        namespace Fixture\Review;

        final class Ledger
        {
            public function post(): void {}
        }
        PHP);
}

/**
 * @param  list<string>  $about
 */
function reviewEntry(string $knowledgePath, string $id, string $provenance, array $about, string $folder = 'specs'): string
{
    $path = $knowledgePath.'/'.$folder.'/'.$id.'.md';
    File::ensureDirectoryExists(dirname($path));
    File::put($path, implode("\n", [
        '---',
        'id: '.$id,
        'type: '.rtrim($folder, 's'),
        'title: Title of '.$id,
        'provenance: '.$provenance,
        'about:',
        ...array_map(static fn (string $item): string => '  - '.$item, $about),
        '---',
        '',
        'Words about '.$id.'.',
        '',
    ]));

    return $path;
}

function reviewStamp(string $sourcePath): void
{
    app(KnowledgeStamper::class)->stampMissing(app(CodebaseScanner::class)([$sourcePath]));
}

function reviewGit(string $root, string ...$arguments): string
{
    return (string) Git::run($root, ['-c', 'user.name=Reviewer', '-c', 'user.email=reviewer@example.com', '-c', 'commit.gpgsign=false', ...array_values($arguments)]);
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/etruscan-review-'.uniqid();
    $this->sourcePath = $this->root.'/src';
    $this->knowledgePath = $this->root.'/knowledge';

    reviewSource($this->sourcePath);

    config()->set('etruscan.scanned_folders', [$this->sourcePath]);
    config()->set('etruscan.vault_path', $this->root.'/.etruscan');
    config()->set('etruscan.manifest_path', $this->root.'/missing-etruscan.php');
    config()->set('etruscan.knowledge_path', $this->knowledgePath);
    config()->set('etruscan.tests_path', $this->root.'/tests');
    config()->set('etruscan.vocabulary', []);
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

test('the queue lists broken, then drifted, then unapproved entries, and leaves trusted current ones out', function () {
    reviewEntry($this->knowledgePath, 'draft', 'agent-proposed', ['Fixture\Review\Ledger']);
    reviewEntry($this->knowledgePath, 'cap', 'human', ['Fixture\Review\Refunds']);
    reviewEntry($this->knowledgePath, 'gone', 'human', ['Fixture\Review\Vanished']);
    reviewEntry($this->knowledgePath, 'fine', 'human-approved', ['Fixture\Review\Ledger']);
    reviewStamp($this->sourcePath);
    reviewSource($this->sourcePath, cap: 200);

    $items = app(KnowledgeReviewQueue::class)(app(CodebaseScanner::class)([$this->sourcePath]));

    expect(array_map(static fn (ReviewItem $item): string => $item->entry->id, $items))->toBe(['gone', 'cap', 'draft'])
        ->and($items[0]->reasons)->toBe([ReviewItem::BROKEN])
        ->and($items[0]->suggestion())->toContain('fix the about list')
        ->and($items[1]->drifted)->toBe(['Fixture\Review\Refunds' => realpath($this->sourcePath.'/Refunds.php')])
        ->and($items[1]->suggestion())->toContain('etruscan:verify cap')
        ->and($items[2]->suggestion())->toContain('etruscan:approve draft, or etruscan:reject draft');

    $this->artisan('etruscan:review')
        ->expectsOutputToContain('Knowledge waiting for a person: 3 entries (1 unapproved, 1 drifted, 1 broken).')
        ->expectsOutputToContain('[gone] spec · Title of gone — broken')
        ->expectsOutputToContain('Fixture\Review\Vanished names nothing in the inventory or the config files')
        ->expectsOutputToContain('drafted by an agent; nobody has approved the words yet')
        ->assertSuccessful();
});

test('an unapproved entry whose code also moved asks for approve --verify, and unstamped items are named', function () {
    reviewEntry($this->knowledgePath, 'draft', 'agent-proposed', ['Fixture\Review\Refunds']);
    reviewStamp($this->sourcePath);
    reviewSource($this->sourcePath, cap: 5);
    reviewEntry($this->knowledgePath, 'fresh', 'human', ['Fixture\Review\Ledger']);

    $items = app(KnowledgeReviewQueue::class)(app(CodebaseScanner::class)([$this->sourcePath]));

    expect($items[0]->reasons)->toBe([ReviewItem::UNAPPROVED, ReviewItem::DRIFTED])
        ->and($items[0]->suggestion())->toBe('php artisan etruscan:approve draft --verify, or etruscan:reject draft')
        ->and($items[1]->reasons)->toBe([ReviewItem::UNSTAMPED])
        ->and($items[1]->suggestion())->toBe('php artisan etruscan:generate');

    $this->artisan('etruscan:review')
        ->expectsOutputToContain('Fixture\Review\Ledger has no witness yet')
        ->expectsOutputToContain('changed since it was last checked; git cannot say how')
        ->assertSuccessful();
});

test('an empty queue says so, and --fail-on gates only on the reasons it names', function () {
    $this->artisan('etruscan:review')->expectsOutputToContain('Nothing waits for review')->assertSuccessful();

    reviewEntry($this->knowledgePath, 'draft', 'agent-proposed', ['Fixture\Review\Ledger']);
    reviewStamp($this->sourcePath);

    $this->artisan('etruscan:review', ['--fail-on' => 'drifted,broken'])->assertSuccessful();
    $this->artisan('etruscan:review', ['--fail-on' => 'unapproved'])->assertFailed();
    $this->artisan('etruscan:review', ['--fail-on' => 'any'])->assertFailed();
    $this->artisan('etruscan:review', ['--fail-on' => 'stale'])->expectsOutputToContain('--fail-on takes')->assertFailed();
    $this->artisan('etruscan:review', ['--format' => 'yaml'])->expectsOutputToContain('Unknown format [yaml]')->assertFailed();
});

test('markdown, GitHub annotations and JSON carry the same queue for CI', function () {
    reviewEntry($this->knowledgePath, 'draft', 'agent-proposed', ['Fixture\Review\Ledger']);
    reviewEntry($this->knowledgePath, 'gone', 'human', ['Missing']);
    reviewStamp($this->sourcePath);

    expect(Artisan::call('etruscan:review', ['--format' => 'markdown']))->toBe(0);
    expect(Artisan::output())
        ->toContain('## Knowledge review')
        ->toContain('| `draft` Title of draft | spec | unapproved | `etruscan:approve draft, or etruscan:reject draft` |');

    expect(Artisan::call('etruscan:review', ['--format' => 'github']))->toBe(0);
    expect(Artisan::output())
        ->toContain('::error file=')
        ->toContain('title=Knowledge [gone] broken::Missing names nothing')
        ->toContain('::warning file=');

    expect(Artisan::call('etruscan:review', ['--format' => 'json']))->toBe(0);

    $json = Artisan::output();
    /** @var list<array<string, mixed>> $decoded */
    $decoded = json_decode($json, true);
    expect($decoded)->toBeArray()->toHaveCount(2)
        ->and($decoded[0]['id'])->toBe('gone')
        ->and($decoded[1]['reasons'])->toBe(['unapproved'])
        ->and($json)->toContain('"next": "php artisan etruscan:approve draft, or etruscan:reject draft"');

    File::deleteDirectory($this->knowledgePath);
    $this->artisan('etruscan:review', ['--format' => 'markdown'])->expectsOutputToContain('Nothing waits for review')->assertSuccessful();
});

test('git says what changed since the check: the commits, the line counts and the diff, and --changed narrows to a pull request', function () {
    reviewEntry($this->knowledgePath, 'cap', 'human', ['Fixture\Review\Refunds']);
    reviewEntry($this->knowledgePath, 'ledger', 'agent-proposed', ['Fixture\Review\Ledger']);
    reviewStamp($this->sourcePath);

    reviewGit($this->root, 'init', '-q');
    reviewGit($this->root, 'add', '.');
    reviewGit($this->root, 'commit', '-q', '-m', 'Write the cap spec');
    $base = trim(reviewGit($this->root, 'rev-parse', 'HEAD'));

    reviewSource($this->sourcePath, cap: 250);
    reviewGit($this->root, 'commit', '-q', '-am', 'Raise the refund cap');

    $witness = app(KnowledgeBase::class)()['cap']->witness['Fixture\Review\Refunds'];
    $change = app(WitnessHistory::class)->since((string) realpath($this->knowledgePath.'/specs/cap.md'), $witness, (string) realpath($this->sourcePath.'/Refunds.php'));

    expect($change)->not->toBeNull();
    assert($change !== null);

    expect($change['base'])->toBe($base)
        ->and($change['since'])->toMatch('/^\d{4}-\d{2}-\d{2}$/')
        ->and($change['commits'])->toHaveCount(1)
        ->and($change['commits'][0])->toContain('Raise the refund cap')
        ->and([$change['added'], $change['removed']])->toBe([1, 1])
        ->and($change['diff'])->toContain('+    public const int CAP = 250;');

    $this->artisan('etruscan:review', ['--diff' => true])
        ->expectsOutputToContain('changed since the check on '.$change['since'].': +1 −1 line(s)')
        ->expectsOutputToContain('Raise the refund cap')
        ->expectsOutputToContain('+    public const int CAP = 250;')
        ->assertSuccessful();

    $this->artisan('etruscan:review', ['--changed' => $base])
        ->expectsOutputToContain('in this change since '.$base.': 1 entry')
        ->doesntExpectOutputToContain('[ledger]')
        ->assertSuccessful();

    $this->artisan('etruscan:review', ['--changed' => 'HEAD'])
        ->expectsOutputToContain('Nothing waits for review among the entries this change touches since HEAD.')
        ->assertSuccessful();

    $this->artisan('etruscan:review', ['--changed' => 'no-such-ref'])->expectsOutputToContain('Could not compare with [no-such-ref]')->assertFailed();
});

test('a witness not committed yet is compared with HEAD, and git outside a repository answers nothing', function () {
    reviewEntry($this->knowledgePath, 'cap', 'human', ['Fixture\Review\Refunds']);
    reviewGit($this->root, 'init', '-q');
    reviewGit($this->root, 'add', '.');
    reviewGit($this->root, 'commit', '-q', '-m', 'Before the witness');
    reviewStamp($this->sourcePath);
    reviewSource($this->sourcePath, cap: 7);

    $this->artisan('etruscan:review')
        ->expectsOutputToContain('changed since the last commit (the check is not committed yet): +1 −1 line(s)')
        ->assertSuccessful();

    expect(app(WitnessHistory::class)->since('/nowhere/entry.md', 'abc', '/nowhere/Source.php'))->toBeNull()
        ->and(app(WitnessHistory::class)->changedSince('HEAD', '/nowhere'))->toBeNull()
        ->and(Git::run('/nowhere', ['status']))->toBeNull();
});

test('--walk approves, verifies and rejects as the person answers, and can stop early', function () {
    reviewEntry($this->knowledgePath, 'a-draft', 'agent-proposed', ['Fixture\Review\Ledger']);
    reviewEntry($this->knowledgePath, 'b-moved', 'human', ['Fixture\Review\Refunds']);
    reviewEntry($this->knowledgePath, 'c-junk', 'agent-proposed', ['Fixture\Review\Ledger']);
    reviewEntry($this->knowledgePath, 'd-later', 'agent-proposed', ['Fixture\Review\Ledger']);
    reviewStamp($this->sourcePath);
    reviewSource($this->sourcePath, cap: 3);

    $this->artisan('etruscan:review', ['--walk' => true])
        ->expectsChoice('What now?', 'verify', ['verify', 'skip', 'quit'])
        ->expectsChoice('What now?', 'approve', ['approve', 'reject (delete the file)', 'skip', 'quit'])
        ->expectsChoice('What now?', 'reject (delete the file)', ['approve', 'reject (delete the file)', 'skip', 'quit'])
        ->expectsChoice('What now?', 'quit', ['approve', 'reject (delete the file)', 'skip', 'quit'])
        ->expectsOutputToContain('Approved 1, verified 1, rejected 1, skipped 0.')
        ->assertSuccessful();

    $entries = app(KnowledgeBase::class)();

    expect(array_keys($entries))->toBe(['a-draft', 'b-moved', 'd-later'])
        ->and($entries['a-draft']->provenance)->toBe(Provenance::HumanApproved)
        ->and($entries['d-later']->provenance)->toBe(Provenance::AgentProposed);

    $this->artisan('etruscan:review')->expectsOutputToContain('1 entry (1 unapproved, 0 drifted, 0 broken)')->assertSuccessful();
});

test('--walk shows the diff on request, then offers the rest, and approve and verify does both', function () {
    reviewEntry($this->knowledgePath, 'draft', 'agent-proposed', ['Fixture\Review\Refunds']);
    reviewStamp($this->sourcePath);
    reviewGit($this->root, 'init', '-q');
    reviewGit($this->root, 'add', '.');
    reviewGit($this->root, 'commit', '-q', '-m', 'Draft');
    reviewSource($this->sourcePath, cap: 9);
    reviewEntry($this->knowledgePath, 'other', 'agent-proposed', ['Fixture\Review\Ledger']);
    reviewStamp($this->sourcePath);

    $this->artisan('etruscan:review', ['--walk' => true])
        ->expectsChoice('What now?', 'show the diff', ['approve and verify', 'reject (delete the file)', 'show the diff', 'skip', 'quit'])
        ->expectsOutputToContain('+    public const int CAP = 9;')
        ->expectsChoice('What now?', 'approve and verify', ['approve and verify', 'reject (delete the file)', 'skip', 'quit'])
        ->expectsChoice('What now?', 'skip', ['approve', 'reject (delete the file)', 'skip', 'quit'])
        ->expectsOutputToContain('Approved 1, verified 1, rejected 0, skipped 1.')
        ->assertSuccessful();

    $this->artisan('etruscan:review')->expectsOutputToContain('1 entry (1 unapproved, 0 drifted, 0 broken)')->assertSuccessful();
});

test('approve and verify take several ids or a flag for all of them, and refuse a typo before writing anything', function () {
    reviewEntry($this->knowledgePath, 'one', 'agent-proposed', ['Fixture\Review\Refunds']);
    reviewEntry($this->knowledgePath, 'two', 'agent-proposed', ['Fixture\Review\Ledger']);
    reviewEntry($this->knowledgePath, 'mine', 'human', ['Fixture\Review\Refunds']);
    reviewStamp($this->sourcePath);
    reviewSource($this->sourcePath, cap: 1);

    $this->artisan('etruscan:approve', ['ids' => ['one', 'typo']])->expectsOutputToContain('No knowledge entry [typo]; nothing was changed.')->assertFailed();
    expect(app(KnowledgeBase::class)()['one']->provenance)->toBe(Provenance::AgentProposed);

    $this->artisan('etruscan:approve', ['ids' => ['one'], '--all' => true])->expectsOutputToContain('not both')->assertFailed();
    $this->artisan('etruscan:approve')->expectsOutputToContain('Give one or more entry ids')->assertFailed();

    $this->artisan('etruscan:approve', ['--all' => true, '--verify' => true])
        ->expectsOutputToContain('Approved [one].')
        ->expectsOutputToContain('Approved [two].')
        ->expectsOutputToContain('Verified [one] against the current code.')
        ->assertSuccessful();

    $this->artisan('etruscan:approve', ['--all' => true])->expectsOutputToContain('No agent-proposed entries.')->assertSuccessful();

    $this->artisan('etruscan:review')->expectsOutputToContain('[mine]')->doesntExpectOutputToContain('[one]')->assertSuccessful();

    $this->artisan('etruscan:verify', ['--drifted' => true])->expectsOutputToContain('Verified [mine]')->assertSuccessful();
    $this->artisan('etruscan:verify', ['--drifted' => true])->expectsOutputToContain('No drifted entries.')->assertSuccessful();
    $this->artisan('etruscan:review')->expectsOutputToContain('Nothing waits for review')->assertSuccessful();
});

test('reject deletes agent drafts and refuses a person\'s entry unless forced', function () {
    $draft = reviewEntry($this->knowledgePath, 'draft', 'agent-proposed', ['Fixture\Review\Ledger']);
    $mine = reviewEntry($this->knowledgePath, 'mine', 'human', ['Fixture\Review\Ledger']);

    $this->artisan('etruscan:reject', ['ids' => ['draft', 'mine']])
        ->expectsOutputToContain('[mine] is human, not an agent draft; pass --force to delete it anyway.')
        ->expectsOutputToContain('Nothing was deleted.')
        ->assertFailed();

    expect(File::exists($draft))->toBeTrue();

    $this->artisan('etruscan:reject', ['ids' => ['draft']])->expectsOutputToContain('Rejected [draft]')->assertSuccessful();
    $this->artisan('etruscan:reject', ['ids' => ['mine'], '--force' => true])->assertSuccessful();

    expect(File::exists($draft))->toBeFalse()->and(File::exists($mine))->toBeFalse();
});

test('check points at the review when knowledge waits for a person', function () {
    reviewEntry($this->knowledgePath, 'draft', 'agent-proposed', ['Fixture\Review\Ledger']);
    reviewEntry($this->knowledgePath, 'other', 'agent-proposed', ['Fixture\Review\Ledger']);
    reviewStamp($this->sourcePath);

    Artisan::call('etruscan:check');
    expect(Artisan::output())->toContain('2 knowledge entries wait for a person; run php artisan etruscan:review');

    File::delete($this->knowledgePath.'/specs/other.md');

    Artisan::call('etruscan:check');
    expect(Artisan::output())->toContain('1 knowledge entry waits for a person');
});

test('moving an entry to another folder is not taken for a check', function () {
    reviewEntry($this->knowledgePath, 'cap', 'human', ['Fixture\Review\Refunds']);
    reviewStamp($this->sourcePath);
    reviewGit($this->root, 'init', '-q');
    reviewGit($this->root, 'add', '.');
    reviewGit($this->root, 'commit', '-q', '-m', 'Write the cap spec');
    $base = trim(reviewGit($this->root, 'rev-parse', 'HEAD'));

    reviewSource($this->sourcePath, cap: 250);
    reviewGit($this->root, 'commit', '-q', '-am', 'Raise the refund cap');

    File::ensureDirectoryExists($this->root.'/.etruscan');
    reviewGit($this->root, 'mv', 'knowledge', '.etruscan/knowledge');
    reviewGit($this->root, 'commit', '-q', '-m', 'Move the knowledge');
    config()->set('etruscan.knowledge_path', $this->root.'/.etruscan/knowledge');

    $entry = app(KnowledgeBase::class)()['cap'];
    $change = app(WitnessHistory::class)->since($entry->path, $entry->witness['Fixture\Review\Refunds'], (string) realpath($this->sourcePath.'/Refunds.php'));

    expect($change['base'] ?? null)->toBe($base)
        ->and($change['commits'] ?? [])->toHaveCount(1);
});
