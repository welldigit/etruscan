<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Services\CodebaseScanner;

beforeEach(function () {
    $this->fixtureDirectory = sys_get_temp_dir().'/barkme-scanner-'.uniqid();
    File::ensureDirectoryExists($this->fixtureDirectory);
});

afterEach(function () {
    File::deleteDirectory($this->fixtureDirectory);
});

test('same-namespace usages are collected as references without an import', function () {
    File::put($this->fixtureDirectory.'/Neighbour.php', <<<'PHP'
        <?php

        namespace Fixture\Inventory;

        final class Neighbour
        {
            public function __construct(private Helper $helper) {}

            public function build(): Product
            {
                return new Product;
            }
        }
        PHP);

    $scanned = app(CodebaseScanner::class)([$this->fixtureDirectory]);

    expect($scanned[0]->references)->toContain('Fixture\Inventory\Helper')
        ->toContain('Fixture\Inventory\Product');
});

test('the parent class is captured as a resolved fqcn', function () {
    File::put($this->fixtureDirectory.'/Child.php', <<<'PHP'
        <?php

        namespace Fixture\Inventory;

        use Fixture\Base\AbstractThing;

        final class Child extends AbstractThing {}
        PHP);

    $scanned = app(CodebaseScanner::class)([$this->fixtureDirectory]);

    expect($scanned[0]->extendsFqcn)->toBe('Fixture\Base\AbstractThing');
});

test('an unparseable file is skipped without breaking the scan of other files', function () {
    File::put($this->fixtureDirectory.'/Broken.php', '<?php final class {');
    File::put($this->fixtureDirectory.'/Good.php', <<<'PHP'
        <?php

        namespace Fixture\Inventory;

        final class Good {}
        PHP);

    $scanned = app(CodebaseScanner::class)([$this->fixtureDirectory]);

    expect($scanned)->toHaveCount(1)
        ->and($scanned[0]->fqcn)->toBe('Fixture\Inventory\Good');
});

test('missing roots are filtered out and yield an empty scan', function () {
    expect(app(CodebaseScanner::class)([$this->fixtureDirectory.'/does-not-exist']))->toBe([]);
});
