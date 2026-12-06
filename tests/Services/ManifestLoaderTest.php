<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Services\ManifestLoader;

beforeEach(function () {
    $this->manifestPath = sys_get_temp_dir().'/etruscan-manifest-'.uniqid().'.php';
});

afterEach(function () {
    File::delete($this->manifestPath);
});

test('a missing manifest is an empty one, not an error', function () {
    $manifest = app(ManifestLoader::class)($this->manifestPath);

    expect($manifest->rules)->toBe([])
        ->and($manifest->issues)->toBe([])
        ->and($manifest->hash)->toBe('none')
        ->and(ManifestLoader::hashOf($this->manifestPath))->toBe('none');
});

test('a manifest is read into rules, items, landmarks and kinds with leading backslashes trimmed', function () {
    File::put($this->manifestPath, <<<'PHP'
        <?php

        return [
            'rules' => ['\App\Domain\**' => ['domain' => 'core', 'layer' => ['a', 'a', 'b']]],
            'items' => ['\App\Legacy' => ['layer' => 'service']],
            'landmarks' => ['legacy' => '\App\Legacy'],
            'kinds' => ['\App\Base\Handler' => 'handler'],
        ];
        PHP);

    $manifest = app(ManifestLoader::class)($this->manifestPath);

    expect($manifest->rules)->toBe([['pattern' => 'App\Domain\**', 'axes' => ['domain' => ['core'], 'layer' => ['a', 'b']]]])
        ->and($manifest->items)->toBe(['App\Legacy' => ['layer' => ['service']]])
        ->and($manifest->landmarks)->toBe(['legacy' => 'App\Legacy'])
        ->and($manifest->kinds)->toBe(['App\Base\Handler' => 'handler'])
        ->and($manifest->issues)->toBe([])
        ->and($manifest->hash)->toBe(ManifestLoader::hashOf($this->manifestPath));
});

test('malformed sections and entries are reported and skipped', function (string $body, string $issue) {
    File::put($this->manifestPath, "<?php\n\nreturn ".$body.";\n");

    expect(app(ManifestLoader::class)($this->manifestPath)->issues)->toContain($issue);
})->with([
    'rules not an array' => ["['rules' => 'x']", 'Manifest [rules] must be an array of pattern => axes.'],
    'items not an array' => ["['items' => 'x']", 'Manifest [items] must be an array of FQCN => axes.'],
    'landmarks not an array' => ["['landmarks' => 'x']", 'Manifest [landmarks] must be an array of strings.'],
    'empty axis values' => ["['items' => ['App\\\\X' => ['layer' => []]]]", 'Manifest item [App\X] is skipped: expected FQCN => [axis => value(s)].'],
    'numeric axis key' => ["['rules' => ['App\\\\**' => ['core']]]", 'Manifest rule [App\**] is skipped: expected pattern => [axis => value(s)].'],
    'non-string landmark' => ["['landmarks' => ['x' => 1]]", 'Manifest [landmarks] entry [x] is skipped: expected a string key and value.'],
]);

test('a manifest that does not return an array, or throws, is reported', function () {
    File::put($this->manifestPath, "<?php\n\nreturn 'nope';\n");

    expect(app(ManifestLoader::class)($this->manifestPath)->issues[0])->toStartWith('Manifest must return an array');

    File::put($this->manifestPath, "<?php\n\nthrow new RuntimeException('boom');\n");

    expect(app(ManifestLoader::class)($this->manifestPath)->issues)->toBe(['Manifest could not be loaded: boom']);
});
