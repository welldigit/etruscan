<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;

function renderEtruscanGuideline(): string
{
    return html_entity_decode(Blade::render(File::get(__DIR__.'/../resources/boost/guidelines/core.blade.php')), ENT_QUOTES | ENT_HTML5);
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/etruscan-guideline-'.uniqid();
    File::ensureDirectoryExists($this->root.'/.etruscan');
    app()->setBasePath($this->root);
    config()->set('etruscan.vault_path', $this->root.'/.etruscan');
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

test('the boost guideline marks landmarks on the class and keeps the manifest for general rules', function () {
    $guideline = renderEtruscanGuideline();

    expect($guideline)->toContain('`etruscan.php` manifest')
        ->toContain('Trust: id · provenance · freshness')
        ->toContain('record-finding')
        ->toContain("add `#[\EtruscanNode('kebab-alias')]` to it")
        ->toContain('A class marked in both places fails `etruscan:check`')
        ->not->toContain('Classify in the manifest, not in the code')
        ->toContain('`.etruscan/`')
        ->not->toContain('one note per class annotated with')
        ->not->toContain('.etruscan/map.md');
});

test('the boost guideline imports the map index once it has been exported', function () {
    File::put($this->root.'/.etruscan/map.md', "# Map\n");

    expect(renderEtruscanGuideline())->toContain("\n@.etruscan/map.md\n");
});

test('the boost guideline names the knowledge folder in use', function () {
    expect(renderEtruscanGuideline())->toContain('markdown under `.etruscan/knowledge/`');

    config()->set('etruscan.knowledge_path', 'docs/knowledge');

    expect(renderEtruscanGuideline())->toContain('markdown under `docs/knowledge/`');
});
