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
    File::ensureDirectoryExists($this->root);
    app()->setBasePath($this->root);
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

test('the boost guideline names the knowledge folder in use and the one attribute', function () {
    expect(renderEtruscanGuideline())->toContain('markdown in `.etruscan/knowledge/`')
        ->toContain("#[\EtruscanSpec('page-id')]")
        ->not->toContain('EtruscanNode');

    config()->set('etruscan.knowledge_path', 'docs/knowledge');

    expect(renderEtruscanGuideline())->toContain('markdown in `docs/knowledge/`');
});
