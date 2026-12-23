<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Services\KnowledgeBase;
use WellDigit\Etruscan\Utilities\Git;

function linkedClass(string $root, string $attribute, string $name = 'Refunds', string $signature = 'int $cents'): void
{
    File::ensureDirectoryExists($root.'/app');
    File::put($root.'/app/'.$name.'.php', "<?php\n\nnamespace Fixture\\Links;\n\n{$attribute}final class {$name}\n{\n    public function refund({$signature}): void {}\n}\n");
}

function linksGit(string $root, string ...$arguments): void
{
    Git::run($root, ['-c', 'user.name=Reviewer', '-c', 'user.email=reviewer@example.com', '-c', 'commit.gpgsign=false', ...array_values($arguments)]);
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/etruscan-links-'.uniqid();
    File::ensureDirectoryExists($this->root.'/app');
    $this->root = (string) realpath($this->root);
    app()->setBasePath($this->root);
    config()->set('etruscan.scanned_folders', ['app']);

    linkedClass($this->root, "#[\\EtruscanSpec('billing')]\n");
    $this->artisan('etruscan:new', ['type' => 'page', 'title' => 'Billing'])->assertSuccessful();
    $this->artisan('etruscan:verify', ['ids' => ['billing']])->assertSuccessful();
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

test('the attribute alone links a class to a page, and the page goes out of date when the class changes', function () {
    expect(app(KnowledgeBase::class)()['billing']->witness)->toHaveKey('Fixture\Links\Refunds')
        ->and(app(KnowledgeBase::class)()['billing']->about)->toBe([]);

    $this->artisan('etruscan:check', ['--strict' => true])->expectsOutputToContain('No problems found')->assertSuccessful();

    linkedClass($this->root, "#[\\EtruscanSpec('billing')]\n", signature: 'int $cents, string $reason');

    $this->artisan('etruscan:check')->expectsOutputToContain('Knowledge [billing] has drifted: Fixture\Links\Refunds changed');
    $this->artisan('etruscan:review', ['--fail-on' => 'drifted'])->assertFailed();
    $this->artisan('etruscan:verify', ['--drifted' => true])->expectsOutputToContain('Verified [billing]')->assertSuccessful();
    $this->artisan('etruscan:check', ['--strict' => true])->assertSuccessful();
});

test('a class linked from both sides is one link', function () {
    $path = app(KnowledgeBase::class)()['billing']->path;
    File::put($path, str_replace("about:\n", "about:\n  - Refunds\n", File::get($path)));

    $this->artisan('etruscan:verify', ['ids' => ['billing']])->assertSuccessful();

    expect(array_keys(app(KnowledgeBase::class)()['billing']->witness))->toBe(['Refunds']);
});

test('deleting or renaming a class linked by its attribute flags the page, also in the review of that change', function () {
    linksGit($this->root, 'init', '-q');
    linksGit($this->root, 'add', '.');
    linksGit($this->root, 'commit', '-q', '-m', 'Document billing');

    File::delete($this->root.'/app/Refunds.php');
    linkedClass($this->root, "#[\\EtruscanSpec('billing')]\n", name: 'Reimbursements');

    // Stamping the new name does not hide that the old one is gone.
    $this->artisan('etruscan:verify', ['--unstamped' => true])->expectsOutputToContain('Stamped new links in 1 entry')->assertSuccessful();
    $this->artisan('etruscan:check')->expectsOutputToContain('Knowledge [billing] has drifted: Fixture\Links\Refunds is gone');
    $this->artisan('etruscan:review', ['--changed' => 'HEAD'])
        ->expectsOutputToContain('Fixture\Links\Refunds is gone: renamed, moved or deleted since the last check')
        ->assertSuccessful();
    $this->artisan('etruscan:review', ['--format' => 'markdown'])->expectsOutputToContain('`Fixture\Links\Refunds` is gone');

    $this->artisan('etruscan:verify', ['--drifted' => true])->assertSuccessful();
    $this->artisan('etruscan:check', ['--strict' => true])->assertSuccessful();
});

test('linking a class to one more page does not drift a strict page about it', function () {
    $this->artisan('etruscan:new', ['type' => 'spec', 'title' => 'Cap', '--about' => ['Refunds']])->assertSuccessful();

    linkedClass($this->root, "#[\\EtruscanSpec('billing', 'cap')]\n#[\\AllowDynamicProperties]\n");
    $this->artisan('etruscan:check')->expectsOutputToContain('Knowledge [cap] has drifted');

    linkedClass($this->root, "#[\\EtruscanSpec('billing')]\n#[\\EtruscanSpec('cap')]\n");
    $this->artisan('etruscan:check')->doesntExpectOutputToContain('drifted');
});

test('an attribute written without its backslash or import is reported', function () {
    linkedClass($this->root, "#[EtruscanSpec('billing')]\n", name: 'Forgotten');

    $this->artisan('etruscan:check')->expectsOutputToContain('#[EtruscanSpec] on Fixture\Links\Forgotten (line 5) resolves to [Fixture\Links\EtruscanSpec], which does not exist');
});

test('new stamps the code it is given and names what it cannot find', function () {
    $this->artisan('etruscan:new', ['type' => 'decision', 'title' => 'Refund by hand', '--about' => ['Refunds', 'Nope']])
        ->expectsOutputToContain('[Nope] names no scanned class')
        ->assertSuccessful();

    expect(array_keys(app(KnowledgeBase::class)()['refund-by-hand']->witness))->toBe(['Refunds']);
});

test('--unstamped takes no ids', function () {
    $this->artisan('etruscan:verify', ['ids' => ['billing'], '--unstamped' => true])->expectsOutputToContain('takes no ids')->assertFailed();
});

test('an unparseable file and a missing folder are reported', function () {
    config()->set('etruscan.scanned_folders', ['app', 'nowhere']);
    File::put($this->root.'/app/Broken.php', '<?php final class {');

    $this->artisan('etruscan:check')
        ->expectsOutputToContain('Unparseable file:')
        ->expectsOutputToContain('Missing scan root:')
        ->assertFailed();
});
