<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Services\KnowledgeBase;
use WellDigit\Etruscan\Utilities\EtruscanConfig;

function locatedEntry(string $path, string $id): void
{
    File::ensureDirectoryExists(dirname($path));
    File::put($path, "---\nid: {$id}\ntype: decision\ntitle: Title of {$id}\nabout: [Refunds]\n---\n\nWords, see [[another-entry]].\n");
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/etruscan-location-'.uniqid();
    File::ensureDirectoryExists($this->root.'/app');
    $this->root = (string) realpath($this->root);
    File::put($this->root.'/app/Refunds.php', "<?php\n\nnamespace Fixture\\Location;\n\nfinal class Refunds {}\n");

    app()->setBasePath($this->root);
    config()->set('etruscan.scanned_folders', ['app']);
    config()->set('etruscan.knowledge_path');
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

    // A 1.x map could keep generated notes there; they do not make it the knowledge folder.
    File::ensureDirectoryExists($this->root.'/.etruscan/knowledge');
    File::put($this->root.'/.etruscan/knowledge/refunds.md', "---\nid: refunds\ntype: note\ngenerated_by: etruscan\n---\n");

    expect(EtruscanConfig::knowledgePath())->toBe($this->root.'/knowledge')
        ->and(array_keys(app(KnowledgeBase::class)()))->toBe(['old']);

    $this->artisan('etruscan:verify', ['--unstamped' => true])->assertSuccessful();

    $this->artisan('etruscan:check', ['--strict' => true])
        ->expectsOutputToContain('git mv knowledge/* .etruscan/knowledge/')
        ->assertSuccessful();
});

test('entries left behind after a move are reported', function () {
    locatedEntry($this->root.'/knowledge/decisions/old.md', 'old');
    locatedEntry($this->root.'/.etruscan/knowledge/decisions/new.md', 'new');

    expect(array_keys(app(KnowledgeBase::class)()))->toBe(['new']);

    $this->artisan('etruscan:check', ['--strict' => true])
        ->expectsOutputToContain('knowledge/ still holds knowledge entries')
        ->assertFailed();
});

test('a configured folder is taken as written', function () {
    config()->set('etruscan.knowledge_path', 'knowledge');
    locatedEntry($this->root.'/.etruscan/knowledge/decisions/new.md', 'new');

    expect(EtruscanConfig::knowledgePath())->toBe($this->root.'/knowledge')
        ->and(app(KnowledgeBase::class)())->toBe([]);
});
