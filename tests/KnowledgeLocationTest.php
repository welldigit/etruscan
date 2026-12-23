<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Services\KnowledgeBase;
use WellDigit\Etruscan\Utilities\EtruscanConfig;

function locatedEntry(string $path, string $id): void
{
    File::ensureDirectoryExists(dirname($path));
    File::put($path, "---\nid: {$id}\ntype: decision\ntitle: Title of {$id}\nabout: [refunds]\n---\n\nWords, see [[another-entry]].\n");
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/etruscan-location-'.uniqid();
    File::ensureDirectoryExists($this->root.'/app');
    $this->root = (string) realpath($this->root);
    File::put($this->root.'/app/Refunds.php', "<?php\n\nnamespace Fixture\\Location;\n\n#[\\EtruscanNode('refunds')]\n#[\\EtruscanContext('knowledge')]\nfinal class Refunds {}\n");

    app()->setBasePath($this->root);
    config()->set('etruscan.scanned_folders', ['app']);
    config()->set('etruscan.vault_path', '.etruscan');
    config()->set('etruscan.knowledge_path');
    config()->set('etruscan.group_by', 'context');
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

test('knowledge lives in .etruscan/knowledge by default, also beside an unrelated knowledge folder', function () {
    File::ensureDirectoryExists($this->root.'/knowledge');
    File::put($this->root.'/knowledge/README.md', "---\ntitle: Company handbook\n---\n\nNothing to do with Etruscan.\n");

    expect(EtruscanConfig::knowledgePath())->toBe($this->root.'/.etruscan/knowledge');

    $this->artisan('etruscan:new', ['type' => 'decision', 'title' => 'Cap refunds'])->assertSuccessful();

    expect($this->root.'/.etruscan/knowledge/decisions/cap-refunds.md')->toBeFile();
});

test('entries still in the old knowledge folder stay in use, and the check says how to move them', function () {
    locatedEntry($this->root.'/knowledge/decisions/old.md', 'old');

    // The map's own notes in .etruscan/knowledge/ do not make it the knowledge folder.
    $this->artisan('etruscan:generate')->assertSuccessful();

    expect($this->root.'/.etruscan/knowledge/refunds.md')->toBeFile()
        ->and(EtruscanConfig::knowledgePath())->toBe($this->root.'/knowledge')
        ->and(array_keys(app(KnowledgeBase::class)()))->toBe(['old']);

    $this->artisan('etruscan:check', ['--fresh' => true, '--strict' => true])
        ->expectsOutputToContain('git mv knowledge/* .etruscan/knowledge/')
        ->assertSuccessful();
});

test('entries left behind after a move are reported', function () {
    locatedEntry($this->root.'/knowledge/decisions/old.md', 'old');
    locatedEntry($this->root.'/.etruscan/knowledge/decisions/new.md', 'new');
    $this->artisan('etruscan:generate')->assertSuccessful();

    expect(array_keys(app(KnowledgeBase::class)()))->toBe(['new']);

    $this->artisan('etruscan:check', ['--fresh' => true, '--strict' => true])
        ->expectsOutputToContain('knowledge/ still holds knowledge entries')
        ->assertFailed();
});

test('a configured folder is taken as written', function () {
    config()->set('etruscan.knowledge_path', 'knowledge');
    locatedEntry($this->root.'/.etruscan/knowledge/decisions/new.md', 'new');

    expect(EtruscanConfig::knowledgePath())->toBe($this->root.'/knowledge')
        ->and(app(KnowledgeBase::class)())->toBe([]);
});

test('generation and --purge leave the words in .etruscan/knowledge alone, and the map stays clean', function () {
    $path = $this->root.'/.etruscan/knowledge/decisions/new.md';
    locatedEntry($path, 'new');

    Artisan::call('etruscan:generate');
    $stamped = File::get($path);
    Artisan::call('etruscan:export');
    Artisan::call('etruscan:generate', ['--purge' => true]);

    expect($stamped)->toContain('witness:')->toContain('Words, see [[another-entry]].')
        ->and(File::get($path))->toBe($stamped)
        ->and(array_keys(app(KnowledgeBase::class)()))->toBe(['new'])
        ->and(app(KnowledgeBase::class)->problems)->toBe([]);

    $this->artisan('etruscan:check', ['--fresh' => true, '--strict' => true])->assertSuccessful();
});
