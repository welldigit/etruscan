<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Laravel\Mcp\Request;
use WellDigit\Etruscan\Enums\Provenance;
use WellDigit\Etruscan\Mcp\Services\KnowledgeLens;
use WellDigit\Etruscan\Mcp\Tools\LookupNode;
use WellDigit\Etruscan\Mcp\Tools\SearchMap;
use WellDigit\Etruscan\Services\FrontmatterParser;
use WellDigit\Etruscan\Services\KnowledgeBase;
use WellDigit\Etruscan\Services\KnowledgeWriter;

function knowledgeSource(string $directory, string $refundBody = 'return $this->rate();', string $refundSignature = 'public function refund(int $cents): int'): void
{
    File::ensureDirectoryExists($directory);
    File::put($directory.'/Refunds.php', <<<PHP
        <?php

        namespace Fixture\\Knowledge;

        use WellDigit\\Etruscan\\Attributes\\EtruscanNode;

        #[EtruscanNode('refunds')]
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
    $this->vaultPath = sys_get_temp_dir().'/etruscan-knowledge-vault-'.uniqid();
    $this->knowledgePath = sys_get_temp_dir().'/etruscan-knowledge-kb-'.uniqid();

    knowledgeSource($this->fixtureDirectory);

    config()->set('etruscan.scanned_folders', [$this->fixtureDirectory]);
    config()->set('etruscan.vault_path', $this->vaultPath);
    config()->set('etruscan.manifest_path', $this->fixtureDirectory.'/missing-etruscan.php');
    config()->set('etruscan.knowledge_path', $this->knowledgePath);
    config()->set('etruscan.vocabulary', []);
});

afterEach(function () {
    File::deleteDirectory($this->fixtureDirectory);
    File::deleteDirectory($this->vaultPath);
    File::deleteDirectory($this->knowledgePath);
});

test('etruscan:new scaffolds an entry bound to items, and refuses a duplicate id or an unknown type', function () {
    $this->artisan('etruscan:new', ['type' => 'spec', 'title' => 'Refunds are capped', '--about' => ['refunds', 'Ledger']])
        ->expectsOutputToContain('Created')
        ->assertSuccessful();

    $path = $this->knowledgePath.'/specs/refunds-are-capped.md';
    $entry = app(KnowledgeBase::class)()['refunds-are-capped'];

    expect(File::exists($path))->toBeTrue()
        ->and($entry->type->value)->toBe('spec')
        ->and($entry->title)->toBe('Refunds are capped')
        ->and($entry->about)->toBe(['refunds', 'Ledger'])
        ->and($entry->provenance)->toBe(Provenance::Human)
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
    ['spec', 'What the system must do'],
    ['decision', 'What was decided'],
    ['finding', 'What to do (or avoid)'],
    ['note', 'What this class is for'],
    ['rule', 'Why this rule exists'],
    ['term', 'What the word means'],
]);

test('generation stamps missing witnesses and never moves an existing one', function () {
    knowledgeEntry($this->knowledgePath.'/specs/cap.md', "id: cap\ntype: spec\ntitle: Refunds are capped\nabout:\n  - refunds\n  - Ledger");

    $this->artisan('etruscan:check')->expectsOutputToContain('has no witness yet for refunds, Ledger');

    $this->artisan('etruscan:generate')
        ->expectsOutputToContain('Stamped witnesses on 1 knowledge entry')
        ->assertSuccessful();

    $entry = app(KnowledgeBase::class)()['cap'];

    expect(array_keys($entry->witness))->toBe(['Ledger', 'refunds'])
        ->and(File::get($entry->path))->toContain("\n\nWords a person wrote.\n");

    $this->artisan('etruscan:check')
        ->expectsOutputToContain('No problems found')
        ->assertSuccessful();

    // A private change leaves the public surface alone: the words still hold.
    knowledgeSource($this->fixtureDirectory, refundBody: 'return $this->rate() * 2;');
    $this->artisan('etruscan:generate')->doesntExpectOutputToContain('Stamped witnesses');
    $this->artisan('etruscan:check')->expectsOutputToContain('No problems found');

    // A public change drifts it, and generation does not paper over that.
    knowledgeSource($this->fixtureDirectory, refundSignature: 'public function refund(int $cents, string $reason): int');
    $this->artisan('etruscan:generate')->assertSuccessful();

    $this->artisan('etruscan:check')
        ->expectsOutputToContain('Knowledge [cap] has drifted: refunds changed since a person last checked it')
        ->assertSuccessful();

    $this->artisan('etruscan:verify', ['id' => 'cap'])
        ->expectsOutputToContain('Verified [cap]')
        ->assertSuccessful();

    $this->artisan('etruscan:check')->expectsOutputToContain('No problems found');
});

test('a strict entry witnesses the whole body, so a private change drifts it', function () {
    knowledgeEntry($this->knowledgePath.'/decisions/rate.md', "id: rate\ntype: decision\ntitle: The refund rate\nstrict: true\nabout: [refunds]");

    $this->artisan('etruscan:generate')->assertSuccessful();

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
        ->expectsOutputToContain('Knowledge [gone] is about [Fixture\Knowledge\Vanished], which is not in the inventory')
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

    $this->artisan('etruscan:approve', ['id' => 'draft'])->expectsOutputToContain('Approved [draft]')->assertSuccessful();
    $this->artisan('etruscan:approve', ['id' => 'mine'])->expectsOutputToContain('already human')->assertSuccessful();
    $this->artisan('etruscan:approve', ['id' => 'nobody'])->expectsOutputToContain('No knowledge entry [nobody]')->assertFailed();
    $this->artisan('etruscan:verify', ['id' => 'nobody'])->expectsOutputToContain('No knowledge entry [nobody]')->assertFailed();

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

test('lookup-node serves a knowledge entry with its freshness and trust line', function () {
    knowledgeEntry($this->knowledgePath.'/specs/cap.md', "id: cap\ntype: spec\ntitle: Refunds are capped\nabout: [refunds]", "Refunds never exceed the charge.\n\n## Acceptance\n- a refund above the charge is refused");
    knowledgeEntry($this->knowledgePath.'/findings/twice.md', "id: twice\ntype: finding\ntitle: Ledger posts twice\nprovenance: agent-proposed\nabout: [Fixture\\Knowledge\\Ledger]");

    $this->artisan('etruscan:generate')->assertSuccessful();

    $text = (string) app(LookupNode::class)->handle(new Request(['alias' => 'cap']))->content();

    expect($text)->toContain('# Refunds are capped')
        ->toContain('freshness: current')
        ->toContain('Refunds never exceed the charge.')
        ->toContain('Trust: cap · human · current — human knowledge about intent');

    $finding = (string) app(LookupNode::class)->handle(new Request(['alias' => 'TWICE']))->content();

    expect($finding)->toContain('Trust: twice · agent-proposed · current — drafted by an agent');

    // The note card and the inventory card both list the knowledge about them.
    $note = (string) app(LookupNode::class)->handle(new Request(['alias' => 'refunds']))->content();
    $item = (string) app(LookupNode::class)->handle(new Request(['alias' => 'Ledger']))->content();

    expect($note)->toContain('Knowledge about this class')
        ->toContain('- cap · spec · Refunds are capped · human · current')
        ->and($item)->toContain('- twice · finding · Ledger posts twice · agent-proposed · current');

    knowledgeSource($this->fixtureDirectory, refundSignature: 'public function refund(int $cents, string $reason): int');
    $this->artisan('etruscan:generate')->assertSuccessful();

    expect((string) app(LookupNode::class)->handle(new Request(['alias' => 'cap']))->content())
        ->toContain('freshness: drifted (changed: refunds)')
        ->toContain('the code it describes changed since a person last checked it');
});

test('lookup-node flags an entry whose code is gone, and clips a very long body', function () {
    knowledgeEntry($this->knowledgePath.'/n.md', "id: long\ntype: note\ntitle: Long\nabout: [Vanished]", str_repeat("A line of careful prose.\n", 200));
    knowledgeEntry($this->knowledgePath.'/u.md', "id: loose\ntype: term\ntitle: Loose");

    $this->artisan('etruscan:generate')->assertSuccessful();

    $text = (string) app(LookupNode::class)->handle(new Request(['alias' => 'long']))->content();

    expect($text)->toContain('freshness: broken (missing: Vanished)')
        ->toContain('it names code that no longer exists')
        ->toContain('characters of the entry')
        ->and(mb_strlen($text))->toBeLessThan(KnowledgeLens::BODY_LIMIT + 1200)
        ->and((string) app(LookupNode::class)->handle(new Request(['alias' => 'loose']))->content())->toContain('freshness: unbound');
});

test('search-map finds knowledge by title first, then by body', function () {
    knowledgeEntry($this->knowledgePath.'/a.md', "id: a-body\ntype: note\ntitle: Something else", 'Mentions chargeback in passing.');
    knowledgeEntry($this->knowledgePath.'/b.md', "id: b-title\ntype: decision\ntitle: Chargeback policy");

    $this->artisan('etruscan:generate')->assertSuccessful();

    $text = (string) app(SearchMap::class)->handle(new Request(['query' => 'chargeback']))->content();

    expect($text)->toContain('Knowledge (lookup-node takes the id):')
        ->and((int) strpos($text, 'b-title'))->toBeLessThan((int) strpos($text, 'a-body'))
        ->and(app(KnowledgeLens::class)->search('  ', 5))->toBe([]);
});

test('the map tools serve knowledge even before any map is generated', function () {
    knowledgeEntry($this->knowledgePath.'/a.md', "id: early\ntype: term\ntitle: Early term");

    expect((string) app(LookupNode::class)->handle(new Request(['alias' => 'early']))->content())->toContain('# Early term')
        ->and((string) app(SearchMap::class)->handle(new Request(['query' => 'early']))->content())->toContain('- early · term · Early term');
});

test('an item card caps the knowledge it lists', function () {
    foreach (range(1, KnowledgeLens::ABOUT_LIMIT + 2) as $number) {
        knowledgeEntry($this->knowledgePath.'/n'.$number.'.md', "id: n{$number}\ntype: note\ntitle: Note {$number}\nabout: [Ledger]");
    }

    $this->artisan('etruscan:generate')->assertSuccessful();

    expect((string) app(LookupNode::class)->handle(new Request(['alias' => 'Ledger']))->content())
        ->toContain('Showing '.KnowledgeLens::ABOUT_LIMIT.' of '.(KnowledgeLens::ABOUT_LIMIT + 2).' knowledge entries');
});
